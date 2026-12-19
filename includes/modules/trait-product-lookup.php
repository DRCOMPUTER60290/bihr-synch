<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Product_Lookup {
    /**
     * Précharge un cache de lookup WooCommerce pour un lot d'IDs BIHR.
     * Élimine le problème N+1 (jusqu'à 20 000 requêtes pour 10 000 produits).
     *
     * @param int[] $bihr_product_ids IDs dans wp_bihr_products.
     */
    /**
     * Précharge les lignes wp_bihr_products pour un chunk entier en 1 seule requête.
     * Élimine le SELECT individuel dans import_to_woocommerce() (N → 1 requête/chunk).
     *
     * @param int[] $bihr_product_ids IDs dans wp_bihr_products.
     */
    public function preload_product_rows( array $bihr_product_ids ): void {
        global $wpdb;

        if ( empty( $bihr_product_ids ) ) {
            return;
        }

        $ids          = array_map( 'intval', $bihr_product_ids );
        $table_name   = esc_sql( $this->table_name );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM `{$table_name}` WHERE id IN ({$placeholders})",
                ...$ids
            )
        );

        foreach ( $rows as $row ) {
            $this->product_rows_cache[ (int) $row->id ] = $row;
        }
    }

    /**
     * Met à jour en batch le champ product_id dans wp_bihr_products pour un chunk entier.
     * Remplace les N UPDATE individuels dans import_to_woocommerce() par 1 seule requête.
     *
     * @param array<int,int> $pairs Tableau [ bihr_id => wc_product_id ].
     */
    public function batch_update_product_links( array $pairs ): void {
        global $wpdb;

        if ( empty( $pairs ) ) {
            return;
        }

        $table_name   = esc_sql( $this->table_name );
        $placeholders = array();
        $values       = array();

        foreach ( $pairs as $bihr_id => $wc_id ) {
            $placeholders[] = '(%d, %d)';
            $values[]       = (int) $bihr_id;
            $values[]       = (int) $wc_id;
        }

        $values_sql = implode( ',', $placeholders );

        // INSERT ON DUPLICATE KEY UPDATE : utilise la PK (id) pour faire un UPDATE en masse.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO `{$table_name}` (id, product_id) VALUES {$values_sql}
                 ON DUPLICATE KEY UPDATE product_id = VALUES(product_id)",
                ...$values
            )
        );
    }

    public function preload_product_lookup( array $bihr_product_ids ): void {
        global $wpdb;

        if ( empty( $bihr_product_ids ) ) {
            return;
        }

        $bihr_product_ids = array_map( 'intval', $bihr_product_ids );
        $table_name       = esc_sql( $this->table_name );
        $placeholders     = implode( ',', array_fill( 0, count( $bihr_product_ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT product_code, new_part_number FROM `{$table_name}` WHERE id IN ({$placeholders})",
                ...$bihr_product_ids
            ),
            ARRAY_A
        );

        if ( empty( $rows ) ) {
            return;
        }

        $all_identifiers = array();
        foreach ( $rows as $row ) {
            $sku = ! empty( $row['new_part_number'] ) ? trim( $row['new_part_number'] ) : trim( $row['product_code'] );
            if ( $sku ) {
                $all_identifiers[] = $sku;
            }
            if ( ! empty( $row['product_code'] ) ) {
                $all_identifiers[] = trim( $row['product_code'] );
            }
        }
        $all_identifiers = array_unique( array_filter( $all_identifiers ) );

        if ( empty( $all_identifiers ) ) {
            return;
        }

        $ph = implode( ',', array_fill( 0, count( $all_identifiers ), '%s' ) );

        // Utilise wp_wc_product_meta_lookup (indexé sur sku) au lieu de wp_postmeta
        // (non indexé sur meta_value) — évite un full-scan sur 400 000+ lignes.
        $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';
        $sku_results  = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $wpdb->prepare(
                "SELECT product_id AS post_id, sku AS meta_value FROM `{$lookup_table}` WHERE sku IN ({$ph}) AND sku != ''",
                ...$all_identifiers
            ),
            ARRAY_A
        );
        foreach ( $sku_results as $row ) {
            $this->product_lookup_cache[ $row['meta_value'] ] = (int) $row['post_id'];
        }

        // La requête _bihr_product_code sur wp_postmeta a été supprimée : sans index sur
        // meta_value, elle scanne toutes les lignes existantes (O(n produits importés)).
        // Le preload SKU via wc_product_meta_lookup (indexé) couvre tous les cas normaux.

        $this->logger->log( '[Preload] Cache lookup préchargé: ' . count( $this->product_lookup_cache ) . ' produit(s).' );
    }

    /**
     * Filtre les IDs BIHR sans produit WooCommerce existant.
     * Une ancienne liaison vers un produit supprimé est considérée comme non importée.
     *
     * @param int[] $ids IDs dans wp_bihr_products.
     * @return int[] IDs non encore importés.
     */
    public function filter_unimported_products( array $ids ): array {
        global $wpdb;

        if ( empty( $ids ) ) {
            return array();
        }

        $ids         = array_map( 'intval', $ids );
        $table_name  = esc_sql( $this->table_name );
        $ph          = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $imported    = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT bihr.id
                 FROM `{$table_name}` AS bihr
                 INNER JOIN `{$wpdb->posts}` AS product ON product.ID = bihr.product_id
                 WHERE bihr.id IN ({$ph})",
                ...$ids
            )
        );

        if ( empty( $imported ) ) {
            return $ids;
        }

        $imported_set = array_flip( array_map( 'intval', $imported ) );
        $unimported   = array();
        foreach ( $ids as $id ) {
            if ( ! isset( $imported_set[ $id ] ) ) {
                $unimported[] = $id;
            }
        }

        return $unimported;
    }

    /**
     * Retrouve un produit WooCommerce existant via le SKU ou le code BIHR (meta).
     * Consulte le cache préchargé par preload_product_lookup() avant toute requête DB.
     */
    protected function find_existing_product( $sku, $product_code ) {
        // Consultation du cache préchargé
        if ( ! empty( $sku ) && isset( $this->product_lookup_cache[ trim( $sku ) ] ) ) {
            return $this->product_lookup_cache[ trim( $sku ) ];
        }
        if ( ! empty( $product_code ) && isset( $this->product_lookup_cache[ trim( $product_code ) ] ) ) {
            return $this->product_lookup_cache[ trim( $product_code ) ];
        }

        // 1) Recherche par SKU (rapide)
        if ( ! empty( $sku ) ) {
            $product_id = wc_get_product_id_by_sku( $sku );
            if ( $product_id ) {
                $this->product_lookup_cache[ trim( $sku ) ] = (int) $product_id;
                return (int) $product_id;
            }
        }

        // 2) Recherche par meta _bihr_product_code
        if ( ! empty( $product_code ) ) {
            $query = new WP_Query( array(
                'post_type'      => 'product',
                'post_status'    => 'any',
                'posts_per_page' => 1,
                'fields'         => 'ids',
                'meta_query'     => array(
                    array(
                        'key'   => '_bihr_product_code',
                        'value' => $product_code,
                    ),
                ),
            ) );

            if ( ! empty( $query->posts ) ) {
                $this->product_lookup_cache[ trim( $product_code ) ] = (int) $query->posts[0];
                return (int) $query->posts[0];
            }
        }

        return 0;
    }
}
