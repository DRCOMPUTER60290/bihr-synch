<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Product_Filters {
    /**
     * Construit la clause WHERE et les arguments préparés communs aux méthodes de filtrage.
     *
     * @return array{ where: string, args: array }
     */
    private function build_product_filter_clause(
        string $search,
        string $stock_filter,
        string $price_min,
        string $price_max,
        string $category_filter,
        string $cat_l1_filter,
        string $cat_l2_filter,
        string $cat_l3_filter,
        string $cat_l2_not
    ): array {
        global $wpdb;

        $args      = array();
        $where_sql = '1=1';

        if ( '' !== $search ) {
            $search_like = '%' . $wpdb->esc_like( $search ) . '%';
            $where_sql  .= ' AND (product_code LIKE %s OR new_part_number LIKE %s OR name LIKE %s OR description LIKE %s)';
            $args[]      = $search_like;
            $args[]      = $search_like;
            $args[]      = $search_like;
            $args[]      = $search_like;
        }

        if ( 'in_stock' === $stock_filter ) {
            $where_sql .= ' AND stock_level > 0';
        } elseif ( 'out_of_stock' === $stock_filter ) {
            $where_sql .= ' AND (stock_level = 0 OR stock_level IS NULL)';
        }

        if ( '' !== $price_min && is_numeric( $price_min ) ) {
            $where_sql .= ' AND dealer_price_ht >= %f';
            $args[]     = (float) $price_min;
        }

        if ( '' !== $price_max && is_numeric( $price_max ) ) {
            $where_sql .= ' AND dealer_price_ht <= %f';
            $args[]     = (float) $price_max;
        }

        if ( '' !== $category_filter ) {
            $normalized_category = str_replace( "\xc2\xa0", ' ', $category_filter );
            $normalized_category = preg_replace( '/\s+/u', ' ', trim( $normalized_category ) );
            $category_column     = esc_sql( 'category' );
            $where_sql          .= " AND REPLACE(TRIM(`{$category_column}`), CHAR(160), ' ') = %s";
            $args[]              = $normalized_category;
        }

        foreach ( array( 'cat_l1' => $cat_l1_filter, 'cat_l2' => $cat_l2_filter, 'cat_l3' => $cat_l3_filter ) as $col => $val ) {
            if ( '' === $val ) {
                continue;
            }
            $values = array_filter( array_map( 'trim', explode( '||', $val ) ) );
            // Pas de TRIM() dans la WHERE : les valeurs sont pré-trimées à l'insertion
            // (migrate_230 + insert_products_chunk), donc les index idx_cat_* sont utilisables.
            if ( count( $values ) > 1 ) {
                $placeholders = implode( ',', array_fill( 0, count( $values ), '%s' ) );
                $where_sql   .= " AND `{$col}` IN ({$placeholders})";
                $args         = array_merge( $args, $values );
            } else {
                $where_sql .= " AND `{$col}` = %s";
                $args[]     = reset( $values );
            }
        }

        if ( '' !== $cat_l2_not ) {
            $values_not = array_filter( array_map( 'trim', explode( '||', $cat_l2_not ) ) );
            if ( ! empty( $values_not ) ) {
                $placeholders = implode( ',', array_fill( 0, count( $values_not ), '%s' ) );
                $where_sql   .= " AND cat_l2 NOT IN ({$placeholders})";
                $args         = array_merge( $args, $values_not );
            }
        }

        return array( 'where' => $where_sql, 'args' => $args );
    }

    /* =========================================================
     *   LECTURE / LISTE DES PRODUITS (pour la page d'admin)
     * ======================================================= */


    /**
     * Récupère la liste des catégories Bihr distinctes dans la base.
     * (Champ `category` historique, utilisé pour les marges.)
     */
    public function get_distinct_categories() {
        global $wpdb;

        // Normaliser les catégories (trim + remplacement des espaces insécables) pour éviter
        // les valeurs qui semblent identiques visuellement mais ne matchent pas en filtre.
        // Échapper le nom de table pour la sécurité (les noms de table ne peuvent pas utiliser de placeholders)
        $table_name = esc_sql( $this->table_name );
        $sql = "SELECT DISTINCT REPLACE(TRIM(category), CHAR(160), ' ') AS category
            FROM `{$table_name}`
            WHERE category IS NOT NULL AND TRIM(REPLACE(category, CHAR(160), ' ')) != ''
            ORDER BY category ASC";

        // Utiliser $wpdb->prepare() même pour les requêtes sans placeholders (exigence Plugin Check)
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name is escaped with esc_sql(), query has no user input
        $prepared = $wpdb->prepare( $sql );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        return $wpdb->get_col( $prepared );
    }

    /**
     * Récupère la liste des niveaux 1 distincts (cat_l1) depuis wp_bihr_products.
     */
    public function get_distinct_cat_level1() {
        $cached = get_transient( 'bihrwi_cat_l1_list' );
        if ( false !== $cached ) {
            return $cached;
        }

        global $wpdb;

        $table_name = esc_sql( $this->table_name );

        // Ne retourner que les cat_l1 qui ont au moins un cat_l2 non vide,
        // afin d'éviter les catégories de niveau 1 "orphelines" dans le filtre.
        $sql = "
            SELECT DISTINCT TRIM(t1.cat_l1) AS cat_l1
            FROM `{$table_name}` AS t1
            WHERE
                t1.cat_l1 IS NOT NULL
                AND TRIM(t1.cat_l1) <> ''
                AND EXISTS (
                    SELECT 1
                    FROM `{$table_name}` AS t2
                    WHERE
                        t2.cat_l1 = t1.cat_l1
                        AND t2.cat_l2 IS NOT NULL
                        AND TRIM(t2.cat_l2) <> ''
                )
            ORDER BY cat_l1 ASC
        ";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- pas de paramètres utilisateur, noms de table échappés
        $categories = $wpdb->get_col( $sql );

        if ( is_array( $categories ) ) {
            $this->logger->log( '[Categories] Niveaux 1 exploitables (avec au moins un Niveau 2) : ' . count( $categories ) );
            set_transient( 'bihrwi_cat_l1_list', $categories, HOUR_IN_SECONDS );
        }

        return $categories;
    }

    /**
     * Récupère la liste des niveaux 2 distincts (cat_l2) pour un niveau 1 donné.
     *
     * @param string $cat_l1 Niveau 1 sélectionné.
     * @return array
     */
    public function get_distinct_cat_level2( $cat_l1 ) {
        global $wpdb;

        $cat_l1     = sanitize_text_field( (string) $cat_l1 );
        if ( '' === $cat_l1 ) {
            return array();
        }

        $table_name = esc_sql( $this->table_name );

        // Support multi-sélection : cat_l1 peut contenir "val1||val2||val3"
        $values_l1 = array_filter( array_map( 'trim', explode( '||', $cat_l1 ) ) );
        if ( empty( $values_l1 ) ) {
            return array();
        }

        if ( count( $values_l1 ) > 1 ) {
            $placeholders = implode( ',', array_fill( 0, count( $values_l1 ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL préparée juste après
            $sql = "SELECT DISTINCT TRIM(cat_l2) AS cat_l2
                    FROM `{$table_name}`
                    WHERE TRIM(cat_l1) IN ({$placeholders})
                      AND cat_l2 IS NOT NULL
                      AND TRIM(cat_l2) <> ''
                    ORDER BY cat_l2 ASC";

            $prepared = $wpdb->prepare( $sql, $values_l1 );
        } else {
            // Cas simple: un seul Niveau 1 sélectionné
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL préparée juste après
            $sql      = "SELECT DISTINCT TRIM(cat_l2) AS cat_l2
                         FROM `{$table_name}`
                         WHERE TRIM(cat_l1) = %s
                           AND cat_l2 IS NOT NULL
                           AND TRIM(cat_l2) <> ''
                         ORDER BY cat_l2 ASC";
            $prepared = $wpdb->prepare( $sql, reset( $values_l1 ) );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_col( $prepared );
    }

    /**
     * Récupère la liste des niveaux 3 distincts (cat_l3) pour un couple (l1, l2).
     *
     * @param string $cat_l1
     * @param string $cat_l2
     * @return array
     */
    public function get_distinct_cat_level3( $cat_l1, $cat_l2 ) {
        global $wpdb;

        $cat_l1 = sanitize_text_field( (string) $cat_l1 );
        $cat_l2 = sanitize_text_field( (string) $cat_l2 );

        if ( '' === $cat_l1 || '' === $cat_l2 ) {
            return array();
        }

        $table_name = esc_sql( $this->table_name );

        // Multi-sélection possible sur cat_l1 et cat_l2 : "val1||val2"
        $values_l1 = array_filter( array_map( 'trim', explode( '||', $cat_l1 ) ) );
        $values_l2 = array_filter( array_map( 'trim', explode( '||', $cat_l2 ) ) );

        if ( empty( $values_l1 ) || empty( $values_l2 ) ) {
            return array();
        }

        $placeholders_l1 = implode( ',', array_fill( 0, count( $values_l1 ), '%s' ) );
        $placeholders_l2 = implode( ',', array_fill( 0, count( $values_l2 ), '%s' ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL préparée juste après
        $sql = "SELECT DISTINCT TRIM(cat_l3) AS cat_l3
                FROM `{$table_name}`
                WHERE TRIM(cat_l1) IN ({$placeholders_l1})
                  AND TRIM(cat_l2) IN ({$placeholders_l2})
                  AND cat_l3 IS NOT NULL
                  AND TRIM(cat_l3) <> ''
                ORDER BY cat_l3 ASC";

        $prepared = $wpdb->prepare( $sql, array_merge( $values_l1, $values_l2 ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        return $wpdb->get_col( $prepared );
    }
    /**
     * Retourne une page de produits depuis wp_bihr_products avec filtres.
     *
     * @param int    $page                      Page courante.
     * @param int    $per_page                  Nombre d'éléments par page.
     * @param string $search                    Mot-clé de recherche.
     * @param string $stock_filter              Filtre de stock.
     * @param string $price_min                 Prix minimum.
     * @param string $price_max                 Prix maximum.
     * @param string $category_filter           Filtre de catégorie interne Bihr.
     * @param string $sort_by                   Clé de tri.
     * @param string $cat_l1_filter             Filtre niveau 1 (CategoryPath).
     * @param string $cat_l2_filter             Filtre niveau 2 (CategoryPath).
     * @param string $cat_l3_filter             Filtre niveau 3 (CategoryPath).
     */
    public function get_products( $page = 1, $per_page = 20, $search = '', $stock_filter = '', $price_min = '', $price_max = '', $category_filter = '', $sort_by = '', $cat_l1_filter = '', $cat_l2_filter = '', $cat_l3_filter = '', $cat_l2_not = '' ) {
        global $wpdb;

        $page     = max( 1, (int) $page );
        $per_page = max( 1, (int) $per_page );
        $offset   = ( $page - 1 ) * $per_page;

        $args = array();

        $search          = sanitize_text_field( (string) $search );
        $stock_filter    = sanitize_text_field( (string) $stock_filter );
        $category_filter = sanitize_text_field( (string) $category_filter );
        $sort_by         = sanitize_key( (string) $sort_by );
        $cat_l1_filter   = sanitize_text_field( (string) $cat_l1_filter );
        $cat_l2_filter   = sanitize_text_field( (string) $cat_l2_filter );
        $cat_l3_filter   = sanitize_text_field( (string) $cat_l3_filter );
        $cat_l2_not      = sanitize_text_field( (string) $cat_l2_not );

        $filter    = $this->build_product_filter_clause(
            $search, $stock_filter, $price_min, $price_max,
            $category_filter, $cat_l1_filter, $cat_l2_filter, $cat_l3_filter, $cat_l2_not
        );
        $where_sql = $filter['where'];
        $args      = $filter['args'];

        // Whitelist des colonnes autorisées pour ORDER BY
        $allowed_columns = array( 'id', 'product_code', 'new_part_number', 'name', 'dealer_price_ht', 'stock_level', 'category' );
        $allowed_sorts = array(
            'id_asc'     => array( 'id', 'ASC' ),
            'id_desc'    => array( 'id', 'DESC' ),
            'sku_asc'    => array( 'product_code', 'ASC' ),
            'sku_desc'   => array( 'product_code', 'DESC' ),
            'price_asc'  => array( 'dealer_price_ht', 'ASC' ),
            'price_desc' => array( 'dealer_price_ht', 'DESC' ),
            'name_asc'   => array( 'name', 'ASC' ),
            'name_desc'  => array( 'name', 'DESC' ),
            'stock_asc'  => array( 'stock_level', 'ASC' ),
            'stock_desc' => array( 'stock_level', 'DESC' ),
        );

        $order_tuple  = isset( $allowed_sorts[ $sort_by ] ) ? $allowed_sorts[ $sort_by ] : array( 'id', 'ASC' );
        $order_column = $order_tuple[0];
        $order_dir    = $order_tuple[1];

        // Valider la colonne ORDER BY via whitelist
        if ( ! in_array( $order_column, $allowed_columns, true ) ) {
            $order_column = 'id';
        }

        // Valider la direction ORDER BY (strictement ASC ou DESC)
        if ( 'DESC' !== $order_dir && 'ASC' !== $order_dir ) {
            $order_dir = 'ASC';
        }

        // Échapper le nom de table et la colonne ORDER BY (les noms de table/colonnes ne peuvent pas utiliser de placeholders)
        $table_name = esc_sql( $this->table_name );
        $order_column = esc_sql( $order_column );
        $order_dir = esc_sql( $order_dir );

        // Forcer per_page et offset en entiers
        $per_page = absint( $per_page );
        $offset   = absint( $offset );

        // Construire la requête SQL dédoublonnée : un seul produit par product_code (MAX id)
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql contains only placeholders and constant strings, all values are passed to prepare()
        $sql = "SELECT p.* FROM `{$table_name}` p
            INNER JOIN (
                SELECT MAX(id) AS best_id FROM `{$table_name}` WHERE {$where_sql} GROUP BY product_code
            ) dedup ON p.id = dedup.best_id
            ORDER BY p.`{$order_column}` {$order_dir}
            LIMIT %d OFFSET %d";

        // Préparer la requête avec tous les arguments (toujours utiliser prepare même si args est vide)
        $all_args = array_merge( $args, array( $per_page, $offset ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is prepared with all placeholders
        $prepared = $wpdb->prepare( $sql, $all_args );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is prepared above with all placeholders
        return $wpdb->get_results( $prepared, OBJECT );
    }

    /**
     * Nombre total de lignes dans wp_bihr_products avec filtres.
     *
     * @param string $search              Mot-clé de recherche.
     * @param string $stock_filter        Filtre de stock.
     * @param string $price_min           Prix minimum.
     * @param string $price_max           Prix maximum.
     * @param string $category_filter     Filtre de catégorie interne Bihr.
     * @param string $cat_l1_filter       Filtre niveau 1 (CategoryPath).
     * @param string $cat_l2_filter       Filtre niveau 2 (CategoryPath).
     * @param string $cat_l3_filter       Filtre niveau 3 (CategoryPath).
     */
    public function get_products_count( $search = '', $stock_filter = '', $price_min = '', $price_max = '', $category_filter = '', $cat_l1_filter = '', $cat_l2_filter = '', $cat_l3_filter = '', $cat_l2_not = '' ) {
        global $wpdb;

        $search          = sanitize_text_field( (string) $search );
        $stock_filter    = sanitize_text_field( (string) $stock_filter );
        $category_filter = sanitize_text_field( (string) $category_filter );
        $cat_l1_filter   = sanitize_text_field( (string) $cat_l1_filter );
        $cat_l2_filter   = sanitize_text_field( (string) $cat_l2_filter );
        $cat_l3_filter   = sanitize_text_field( (string) $cat_l3_filter );
        $cat_l2_not      = sanitize_text_field( (string) $cat_l2_not );

        $filter    = $this->build_product_filter_clause(
            $search, $stock_filter, $price_min, $price_max,
            $category_filter, $cat_l1_filter, $cat_l2_filter, $cat_l3_filter, $cat_l2_not
        );
        $where_sql = $filter['where'];
        $args      = $filter['args'];

        $table_name = esc_sql( $this->table_name );
        // Compte les SKU distincts (product_code) pour éviter les doublons dans le total affiché
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql contains only placeholders and constant strings, all values are passed to prepare()
        $sql        = "SELECT COUNT(DISTINCT product_code) FROM `{$table_name}` WHERE {$where_sql}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is prepared with all placeholders
        $prepared   = $wpdb->prepare( $sql, $args );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Query is prepared above with all placeholders
        return (int) $wpdb->get_var( $prepared );
    }

    /**
     * Récupère tous les IDs de produits correspondant aux filtres (sans pagination).
     * Utilisé pour importer tous les produits d'une catégorie/filtre.
     *
     * @param string $search
     * @param string $stock_filter
     * @param string $price_min
     * @param string $price_max
     * @param string $category_filter
     * @param string $cat_l1_filter
     * @param string $cat_l2_filter
     * @param string $cat_l3_filter
     * @return array Tableau d'IDs (int[])
     */
    /**
     * @param bool $only_unimported Si true, exclut les produits déjà liés à un produit WooCommerce existant.
     *                              Passer true depuis les actions d'import/file pour ne pas re-traiter
     *                              des produits déjà dans WooCommerce.
     *                              Laisser false (défaut) pour le frontend et les comptages.
     */
    public function get_all_filtered_product_ids( $search = '', $stock_filter = '', $price_min = '', $price_max = '', $category_filter = '', $cat_l1_filter = '', $cat_l2_filter = '', $cat_l3_filter = '', $cat_l2_not = '', $only_unimported = false ) {
        global $wpdb;

        $search          = sanitize_text_field( (string) $search );
        $stock_filter    = sanitize_text_field( (string) $stock_filter );
        $category_filter = sanitize_text_field( (string) $category_filter );
        $cat_l1_filter   = sanitize_text_field( (string) $cat_l1_filter );
        $cat_l2_filter   = sanitize_text_field( (string) $cat_l2_filter );
        $cat_l3_filter   = sanitize_text_field( (string) $cat_l3_filter );
        $cat_l2_not      = sanitize_text_field( (string) $cat_l2_not );

        $filter    = $this->build_product_filter_clause(
            $search, $stock_filter, $price_min, $price_max,
            $category_filter, $cat_l1_filter, $cat_l2_filter, $cat_l3_filter, $cat_l2_not
        );
        $where_sql = $filter['where'];
        $args      = $filter['args'];

        if ( $only_unimported ) {
            // Inclure les liens orphelins : le produit WooCommerce référencé a pu être supprimé.
            // La sous-requête garde les lignes déjà liées exclues sans pagination.
            $posts_table = esc_sql( $wpdb->posts );
            $where_sql  .= " AND (product_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM `{$posts_table}` AS bihr_wc_product WHERE bihr_wc_product.ID = product_id
            ))";
        }

        $table_name = esc_sql( $this->table_name );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql        = "SELECT id FROM `{$table_name}` WHERE {$where_sql} ORDER BY id ASC";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        $prepared   = empty( $args ) ? $sql : $wpdb->prepare( $sql, $args );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        $ids        = $wpdb->get_col( $prepared );

        return array_map( 'intval', $ids );
    }
}
