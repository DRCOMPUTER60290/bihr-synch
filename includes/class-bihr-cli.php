<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Commandes WP-CLI pour le plugin BIHR Synch.
 *
 * @package Bihr_Sync
 * @since   2.0.0
 */
class BihrWI_CLI_Commands {

    /**
     * Importe les produits depuis wp_bihr_products vers WooCommerce.
     *
     * Optimisé pour WP-CLI (512MB, pas de timeout PHP, o2switch 64 cores) :
     *   - preload_product_rows() : 1 SELECT/chunk au lieu de N (élimine N+1 sur wp_bihr_products)
     *   - preload_product_lookup() : 1 SELECT/chunk sur wc_product_meta_lookup (élimine N+1 SKU)
     *   - batch_update_product_links() : 1 INSERT…ON DUPLICATE KEY UPDATE/chunk au lieu de N UPDATE
     *   - log bufferisé par chunk : 1 fwrite groupé au lieu de N syscalls
     *   - defer term/product counting pendant chaque chunk
     *   - wp_cache_flush() toutes les 200 itérations
     *   - chunk de 1000 : ~60s/chunk estimé < wait_timeout MySQL 260s
     *
     * Modes images :
     *   (défaut)       : images différées → lancer ensuite "wp bihr download-images --all"
     *   --with-images  : après chaque chunk produits, télécharge leurs images en parallèle
     *                    (curl_multi, 40 concurrent) — tout en un, sans étape séparée
     *
     * ## OPTIONS
     *
     * [--offset=<n>]
     * : Décalage de départ dans wp_bihr_products (défaut: 0).
     *
     * [--limit=<n>]
     * : Nombre max de produits à traiter au total (défaut: 0 = tous les non importés).
     *
     * [--chunk=<n>]
     * : Taille d'un chunk de traitement (défaut: 1000 — calibré < 260s MySQL o2switch).
     *
     * [--ids=<ids>]
     * : Liste d'IDs wp_bihr_products séparés par virgule (prioritaire sur offset/limit).
     *
     * [--with-images]
     * : Télécharge les images après chaque chunk via curl_multi (40 concurrent).
     *   Plus lent qu'un import seul mais tout se fait en une commande.
     *
     * [--img-concurrent=<n>]
     * : Connexions cURL simultanées pour les images (défaut: 40, avec --with-images).
     *
     * ## EXAMPLES
     *
     *   # Import complet, images différées (le plus rapide pour les produits)
     *   wp bihr import-products
     *   wp bihr download-images --all
     *
     *   # Tout en un : produits + images dans la même commande
     *   wp bihr import-products --with-images
     *
     *   # Import limité pour test
     *   wp bihr import-products --limit=100 --chunk=100
     */
    public function import_products( $args, $assoc_args ) {
        global $wpdb;

        $chunk_size     = isset( $assoc_args['chunk'] )          ? max( 1, (int) $assoc_args['chunk'] )          : 1000;
        $limit_total    = isset( $assoc_args['limit'] )          ? max( 0, (int) $assoc_args['limit'] )          : 0;
        $offset         = isset( $assoc_args['offset'] )         ? max( 0, (int) $assoc_args['offset'] )         : 0;
        $with_images    = isset( $assoc_args['with-images'] );
        $img_concurrent = isset( $assoc_args['img-concurrent'] ) ? max( 1, (int) $assoc_args['img-concurrent'] ) : 40;
        $skip_images    = true; // toujours différer en import, on télécharge après si --with-images

        $logger = new BihrWI_Logger();
        $sync   = new BihrWI_Product_Sync( $logger );

        // Construire la liste complète des IDs à traiter
        $ids_arg = isset( $assoc_args['ids'] ) ? $assoc_args['ids'] : '';
        if ( ! empty( $ids_arg ) ) {
            $all_ids = array_values( array_filter( array_map( 'intval', explode( ',', $ids_arg ) ) ) );
        } else {
            $table_name = $wpdb->prefix . 'bihr_products';
            $sql_limit  = $limit_total > 0 ? "LIMIT {$limit_total}" : '';
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $all_ids = array_map( 'intval', $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM `{$table_name}` WHERE product_id IS NULL ORDER BY id ASC LIMIT %d OFFSET %d",
                    $limit_total > 0 ? $limit_total : PHP_INT_MAX,
                    $offset
                )
            ) );
        }

        if ( empty( $all_ids ) ) {
            WP_CLI::success( 'Aucun produit à importer.' );
            return;
        }

        $total   = count( $all_ids );
        $success = 0;
        $errors  = 0;
        $chunks  = array_chunk( $all_ids, $chunk_size );

        WP_CLI::log( sprintf(
            'Import de %d produit(s) en %d chunk(s) de %d (images: %s)',
            $total,
            count( $chunks ),
            $chunk_size,
            $skip_images ? 'différées' : 'inline'
        ) );

        foreach ( $chunks as $chunk_index => $chunk_ids ) {
            $chunk_num   = $chunk_index + 1;
            $chunk_start = microtime( true );

            WP_CLI::log( sprintf( '--- Chunk %d/%d (%d produits) ---', $chunk_num, count( $chunks ), count( $chunk_ids ) ) );

            // Précharger toutes les lignes wp_bihr_products du chunk en 1 seul SELECT
            $sync->preload_product_rows( $chunk_ids );

            // Précharger le cache SKU pour ce chunk (élimine N+1 sur wc_product_meta_lookup)
            $sync->preload_product_lookup( $chunk_ids );

            // Précharger toutes les catégories WooCommerce en 1 requête.
            // Le cache PHP statique survit pendant tout le run CLI (1 processus),
            // mais ce preload force le remplissage dès le 1er chunk — sans attendre
            // que ensure_term() le construise produit par produit.
            if ( class_exists( 'BihrWI_Category_Path' ) ) {
                BihrWI_Category_Path::preload_cache();
            }

            // Buffériser les logs : 1 fwrite groupé par chunk au lieu de N syscalls fichier
            $logger->enable_buffer();

            // Différer les recomptages coûteux pendant le chunk
            wp_defer_term_counting( true );
            if ( function_exists( 'wc_defer_product_counting' ) ) {
                wc_defer_product_counting( true );
            }
            // Suspendre clean_post_cache() par-produit : évite le churn de cache
            // objet WP/WC sur chaque $product->save(). On vide une fois en fin de chunk.
            wp_suspend_cache_invalidation( true );

            $i           = 0;
            $link_pairs  = array(); // bihr_id => wc_id, pour batch_update_product_links()

            foreach ( $chunk_ids as $product_id ) {
                $i++;
                try {
                    // skip_link_update=true : on regroupe les UPDATE en fin de chunk
                    $wc_id = $sync->import_to_woocommerce( $product_id, $skip_images, true );
                    if ( $wc_id ) {
                        $link_pairs[ $product_id ] = $wc_id;
                        $success++;
                    } else {
                        $errors++;
                        WP_CLI::warning( "Échec bihr_id={$product_id}" );
                    }
                } catch ( Throwable $e ) {
                    $errors++;
                    WP_CLI::warning( "Erreur bihr_id={$product_id} : " . $e->getMessage() );
                }

                // Vider le cache objet toutes les 200 itérations pour éviter
                // l'accumulation mémoire (les objets sont toujours mis en cache à la
                // lecture même avec wp_suspend_cache_invalidation actif).
                if ( 0 === $i % 200 ) {
                    if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                        wp_cache_flush_runtime();
                    } elseif ( ! wp_using_ext_object_cache() ) {
                        wp_cache_flush();
                    }
                    if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
                        $wpdb->queries = array();
                    }
                }
            }

            // 1 seul INSERT…ON DUPLICATE KEY UPDATE pour tout le chunk (au lieu de N UPDATE individuels)
            $sync->batch_update_product_links( $link_pairs );

            // Écrire tous les logs accumulés pendant le chunk en 1 seule opération disque
            $logger->flush_buffer();
            $logger->disable_buffer();

            // Lever la suspension cache, vider wpdb.
            // Les recomptages de termes sont différés jusqu'à la fin de l'import
            // (voir après la boucle foreach) pour éviter N COUNT() sur tables croissantes.
            wp_suspend_cache_invalidation( false );
            if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                wp_cache_flush_runtime();
            } elseif ( ! wp_using_ext_object_cache() ) {
                wp_cache_flush();
            }
            $wpdb->flush();

            $elapsed = microtime( true ) - $chunk_start;
            WP_CLI::log( sprintf(
                '    → %.1fs (%.2fs/produit) | total: succès=%d erreurs=%d',
                $elapsed,
                $elapsed / count( $chunk_ids ),
                $success,
                $errors
            ) );

            // Avertir si on approche du wait_timeout MySQL (260s)
            if ( $elapsed > 200 ) {
                WP_CLI::warning( sprintf( 'Chunk lent (%.0fs > 200s) — réduire --chunk', $elapsed ) );
            }

            // --with-images : télécharger les images de ce chunk en parallèle avant de continuer
            if ( $with_images ) {
                $img_pending = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                    '_bihr_pending_image_url'
                ) );
                if ( $img_pending > 0 ) {
                    WP_CLI::log( sprintf( '    [images] %d en attente → téléchargement parallèle (%d concurrent)…', $img_pending, $img_concurrent ) );
                    $img_start = microtime( true );
                    // Télécharger exactement les images de ce chunk (count = taille du chunk)
                    $remaining_after = $sync->download_pending_images_parallel( count( $chunk_ids ), $img_concurrent );
                    WP_CLI::log( sprintf(
                        '    [images] → %.1fs | %d restantes (chunks précédents)',
                        microtime( true ) - $img_start,
                        $remaining_after
                    ) );
                }
            }
        }

        // Recomptage des catégories une seule fois en fin d'import.
        WP_CLI::log( 'Recomptage des catégories produits...' );
        wp_defer_term_counting( false );
        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( false );
        }

        WP_CLI::success( sprintf( 'Import terminé. Succès: %d | Erreurs: %d | Total: %d', $success, $errors, $total ) );
    }

    /**
     * Télécharge les images en attente (_bihr_pending_image_url) via curl_multi.
     *
     * En WP-CLI : WP_MAX_MEMORY_LIMIT=512MB, pas de timeout PHP.
     * Calibrage o2switch (64 cores, 115 GB disque) : --batch=2000 --concurrent=40
     *
     * ## OPTIONS
     *
     * [--batch=<n>]
     * : Images par run (défaut: 2000 — calibré pour 512MB WP-CLI o2switch).
     *
     * [--concurrent=<n>]
     * : cURL simultanés par chunk (défaut: 40 — o2switch 64 cores).
     *
     * [--all]
     * : Boucle jusqu'à épuisement de la file d'images.
     *
     * ## EXAMPLES
     *
     *   wp bihr download-images --all
     *   wp bihr download-images --batch=2000 --concurrent=40 --all
     */
    /**
     * Re-synchronise _bihr_pending_image_url depuis wp_bihr_products.image_url.
     *
     * À utiliser après "Télécharger + Fusionner les catalogues" dans l'admin BIHR
     * pour rafraîchir les tokens ?context= Hybris expirés dans les URLs d'images.
     *
     * Workflow :
     *   1. Admin BIHR → Télécharger catalogues → Fusionner
     *   2. wp bihr sync-image-urls
     *   3. wp bihr download-images --all
     *
     * ## EXAMPLES
     *
     *   wp bihr sync-image-urls
     *
     * @subcommand sync-image-urls
     */
    public function sync_image_urls( $args, $assoc_args ) {
        $logger = new BihrWI_Logger();
        $sync   = new BihrWI_Product_Sync( $logger );

        WP_CLI::log( 'Synchronisation des URLs d\'images depuis wp_bihr_products…' );

        $result = $sync->sync_pending_image_urls_from_db();

        WP_CLI::success( sprintf(
            '%d URL(s) mises à jour, %d inchangée(s), %d sans correspondance dans wp_bihr_products.',
            $result['updated'],
            $result['skipped'],
            $result['no_code']
        ) );
    }

    /**
     * Traite la file d'import remplie via « Préparer la file (WP-CLI) » dans l'admin.
     *
     * Workflow recommandé pour importer des produits filtrés sans bloquer le site :
     *   1. Admin WordPress → BIHR Import → appliquer vos filtres
     *   2. Cliquer « Préparer la file (WP-CLI) » → remplit wp_bihr_import_queue avec vos IDs filtrés
     *   3. SSH : wp bihr process-queue --chunk=500
     *
     * Pour le traitement en parallèle sur o2switch (64 cœurs), utiliser --worker-id / --workers,
     * ou générer automatiquement les commandes via « wp bihr parallel-queue --workers=4 ».
     *
     * ## OPTIONS
     *
     * [--chunk=<n>]
     * : Produits par itération (défaut: 500).
     *
     * [--workers=<n>]
     * : Nombre total de workers parallèles (défaut: 1 = mode single-thread).
     *   Chaque worker traite les entrées dont id % workers = worker-id.
     *
     * [--worker-id=<n>]
     * : Index de ce worker, de 0 à (workers - 1) (défaut: 0).
     *
     * [--with-images]
     * : Télécharge les images après chaque chunk (curl_multi, 40 concurrent).
     *
     * [--img-concurrent=<n>]
     * : Connexions cURL simultanées pour les images (défaut: 40, avec --with-images).
     *
     * ## EXAMPLES
     *
     *   wp bihr process-queue
     *   wp bihr process-queue --chunk=500 --with-images
     *   wp bihr process-queue --workers=4 --worker-id=0 --chunk=500
     *
     * @subcommand process-queue
     */
    public function process_queue( $args, $assoc_args ) {
        global $wpdb;

        $chunk_size     = isset( $assoc_args['chunk'] )          ? max( 1, (int) $assoc_args['chunk'] )          : 500;
        $total_workers  = isset( $assoc_args['workers'] )        ? max( 1, (int) $assoc_args['workers'] )        : 1;
        $worker_id      = isset( $assoc_args['worker-id'] )      ? max( 0, (int) $assoc_args['worker-id'] )      : 0;
        $with_images    = isset( $assoc_args['with-images'] );
        $img_concurrent = isset( $assoc_args['img-concurrent'] ) ? max( 1, (int) $assoc_args['img-concurrent'] ) : 40;

        if ( $worker_id >= $total_workers ) {
            WP_CLI::error( sprintf( '--worker-id (%d) doit être inférieur à --workers (%d).', $worker_id, $total_workers ) );
            return;
        }

        $logger = new BihrWI_Logger();
        $sync   = new BihrWI_Product_Sync( $logger );

        $queue_table = $wpdb->prefix . 'bihr_import_queue';

        // Filtre worker : chaque process traite les lignes dont id % total_workers = worker_id
        $worker_clause = $total_workers > 1
            ? $wpdb->prepare( " AND (id %% %d) = %d", $total_workers, $worker_id )
            : '';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $total_pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = 'pending'" . $worker_clause );

        if ( 0 === $total_pending ) {
            WP_CLI::error( 'La file est vide. Utilisez « Préparer la file (WP-CLI) » dans l\'admin WordPress.' );
            return;
        }

        $stats_opt = get_option( 'bihrwi_mass_import_stats', array() );
        $total     = isset( $stats_opt['total'] ) ? (int) $stats_opt['total'] : $total_pending;

        $worker_info = $total_workers > 1 ? sprintf( ' [worker %d/%d]', $worker_id, $total_workers - 1 ) : '';
        WP_CLI::log( sprintf( '%d produits en file (%d déjà traités)%s.', $total_pending, max( 0, $total - $total_pending ), $worker_info ) );
        WP_CLI::log( sprintf( 'Chunk: %d | Images: %s', $chunk_size, $with_images ? 'inline' : 'différées' ) );

        $success = (int) ( $stats_opt['success'] ?? 0 );
        $errors  = (int) ( $stats_opt['errors']  ?? 0 );
        $skipped = (int) ( $stats_opt['skipped'] ?? 0 );

        $chunk_num = 0;

        while ( true ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, bihr_id FROM `{$queue_table}` WHERE status = 'pending'{$worker_clause} ORDER BY id ASC LIMIT %d",
                $chunk_size
            ) );

            if ( empty( $rows ) ) {
                break;
            }

            $chunk_num++;
            $chunk_start = microtime( true );
            $bihr_ids    = array_map( fn( $r ) => (int) $r->bihr_id, $rows );

            // Une référence a pu être importée après la préparation de la file.
            // La re-vérifier avant import évite de mettre à jour un produit déjà lié.
            $unimported_ids = $sync->filter_unimported_products( $bihr_ids );
            $unimported_set = array_flip( $unimported_ids );
            $rows_to_skip   = array();
            $rows_to_process = array();
            foreach ( $rows as $row ) {
                if ( isset( $unimported_set[ (int) $row->bihr_id ] ) ) {
                    $rows_to_process[] = $row;
                } else {
                    $rows_to_skip[] = $row;
                }
            }

            if ( ! empty( $rows_to_skip ) ) {
                $skip_ids = array_map( function( $row ) { return (int) $row->id; }, $rows_to_skip );
                $ph = implode( ',', array_fill( 0, count( $skip_ids ), '%d' ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $wpdb->query( $wpdb->prepare( "UPDATE `{$queue_table}` SET status='done' WHERE id IN ({$ph})", $skip_ids ) );
                $skipped += count( $skip_ids );
                WP_CLI::log( sprintf( '    → %d déjà importé(s), ignoré(s)', count( $skip_ids ) ) );
            }

            if ( empty( $rows_to_process ) ) {
                update_option( 'bihrwi_mass_import_stats', array(
                    'total'      => $total,
                    'started_at' => $stats_opt['started_at'] ?? time(),
                    'success'    => $success,
                    'skipped'    => $skipped,
                    'errors'     => $errors,
                ) );
                continue;
            }

            $rows     = $rows_to_process;
            $bihr_ids = array_map( fn( $r ) => (int) $r->bihr_id, $rows );

            WP_CLI::log( sprintf(
                '--- Chunk %d (%d produits | %d/%d traités) ---',
                $chunk_num,
                count( $rows ),
                $success + $skipped + $errors,
                $total
            ) );

            $sync->preload_product_rows( $bihr_ids );
            $sync->preload_product_lookup( $bihr_ids );
            if ( class_exists( 'BihrWI_Category_Path' ) ) {
                BihrWI_Category_Path::preload_cache();
            }
            $logger->enable_buffer();

            wp_defer_term_counting( true );
            if ( function_exists( 'wc_defer_product_counting' ) ) {
                wc_defer_product_counting( true );
            }
            wp_suspend_cache_invalidation( true );

            $done_ids   = array();
            $error_ids  = array();
            $link_pairs = array();
            $i          = 0;

            foreach ( $rows as $row ) {
                $i++;
                try {
                    $wc_id = $sync->import_to_woocommerce( (int) $row->bihr_id, true, true );
                    if ( $wc_id ) {
                        $success++;
                        $done_ids[]                        = (int) $row->id;
                        $link_pairs[ (int) $row->bihr_id ] = $wc_id;
                    } else {
                        $errors++;
                        $error_ids[] = (int) $row->id;
                        WP_CLI::warning( "Échec bihr_id={$row->bihr_id}" );
                    }
                } catch ( Throwable $e ) {
                    $errors++;
                    $error_ids[] = (int) $row->id;
                    WP_CLI::warning( "Erreur bihr_id={$row->bihr_id} : " . $e->getMessage() );
                }

                if ( 0 === $i % 200 ) {
                    if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                        wp_cache_flush_runtime();
                    } elseif ( ! wp_using_ext_object_cache() ) {
                        wp_cache_flush();
                    }
                    if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
                        $wpdb->queries = array();
                    }
                }
            }

            $sync->batch_update_product_links( $link_pairs );
            $logger->flush_buffer();
            $logger->disable_buffer();

            wp_suspend_cache_invalidation( false );
            if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                wp_cache_flush_runtime();
            } elseif ( ! wp_using_ext_object_cache() ) {
                wp_cache_flush();
            }
            // Ne pas recompter les termes à chaque chunk : coût O(n produits) × O(catégories).
            // Le recomptage se fait une seule fois après la boucle complète (voir ci-dessous).

            if ( ! empty( $done_ids ) ) {
                $ph = implode( ',', array_fill( 0, count( $done_ids ), '%d' ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $wpdb->query( $wpdb->prepare( "UPDATE `{$queue_table}` SET status='done' WHERE id IN ({$ph})", $done_ids ) );
            }
            if ( ! empty( $error_ids ) ) {
                $ph = implode( ',', array_fill( 0, count( $error_ids ), '%d' ) );
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $wpdb->query( $wpdb->prepare( "UPDATE `{$queue_table}` SET status='error' WHERE id IN ({$ph})", $error_ids ) );
            }

            update_option( 'bihrwi_mass_import_stats', array(
                'total'      => $total,
                'started_at' => $stats_opt['started_at'] ?? time(),
                'success'    => $success,
                'skipped'    => $skipped,
                'errors'     => $errors,
            ) );

            $wpdb->flush();
            $elapsed = microtime( true ) - $chunk_start;

            WP_CLI::log( sprintf(
                '    → %.1fs (%.2fs/produit) | succès=%d erreurs=%d',
                $elapsed,
                count( $rows ) > 0 ? $elapsed / count( $rows ) : 0,
                $success,
                $errors
            ) );

            if ( $with_images && ! empty( $link_pairs ) ) {
                $img_pending = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                    '_bihr_pending_image_url'
                ) );
                if ( $img_pending > 0 ) {
                    WP_CLI::log( sprintf( '    [images] %d en attente → téléchargement (%d concurrent)…', $img_pending, $img_concurrent ) );
                    $img_start = microtime( true );
                    $remaining = $sync->download_pending_images_parallel( count( $rows ), $img_concurrent );
                    WP_CLI::log( sprintf( '    [images] → %.1fs | %d restantes', microtime( true ) - $img_start, $remaining ) );
                }
            }
        }

        // Recomptage des catégories une seule fois en fin d'import.
        WP_CLI::log( 'Recomptage des catégories produits...' );
        wp_defer_term_counting( false );
        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( false );
        }

        WP_CLI::success( sprintf(
            'File traitée. Succès: %d | Déjà importés ignorés: %d | Erreurs: %d | Total: %d',
            $success,
            $skipped,
            $errors,
            $total
        ) );
    }

    /**
     * Affiche les commandes WP-CLI à lancer en parallèle pour vider la file d'import.
     *
     * Pratique sur o2switch (64 cœurs) : lance N terminaux SSH avec les commandes affichées.
     * Chaque worker traite sa tranche (id % workers = worker_id), sans conflit de lignes.
     *
     * ## OPTIONS
     *
     * [--workers=<n>]
     * : Nombre de processus parallèles à générer (défaut: 4).
     *
     * [--chunk=<n>]
     * : Taille de chunk à injecter dans chaque commande générée (défaut: 500).
     *
     * [--with-images]
     * : Ajoute --with-images à chaque commande générée.
     *
     * ## EXAMPLES
     *
     *   wp bihr parallel-queue --workers=4
     *   wp bihr parallel-queue --workers=8 --chunk=300
     *
     * @subcommand parallel-queue
     */
    public function parallel_queue( $args, $assoc_args ) {
        global $wpdb;

        $total_workers = isset( $assoc_args['workers'] ) ? max( 2, (int) $assoc_args['workers'] ) : 4;
        $chunk         = isset( $assoc_args['chunk'] )   ? max( 1, (int) $assoc_args['chunk'] )   : 500;
        $with_images   = isset( $assoc_args['with-images'] ) ? ' --with-images' : '';

        $queue_table   = $wpdb->prefix . 'bihr_import_queue';
        $total_pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = 'pending'" );

        if ( 0 === $total_pending ) {
            WP_CLI::error( 'La file est vide. Utilisez « Préparer la file (WP-CLI) » dans l\'admin WordPress.' );
            return;
        }

        WP_CLI::log( sprintf( '%d produits en attente — %d workers :', $total_pending, $total_workers ) );
        WP_CLI::log( '' );

        for ( $i = 0; $i < $total_workers; $i++ ) {
            WP_CLI::log( sprintf(
                'wp bihr process-queue --workers=%d --worker-id=%d --chunk=%d%s',
                $total_workers,
                $i,
                $chunk,
                $with_images
            ) );
        }

        WP_CLI::log( '' );
        WP_CLI::log( 'Lancez chaque commande dans un terminal SSH séparé pour le traitement parallèle.' );
    }

    public function download_images( $args, $assoc_args ) {
        global $wpdb;

        $batch      = isset( $assoc_args['batch'] )      ? max( 1, (int) $assoc_args['batch'] )      : 2000;
        $concurrent = isset( $assoc_args['concurrent'] ) ? max( 1, (int) $assoc_args['concurrent'] ) : 40;
        $loop_all   = isset( $assoc_args['all'] );

        $logger = new BihrWI_Logger();
        $sync   = new BihrWI_Product_Sync( $logger );

        $total_processed = 0;
        $run = 0;

        do {
            $pending = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                '_bihr_pending_image_url'
            ) );

            if ( 0 === $pending ) {
                WP_CLI::success( 'Toutes les images ont été téléchargées.' );
                break;
            }

            $run++;
            WP_CLI::log( sprintf(
                'Run #%d — %d en attente, traitement de %d (concurrent=%d)…',
                $run, $pending, min( $batch, $pending ), $concurrent
            ) );

            $run_start = microtime( true );
            $remaining = $sync->download_pending_images_parallel( $batch, $concurrent );
            if ( $loop_all && $remaining >= $pending ) {
                WP_CLI::error( 'La file ne diminue pas. Vérifiez les journaux BIHR avant de relancer le téléchargement.' );
            }
            $done_this_run = max( 0, $pending - $remaining );
            $total_processed += $done_this_run;

            WP_CLI::log( sprintf(
                '  → %d traitées en %.1fs | %d restantes',
                $done_this_run,
                microtime( true ) - $run_start,
                $remaining
            ) );

        } while ( $loop_all && $remaining > 0 );

        WP_CLI::success( sprintf( 'Téléchargement terminé. Total : %d image(s).', $total_processed ) );
    }

    /**
     * Arrête tous les processus WP-CLI d'import BIHR en cours.
     *
     * @subcommand kill-import
     */
    public function kill_import( $args, $assoc_args ) {
        $patterns    = array( 'wp bihr import_products', 'wp bihr process_queue', 'wp bihr parallel_queue' );
        $current_pid = getmypid();
        $killed      = 0;

        foreach ( $patterns as $pattern ) {
            $raw = (string) shell_exec( 'pgrep -fa ' . escapeshellarg( $pattern ) . ' 2>/dev/null' );
            if ( empty( $raw ) ) {
                continue;
            }
            foreach ( explode( "\n", trim( $raw ) ) as $line ) {
                if ( empty( $line ) ) {
                    continue;
                }
                $parts = explode( ' ', $line, 2 );
                $pid   = (int) $parts[0];
                if ( $pid <= 0 || $pid === $current_pid ) {
                    continue;
                }
                WP_CLI::log( sprintf( 'Arrêt PID %d : %s', $pid, isset( $parts[1] ) ? $parts[1] : '' ) );
                if ( function_exists( 'posix_kill' ) ) {
                    posix_kill( $pid, 15 );
                    sleep( 2 );
                    if ( posix_kill( $pid, 0 ) ) {
                        posix_kill( $pid, 9 );
                    }
                } else {
                    shell_exec( 'kill -9 ' . (int) $pid );
                }
                $killed++;
            }
        }

        if ( $killed > 0 ) {
            WP_CLI::success( sprintf( '%d processus arrêté(s).', $killed ) );
        } else {
            WP_CLI::success( "Aucun processus d'import en cours." );
        }
    }
}
