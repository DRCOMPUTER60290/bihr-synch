<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Catalog_Storage {
    /**
     * Enregistre la fusion finale dans la table wp_bihr_products.
     * Utilise INSERT ON DUPLICATE KEY UPDATE pour des performances optimales.
     */
    protected function save_merged_products( $merged, $callback = null ) {
        global $wpdb;

        // Filtre whitelist cat_l1 : si l'option est renseignée, on n'importe que les catégories autorisées.
        $whitelist = get_option( 'bihrwi_cat_l1_whitelist', array() );
        if ( ! is_array( $whitelist ) ) {
            $whitelist = array();
        }
        $whitelist = array_filter( array_map( 'trim', $whitelist ) );

        if ( ! empty( $whitelist ) ) {
            $filtered = array();
            foreach ( $merged as $code => $data ) {
                $cat_l1 = isset( $data['cat_l1'] ) ? trim( (string) $data['cat_l1'] ) : '';
                if ( in_array( $cat_l1, $whitelist, true ) ) {
                    $filtered[ $code ] = $data;
                }
            }
            $this->logger->log( 'Filtre catégories actif: ' . count( $filtered ) . '/' . count( $merged ) . ' produits retenus (cat_l1: ' . implode( ', ', $whitelist ) . ')' );
            $merged = $filtered;
        }

        $total      = count( $merged );
        $count      = 0;
        $chunk_size = 200;
        $chunk      = array();

        foreach ( $merged as $code => $data ) {
            if ( empty( $code ) ) {
                continue;
            }

            $description = '';
            if ( isset( $data['description'] ) && $data['description'] !== null ) {
                $description = (string) $data['description'];
            }
            if ( isset( $data['attributes_text'] ) && $data['attributes_text'] !== null ) {
                $description .= "\n\n" . $data['attributes_text'];
            }

            $chunk[] = array(
                'product_code'      => $code,
                'new_part_number'   => isset( $data['new_part_number'] ) ? $data['new_part_number'] : null,
                'name'              => isset( $data['name'] ) ? $data['name'] : null,
                'description'       => $description !== '' ? $description : null,
                'image_url'         => isset( $data['image_url'] ) ? $data['image_url'] : null,
                'dealer_price_ht'   => isset( $data['dealer_price_ht'] ) ? $data['dealer_price_ht'] : null,
                'stock_level'       => isset( $data['stock_level'] ) ? $data['stock_level'] : null,
                'stock_description' => isset( $data['stock_description'] ) ? $data['stock_description'] : null,
                'category'          => isset( $data['category'] ) ? $data['category'] : null,
                'cat_l1'            => isset( $data['cat_l1'] ) ? $data['cat_l1'] : null,
                'cat_l2'            => isset( $data['cat_l2'] ) ? $data['cat_l2'] : null,
                'cat_l3'            => isset( $data['cat_l3'] ) ? $data['cat_l3'] : null,
            );
            $count++;

            if ( count( $chunk ) >= $chunk_size ) {
                $this->insert_products_chunk( $chunk );
                $chunk = array();

                if ( $callback ) {
                    call_user_func( $callback, 'progress', "Sauvegarde en base: {$count}/{$total} produits...", $count, $total );
                }
            }
        }

        if ( ! empty( $chunk ) ) {
            $this->insert_products_chunk( $chunk );
            if ( $callback ) {
                call_user_func( $callback, 'progress', "Sauvegarde en base: {$count}/{$total} produits...", $count, $total );
            }
        }

        delete_transient( 'bihrwi_cat_l1_list' );

        return $count;
    }

    /**
     * Insère un tableau de produits en une seule requête SQL (batch INSERT).
     */
    private function insert_products_chunk( $rows ) {
        global $wpdb;

        if ( empty( $rows ) ) {
            return;
        }

        $columns = array(
            'product_code', 'new_part_number', 'name', 'description', 'image_url',
            'dealer_price_ht', 'stock_level', 'stock_description', 'category',
            'cat_l1', 'cat_l2', 'cat_l3',
        );

        // Colonnes catégorie : toujours pré-trimées avant INSERT pour que les index idx_cat_*
        // fonctionnent sans TRIM() dans les WHERE (évite les full-scans sur 126 000 lignes).
        $trim_cols = array( 'cat_l1', 'cat_l2', 'cat_l3', 'category' );

        $value_strings = array();

        foreach ( $rows as $row ) {
            $row_parts = array();
            foreach ( $columns as $col ) {
                $val = isset( $row[ $col ] ) ? $row[ $col ] : null;
                if ( $val === null ) {
                    $row_parts[] = 'NULL';
                } elseif ( $col === 'stock_level' ) {
                    $row_parts[] = intval( $val );
                } elseif ( $col === 'dealer_price_ht' ) {
                    $row_parts[] = floatval( $val );
                } else {
                    $str = (string) $val;
                    if ( in_array( $col, $trim_cols, true ) ) {
                        $str = trim( $str );
                    }
                    $row_parts[] = "'" . esc_sql( $str ) . "'";
                }
            }
            $value_strings[] = '(' . implode( ', ', $row_parts ) . ')';
        }

        $col_list = '`' . implode( '`, `', $columns ) . '`';
        // ON DUPLICATE KEY UPDATE : met à jour les champs catalogue (prix, stock, images…)
        // sans toucher product_id ni image_processed — les liens WooCommerce sont préservés.
        $update_parts = array_map(
            function( $col ) { return "`{$col}` = VALUES(`{$col}`)"; },
            array_diff( $columns, array( 'product_code' ) )
        );
        $sql = "INSERT INTO `{$this->table_name}` ({$col_list}) VALUES " . implode( ', ', $value_strings )
             . ' ON DUPLICATE KEY UPDATE ' . implode( ', ', $update_parts );
        if ( false === $wpdb->query( $sql ) ) {
            throw new RuntimeException( 'Échec de l’écriture du catalogue BIHR.' );
        } // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared — esc_sql/intval/floatval utilisés ligne par ligne, table_name = $wpdb->prefix + constante
    }

    /**
     * Applique les catégories hiérarchiques depuis cat-extended-full
     * sur le tableau fusionné $merged. cat-extended-full est désormais la
     * source unique pour cat_l1/cat_l2/cat_l3 (on ne s'appuie plus sur CategoryPath).
     *
     * @param array $merged              Référence vers le tableau [product_code => data[]].
     * @param array $extended_categories Tableau [PartNumber => ['cat_l1','cat_l2','cat_l3']].
     */
    protected function apply_extended_categories_fallback( array &$merged, array $extended_categories ) {
        if ( empty( $merged ) || empty( $extended_categories ) ) {
            return;
        }

        $updated = 0;
        $total   = 0;

        foreach ( $merged as $code => &$data ) {
            $total++;

            // Clé de lookup : prioriser NewPartNumber si disponible, sinon ProductCode.
            $lookup_key = '';
            if ( ! empty( $data['new_part_number'] ) ) {
                $lookup_key = (string) $data['new_part_number'];
            } else {
                $lookup_key = (string) $code;
            }

            if ( $lookup_key === '' ) {
                continue;
            }

            if ( ! isset( $extended_categories[ $lookup_key ] ) ) {
                continue;
            }

            $cats = $extended_categories[ $lookup_key ];

            // On écrase systématiquement cat_l1/2/3 avec la hiérarchie Extended,
            // sans jamais toucher à la macro-catégorie "category".
            $data['cat_l1'] = ( isset( $cats['cat_l1'] ) && $cats['cat_l1'] !== null && $cats['cat_l1'] !== '' )
                ? $cats['cat_l1']
                : null;
            $data['cat_l2'] = ( isset( $cats['cat_l2'] ) && $cats['cat_l2'] !== null && $cats['cat_l2'] !== '' )
                ? $cats['cat_l2']
                : null;
            $data['cat_l3'] = ( isset( $cats['cat_l3'] ) && $cats['cat_l3'] !== null && $cats['cat_l3'] !== '' )
                ? $cats['cat_l3']
                : null;

            // Si au moins un niveau a été renseigné, compter comme "updated".
            if (
                ( ! empty( $data['cat_l1'] ) ) ||
                ( ! empty( $data['cat_l2'] ) ) ||
                ( ! empty( $data['cat_l3'] ) )
            ) {
                $updated++;
            }
        }

        $this->logger->log(
            sprintf(
                'ExtendedFull: fallback catégories appliqué à %d produits (sur %d produits fusionnés).',
                $updated,
                $total
            )
        );
    }
}
