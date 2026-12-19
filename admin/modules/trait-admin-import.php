<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Import {
    /**
     * AJAX : traite un batch depuis la queue sans planifier de cron (mode navigateur).
     * Appelé en boucle par JavaScript jusqu'à ce que done=true soit retourné.
     */
    public function ajax_browser_import_chunk() {
        check_ajax_referer( 'bihrwi_browser_import_nonce', '_wpnonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé', 403 );
        }

        @set_time_limit( 360 );
        BihrWI_Tasks::lock_import_request();
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';

        // skip_ai=true → pas d'appel OpenAI → import ~10x plus rapide
        $skip_ai    = ! empty( $_POST['skip_ai'] ) && '1' === $_POST['skip_ai'];
        // Sans IA : 100 produits × ~0,25s = ~25s. Avec IA : 10 × ~2s = ~20s (safer).
        $batch_size = $skip_ai ? 100 : 10;

        $pending = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = 'pending'"
        );

        if ( 0 === $pending ) {
            $stats = get_option( 'bihrwi_mass_import_stats', array() );
            delete_option( 'bihrwi_mass_import_stats' );
            wp_send_json_success( array(
                'done'    => true,
                'pending' => 0,
                'success' => (int) ( $stats['success'] ?? 0 ),
                'errors'  => (int) ( $stats['errors'] ?? 0 ),
                'total'   => (int) ( $stats['total'] ?? 0 ),
                'percent' => 100.0,
            ) );
            return;
        }

        // Le verrou commun empêche un autre lot de sélectionner les mêmes lignes.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, bihr_id FROM `{$queue_table}` WHERE status='pending' ORDER BY id LIMIT %d",
            $batch_size
        ) );
        if ( empty( $rows ) ) {
            wp_send_json_error( 'Lecture du lot impossible.', 503 );
            return;
        }

        $stats   = get_option( 'bihrwi_mass_import_stats', array( 'total' => 0, 'success' => 0, 'errors' => 0 ) );
        $success = (int) ( $stats['success'] ?? 0 );
        $errors  = (int) ( $stats['errors'] ?? 0 );
        $total   = (int) ( $stats['total'] ?? 0 );

        $batch_bihr_ids = array_map( function( $r ) { return (int) $r->bihr_id; }, $rows );
        $unimported_ids = $this->product_sync->filter_unimported_products( $batch_bihr_ids );
        $unimported_set = array_flip( $unimported_ids );
        $rows_to_skip    = array();
        $rows_to_process = array();
        foreach ( $rows as $r ) {
            if ( isset( $unimported_set[ (int) $r->bihr_id ] ) ) {
                $rows_to_process[] = $r;
            } else {
                $rows_to_skip[] = $r;
            }
        }

        if ( ! empty( $rows_to_skip ) ) {
            $skip_ids = array_map( function( $r ) { return (int) $r->id; }, $rows_to_skip );
            $ph = implode( ',', array_fill( 0, count( $skip_ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->query( $wpdb->prepare( "UPDATE `{$queue_table}` SET status='done' WHERE id IN ({$ph})", $skip_ids ) );
            $success += count( $rows_to_skip );
        }

        if ( ! empty( $rows_to_process ) ) {
            $proc_bihr_ids = array_map( function( $r ) { return (int) $r->bihr_id; }, $rows_to_process );
            $this->product_sync->preload_product_rows( $proc_bihr_ids );
            $this->product_sync->preload_product_lookup( $proc_bihr_ids );
            // Précharger toutes les catégories WooCommerce en 1 requête.
            // Sans ça, chaque chunk AJAX repart d'un cache vide et fait jusqu'à
            // 3 get_terms() par produit pour les mêmes catégories (N×3 requêtes).
            if ( class_exists( 'BihrWI_Category_Path' ) ) {
                BihrWI_Category_Path::preload_cache();
            }

            if ( function_exists( 'wc_defer_product_counting' ) ) {
                wc_defer_product_counting( true );
            }
            wp_defer_term_counting( true );
            // Suspendre clean_post_cache() par-produit pendant le batch.
            // WooCommerce/WordPress invalide le cache objet sur chaque save() ;
            // on suspend ce churn et on vide une fois en fin de batch.
            wp_suspend_cache_invalidation( true );

            $this->logger->set_min_level( BihrWI_Logger::LEVEL_WARN );
            $this->logger->enable_buffer();
            $this->product_sync->reset_margin_cache();

            $done_ids   = array();
            $error_ids  = array();
            $link_pairs = array(); // bihr_id => wc_id, pour batch UPDATE en fin de chunk
            foreach ( $rows_to_process as $row ) {
                $queue_id   = (int) $row->id;
                $product_id = (int) $row->bihr_id;
                try {
                    // skip_link_update=true : regroupe les UPDATE product_id en 1 requête
                    // en fin de chunk (même pattern que le CLI — évite N UPDATE individuels)
                    $wc_id = $this->product_sync->import_to_woocommerce( $product_id, true, true, $skip_ai );
                    if ( $wc_id ) {
                        $success++;
                        $done_ids[]                = $queue_id;
                        $link_pairs[ $product_id ] = $wc_id;
                    } else {
                        $errors++;
                        $error_ids[] = $queue_id;
                    }
                } catch ( Throwable $e ) {
                    $errors++;
                    $error_ids[] = $queue_id;
                }
            }

            // 1 seul INSERT…ON DUPLICATE KEY UPDATE pour tout le batch
            $this->product_sync->batch_update_product_links( $link_pairs );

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

            $wpdb->flush();
            wp_suspend_cache_invalidation( false );
            if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
                wp_cache_flush_runtime();
            } elseif ( ! wp_using_ext_object_cache() ) {
                wp_cache_flush();
            }
            if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES ) {
                $wpdb->queries = array();
            }

            // NE PAS appeler wp_defer_term_counting(false) ici.
            // Cela déclencherait un COUNT(*) sur wp_term_relationships pour chaque
            // catégorie touchée dans ce batch — coût O(n produits importés) × O(catégories).
            // À 1500 produits, 50 COUNT queries sur 1500+ lignes à chaque chunk.
            // Le recomptage complet est fait une seule fois à la fin (done=true).

            $this->logger->flush_buffer();
            $this->logger->disable_buffer();
            $this->logger->set_min_level( BihrWI_Logger::LEVEL_DEBUG );
        }

        $stats['success'] = $success;
        $stats['errors']  = $errors;
        update_option( 'bihrwi_mass_import_stats', $stats );

        $new_pending = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = %s",
            'pending'
        ) );

        // Recomptage complet des catégories uniquement quand l'import est terminé.
        // Fait une seule fois au lieu de N fois (une par chunk).
        if ( 0 === $new_pending ) {
            wp_defer_term_counting( false );
            if ( function_exists( 'wc_defer_product_counting' ) ) {
                wc_defer_product_counting( false );
            }
        }

        $done_count = $success + $errors;
        $percent = $new_pending ? min( 99.9, round( 100 * $done_count / max( 1, $total ), 1 ) ) : 100;

        wp_send_json_success( array(
            'done'    => ( 0 === $new_pending ),
            'pending' => $new_pending,
            'total'   => $total,
            'success' => $success,
            'errors'  => $errors,
            'percent' => $percent,
        ) );
    }

    /**
     * Tâche WP‑Cron : traite un batch de produits depuis wp_bihr_import_queue.
     * - Skip images (téléchargées par bihrwi_mass_image_event en parallèle).
     * - Batch de 30 produits pour tenir dans 60s sur o2switch mutualisé.
     * - Logs réduits : un seul log de jalon par batch + les erreurs seulement.
     */
    public function run_mass_import_batch() {
        global $wpdb;
        @set_time_limit( 360 );

        $queue_table = $wpdb->prefix . 'bihr_import_queue';
        $batch_size = 60;
        $previous_defer = wp_defer_term_counting();

        // Nombre de produits restants (requête légère)
        $pending = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = %s",
            'pending'
        ) );

        if ( 0 === $pending ) {
            $stats = get_option( 'bihrwi_mass_import_stats', array() );
            $this->logger->log( sprintf(
                '[Mass Import] Terminé. Succès: %d / Erreurs: %d',
                $stats['success'] ?? 0,
                $stats['errors'] ?? 0
            ) );
            delete_option( 'bihrwi_mass_import_stats' );
            return;
        }

        // Sélectionner le prochain batch (ORDER BY id ASC garantit la progression FIFO)
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, bihr_id FROM `{$queue_table}` WHERE status = 'pending' ORDER BY id ASC LIMIT %d",
            $batch_size
        ) );

        if ( empty( $rows ) ) {
            return;
        }

        $stats   = get_option( 'bihrwi_mass_import_stats', array( 'total' => 0, 'success' => 0, 'errors' => 0 ) );
        $success = (int) ( $stats['success'] ?? 0 );
        $errors  = (int) ( $stats['errors'] ?? 0 );
        $total   = (int) ( $stats['total'] ?? 0 );
        $done    = $total - $pending;

        $this->logger->log( sprintf(
            '[Mass Import] Batch %d–%d / %d (succès=%d, erreurs=%d)',
            $done + 1,
            $done + count( $rows ),
            $total,
            $success,
            $errors
        ) );

        // Exclure les produits déjà importés (product_id IS NOT NULL dans wp_bihr_products)
        $batch_bihr_ids = array_map( function ( $r ) { return (int) $r->bihr_id; }, $rows );
        $unimported_ids = $this->product_sync->filter_unimported_products( $batch_bihr_ids );
        $unimported_set = array_flip( $unimported_ids );
        $rows_to_skip   = array();
        $rows_to_process = array();
        foreach ( $rows as $r ) {
            if ( isset( $unimported_set[ (int) $r->bihr_id ] ) ) {
                $rows_to_process[] = $r;
            } else {
                $rows_to_skip[] = $r;
            }
        }
        // Bulk UPDATE des ignorés (déjà importés) — 1 requête au lieu de N
        if ( ! empty( $rows_to_skip ) ) {
            $skip_ids = array_map( function( $r ) { return (int) $r->id; }, $rows_to_skip );
            $ph       = implode( ',', array_fill( 0, count( $skip_ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->query( $wpdb->prepare( "UPDATE `{$queue_table}` SET status='done' WHERE id IN ({$ph})", $skip_ids ) );
            $success += count( $skip_ids );
        }
        $rows = $rows_to_process;

        if ( empty( $rows ) ) {
            $this->logger->log( '[Mass Import] Batch ignoré : tous les produits sont déjà importés.' );
            $stats['success'] = $success;
            $stats['errors']  = $errors;
            update_option( 'bihrwi_mass_import_stats', $stats );
            return;
        }

        $batch_bihr_ids = $unimported_ids;
        $this->product_sync->preload_product_rows( $batch_bihr_ids );
        $this->product_sync->preload_product_lookup( $batch_bihr_ids );

        // Désactiver les recomptages WooCommerce et WordPress pendant le batch
        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( true );
        }
        if ( function_exists( 'wc_defer_transaction_requests' ) ) {
            wc_defer_transaction_requests( true );
        }
        wp_defer_term_counting( true );

        // Supprimer les logs debug/info pendant le batch (réduit ~1200 syscalls/150 produits).
        // Les logs d'erreur (LEVEL_ERROR) et les appels directs à log() passent toujours.
        $this->logger->set_min_level( BihrWI_Logger::LEVEL_WARN );
        // Bufferiser les logs en mémoire : un seul write disque par batch au lieu d'un par produit.
        $this->logger->enable_buffer();

        // Forcer le rechargement des marges (cache static) en début de batch.
        $this->product_sync->reset_margin_cache();

        $batch_start = microtime( true );
        $batch_count = count( $rows );
        $done_ids    = array();
        $error_ids   = array();
        $i = 0;
        foreach ( $rows as $row ) {
            $queue_id   = (int) $row->id;
            $product_id = (int) $row->bihr_id;

            try {
                $wc_id = $this->product_sync->import_to_woocommerce( $product_id, true );
                if ( $wc_id ) {
                    $success++;
                    $done_ids[] = $queue_id;
                } else {
                    $errors++;
                    $error_ids[] = $queue_id;
                    $this->logger->log( "[Mass Import] Échec bihr_id={$product_id}" );
                }
            } catch ( Throwable $e ) {
                $errors++;
                $error_ids[] = $queue_id;
                $this->logger->log( "[Mass Import] Erreur bihr_id={$product_id} : " . $e->getMessage() );
            }

            if ( microtime( true ) - $batch_start >= 20 ) {
                break;
            }
            $i++;
            if ( 0 === $i % 50 ) {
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

        // Bulk UPDATE : 2 requêtes au lieu de 500 (une par produit)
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

        // Vider les résultats wpdb accumulés pendant le batch
        $wpdb->flush();

        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( false );
        }
        wp_defer_term_counting( $previous_defer );

        if ( function_exists( 'wc_defer_transaction_requests' ) ) {
            wc_defer_transaction_requests( false );
        }
        $elapsed = microtime( true ) - $batch_start;

        // Restaurer le niveau de log normal après le batch
        $batch_count = count( $done_ids ) + count( $error_ids );
        $this->logger->log( sprintf(
            '[Mass Import] Batch %d produits en %.1fs (%.2fs/produit)',
            $batch_count,
            $elapsed,
            $elapsed / max( $batch_count, 1 )
        ) );
        $this->logger->flush_buffer();
        $this->logger->disable_buffer();
        $this->logger->set_min_level( BihrWI_Logger::LEVEL_DEBUG );

        // Sauvegarder les stats (petit tableau, pas de sérialisation de 83 000 IDs)
        $stats['success'] = $success;
        $stats['errors']  = $errors;
        update_option( 'bihrwi_mass_import_stats', $stats );

        BihrWI_Image_Queue::schedule();


    }
}
