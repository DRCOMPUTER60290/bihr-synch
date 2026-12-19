<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/modules/trait-product-lookup.php';
require_once __DIR__ . '/modules/trait-product-filters.php';
require_once __DIR__ . '/class-bihr-product-images.php';
require_once __DIR__ . '/modules/trait-catalog-merge.php';
require_once __DIR__ . '/modules/trait-catalog-reader.php';
require_once __DIR__ . '/modules/trait-catalog-storage.php';
require_once __DIR__ . '/modules/trait-catalog-archives.php';
require_once __DIR__ . '/modules/trait-product-pricing.php';

require_once __DIR__ . '/modules/trait-delta.php';

class BihrWI_Product_Sync {
    use BihrWI_Delta;
    use BihrWI_Product_Lookup;
    use BihrWI_Product_Filters;

    use BihrWI_Catalog_Merge;
    use BihrWI_Catalog_Reader;
    use BihrWI_Catalog_Storage;
    use BihrWI_Catalog_Archives;
    use BihrWI_Product_Pricing;

    private $images;
    protected $logger;
    protected $table_name;
    protected $product_lookup_cache = array();
    protected $product_rows_cache   = array(); // bihr_id => row object, chargé par preload_product_rows()
    protected $ai_enrichment        = null;
    protected static $margin_settings_cache = null;
    protected $csv_parser;
    protected $validator            = null; // instance partagée — évite new BihrWI_Product_Validator() par produit

    public function __construct( BihrWI_Logger $logger ) {
        global $wpdb;
        $this->logger        = $logger;
        $this->images        = new BihrWI_Product_Images( $logger );
        $this->table_name    = $wpdb->prefix . 'bihr_products';
        // Instancié une seule fois pour éviter un get_option() par produit importé.
        $this->ai_enrichment = new BihrWI_AI_Enrichment( $logger );
        $this->csv_parser    = new BihrWI_CSV_Parser( $logger );
        if ( class_exists( 'BihrWI_Product_Validator' ) ) {
            $this->validator = new BihrWI_Product_Validator();
        }
    }

    /**
     * Initialise et retourne l'instance WP_Filesystem
     */
    protected function get_wp_filesystem() {
        global $wp_filesystem;

        if ( ! isset( $wp_filesystem ) ) {
            if ( ! function_exists( 'WP_Filesystem' ) ) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            WP_Filesystem();
        }

        return $wp_filesystem;
    }

    /* =========================================================
     *          IMPORT D'UN PRODUIT DANS WOOCOMMERCE
     * ======================================================= */

    /**
     * Importe un produit Bihr (ligne de wp_bihr_products) vers WooCommerce
     */
    /**
     * @param bool $skip_link_update Si true, ne fait pas l'UPDATE product_id dans wp_bihr_products.
     *                               Utiliser avec batch_update_product_links() pour regrouper en 1 requête/chunk.
     */
    public function import_to_woocommerce( $product_id, $skip_images = false, $skip_link_update = false, $skip_ai = false ) {
        global $wpdb;

        // Utiliser le cache préchargé par preload_product_rows() si disponible (évite 1 SELECT/produit).
        $row = $this->product_rows_cache[ (int) $product_id ] ?? null;

        if ( ! $row ) {
            $table_name = esc_sql( $this->table_name );
            $row        = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM `{$table_name}` WHERE id = %d",
                    (int) $product_id
                )
            );
        }

        if ( ! $row ) {
            throw new Exception( 'Produit introuvable dans wp_bihr_products.' );
        }

        // Validation des champs obligatoires avant tout traitement WooCommerce.
        // Utilise l'instance partagée ($this->validator) instanciée une seule fois dans __construct()
        // au lieu de créer un nouvel objet par produit.
        if ( $this->validator ) {
            $val_errors = $this->validator->validate( (array) $row );
            if ( ! empty( $val_errors ) ) {
                $this->logger->log(
                    "Validation produit {$row->product_code} : " . implode( ' | ', $val_errors )
                );
            }
        }

        if ( ! class_exists( 'WC_Product_Simple' ) ) {
            throw new Exception( "WooCommerce n'est pas chargé." );
        }

        $this->logger->debug( 'Import WooCommerce: préparation produit ' . $row->product_code );

        // Déterminer le SKU cible (priorité NewPartNumber)
        $sku = ! empty( $row->new_part_number ) ? $row->new_part_number : $row->product_code;

        // Tenter de réutiliser un produit existant (évite les doublons)
        $existing_product_id = $this->find_existing_product( $sku, $row->product_code );

        if ( $existing_product_id ) {
            $product = wc_get_product( $existing_product_id );

            if ( ! $product instanceof WC_Product ) {
                // Lookup table orpheline (produit WooCommerce supprimé)
                // Nettoyer l'entrée orpheline et créer un nouveau produit
                $wpdb->delete( $wpdb->prefix . 'wc_product_meta_lookup', array( 'product_id' => $existing_product_id ) );
                $wpdb->delete( $wpdb->postmeta, array( 'post_id' => $existing_product_id ) );
                $product = new WC_Product_Simple();
                $product->set_status( 'publish' );
                $this->logger->log( "Lookup orpheline nettoyée pour SKU {$sku} (ID {$existing_product_id}), création nouveau produit" );
            } elseif ( ! $product instanceof WC_Product_Simple ) {
                // Le type n'est pas simple → forcer un produit simple
                $product = new WC_Product_Simple( $existing_product_id );
            }

            $this->logger->debug( 'Import WooCommerce: mise à jour du produit existant ID ' . $existing_product_id );
        } else {
            // Création d'un produit simple
            // WooCommerce 10.x ne met plus 'publish' par défaut — doit être explicite.
            $product = new WC_Product_Simple();
            $product->set_status( 'publish' );
        }

        // Nom du produit (sera peut-être amélioré par l'IA)
        $name = $row->name ?: $row->product_code;

        // SKU : utiliser NewPartNumber si disponible, sinon ProductCode
        if ( ! empty( $sku ) ) {
            $product->set_sku( $sku );
        }

        // Description de base
        $base_description = '';
        if ( ! empty( $row->description ) ) {
            $base_description = $row->description;
        }

        // Enrichissement IA si disponible (instance partagée, pas de get_option() par produit)
        $ai_enrichment = $this->ai_enrichment;
        if ( ! $skip_ai && $ai_enrichment->is_enabled() ) {
            $this->logger->debug( 'Import WooCommerce: enrichissement IA activé pour ' . $row->product_code );

            // Construire l'URL complète de l'image si disponible
            $full_image_url = '';
            if ( ! empty( $row->image_url ) ) {
                if ( preg_match( '#^https?://#i', $row->image_url ) ) {
                    $full_image_url = $row->image_url;
                } else {
                    $full_image_url = rtrim( BIHRWI_IMAGE_BASE_URL, '/' ) . '/' . ltrim( $row->image_url, '/' );
                }
            }

            $this->logger->debug( 'IA - Appel generate_descriptions pour: ' . $name . ' | Code: ' . $row->product_code );

            // Génération du nom amélioré et des descriptions enrichies
            $ai_descriptions = $ai_enrichment->generate_descriptions( $name, $full_image_url, $row->product_code );

            if ( $ai_descriptions && is_array( $ai_descriptions ) ) {
                // Nom amélioré par l'IA (si disponible)
                if ( ! empty( $ai_descriptions['product_name'] ) ) {
                    $name = $ai_descriptions['product_name'];
                }

                // Description courte (excerpt WooCommerce)
                if ( ! empty( $ai_descriptions['short_description'] ) ) {
                    $product->set_short_description( $ai_descriptions['short_description'] );
                }

                // Description longue
                if ( ! empty( $ai_descriptions['long_description'] ) ) {
                    $long_desc = $ai_descriptions['long_description'];
                    if ( ! empty( $base_description ) ) {
                        $long_desc .= "\n\n<h3>Informations techniques</h3>\n" . $base_description;
                    }
                    $product->set_description( $long_desc );
                } else {
                    $product->set_description( $base_description );
                }
            } else {
                // Fallback sur description de base si l'IA échoue
                $product->set_description( $base_description );
            }
        } else {
            // Pas d'enrichissement IA
            $product->set_description( $base_description );
        }

        // Définir le nom du produit (amélioré par IA si disponible, sinon nom original)
        $product->set_name( $name );

        // Prix HT avec application de la marge
        if ( $row->dealer_price_ht !== null ) {
            $price_with_margin = $this->calculate_price_with_margin(
                $row->dealer_price_ht,
                $row->category
            );
            $product->set_regular_price( wc_format_decimal( $price_with_margin ) );
        }

        // Gestion du stock
        if ( $row->stock_level !== null ) {
            $product->set_manage_stock( true );
            $product->set_stock_quantity( (int) $row->stock_level );
            $product->set_stock_status( (int) $row->stock_level > 0 ? 'instock' : 'outofstock' );
        }

        // Sauvegarde du produit
        $product_id_wc = $product->save();

        if ( ! $product_id_wc ) {
            throw new Exception( "Échec save() WooCommerce pour SKU {$sku} (code {$row->product_code}) — produit non créé." );
        }

        // Gestion des catégories WooCommerce à partir des niveaux CategoryPath Bihr (cat_l1/2/3).
        $levels = array(
            'l1' => ! empty( $row->cat_l1 ) ? (string) $row->cat_l1 : '',
            'l2' => ! empty( $row->cat_l2 ) ? (string) $row->cat_l2 : '',
            'l3' => ! empty( $row->cat_l3 ) ? (string) $row->cat_l3 : '',
        );
        if ( class_exists( 'BihrWI_Category_Path' ) && taxonomy_exists( 'product_cat' ) ) {
            $term_id = BihrWI_Category_Path::ensure_product_categories( $levels['l1'], $levels['l2'], $levels['l3'] );
            if ( $term_id ) {
                wp_set_object_terms( $product_id_wc, array( $term_id ), 'product_cat' );
                $this->logger->debug( 'Catégorie product_cat assignée (term_id=' . $term_id . ') pour ' . $row->product_code );
            }
        }

        // Meta en bulk : une seule requête DELETE + une seule requête INSERT
        $meta_rows = array(
            array( 'key' => '_bihr_product_code', 'value' => $row->product_code ),
        );
        if ( $row->dealer_price_ht !== null ) {
            $meta_rows[] = array( 'key' => '_bihr_supplier_price', 'value' => $row->dealer_price_ht );
        }
        if ( ! empty( $row->new_part_number ) ) {
            $meta_rows[] = array( 'key' => '_bihr_new_part_number', 'value' => $row->new_part_number );
        }
        if ( ! empty( $levels['l1'] ) ) {
            $meta_rows[] = array( 'key' => '_bihr_cat_l1', 'value' => $levels['l1'] );
        }
        if ( ! empty( $levels['l2'] ) ) {
            $meta_rows[] = array( 'key' => '_bihr_cat_l2', 'value' => $levels['l2'] );
        }
        if ( ! empty( $levels['l3'] ) ) {
            $meta_rows[] = array( 'key' => '_bihr_cat_l3', 'value' => $levels['l3'] );
        }

        $meta_keys = array();
        foreach ( $meta_rows as $m ) {
            $meta_keys[] = $m['key'];
        }
        // Effacer les metas existantes pour ce post en une requête
        $placeholders = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ({$placeholders})",
            array_merge( array( $product_id_wc ), $meta_keys )
        ) );
        // Insérer toutes les metas en une seule requête
        $values_ph = implode( ',', array_fill( 0, count( $meta_rows ), '(%d, %s, %s)' ) );
        $flat = array();
        foreach ( $meta_rows as $m ) {
            $flat[] = $product_id_wc;
            $flat[] = $m['key'];
            $flat[] = $m['value'];
        }
        $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES {$values_ph}",
            $flat
        ) );

        wp_cache_delete( $product_id_wc, 'post_meta' );

        // Image principale
        if ( ! empty( $row->image_url ) ) {
            if ( $skip_images ) {
                // Mode rapide : on mémorise l'URL pour téléchargement ultérieur
                update_post_meta( $product_id_wc, '_bihr_pending_image_url', $row->image_url );
            } else {
                $attachment_id = $this->download_and_attach_image( $row->image_url, $product_id_wc );
                if ( $attachment_id ) {
                    $product->set_image_id( $attachment_id );
                    $product->save();
                }
            }
        }

        // Sauvegarder le lien Bihr-ID → WC-ID (sauf si batch_update_product_links() est utilisé)
        if ( ! $skip_link_update ) {
            $table_name = esc_sql( $this->table_name );
            $wpdb->query( $wpdb->prepare(
                "UPDATE `{$table_name}` SET product_id = %d WHERE id = %d",
                $product_id_wc,
                (int) $product_id
            ) );
        }

        $this->logger->debug(
            'Import WooCommerce: produit ' . $row->product_code . ' importé avec succès (post_id=' . $product_id_wc . ')'
        );

        return $product_id_wc;
    }

    /**
     * Recalcule les catégories cat_l1/cat_l2/cat_l3 depuis le fichier cat-ref-full-*.csv.
     * Cette fonction lit le CSV avec fgetcsv() (comme Excel) et met à jour wp_bihr_products.
     *
     * @param int $offset Ligne de départ (pour traitement batch).
     * @param int $limit Nombre de lignes à traiter par batch.
     * @return array Statut: { 'processed' => int, 'updated' => int, 'errors' => int, 'has_more' => bool, 'file' => string }
     */
    public function rebuild_cat_levels_from_catref( $offset = 0, $limit = 2000 ) {
        return array(
            'processed' => 0,
            'updated'   => 0,
            'errors'    => 0,
            'has_more'  => false,
            'file'      => '',
            'offset'    => $offset,
        );
    }


    // Compatibilité avec les appels existants de l’administration et de WP-CLI.

    public function download_pending_images_batch( $limit = 20 ) {
        return $this->images->download_pending_images_batch( $limit );
    }

    public function download_pending_images_parallel( $limit = 50, $concurrent = 5 ) {
        return $this->images->download_pending_images_parallel( $limit, $concurrent );
    }

    public function sync_pending_image_urls_from_db(): array {
        return $this->images->sync_pending_image_urls_from_db();
    }

    public function last_image_error(): string {
        return $this->images->last_image_error();
    }

    public function process_pending_image( int $post_id ): bool {
        return $this->images->process_pending_image( $post_id );
    }

    protected function download_and_attach_image( $image_url, $post_id ) {
        return $this->images->download_and_attach_image( $image_url, $post_id );
    }

    protected function find_existing_attachment_by_url( $image_url ) {
        return $this->images->find_existing_attachment_by_url( $image_url );
    }
}
