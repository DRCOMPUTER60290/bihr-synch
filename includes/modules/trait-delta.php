<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Delta {
    public function open_archive( $zip, $dir, &$job ) {
        if ( ! $zip || ! $this->extract_zip_to_import_dir( $zip, $dir ) ) {
            throw new RuntimeException( 'Archive BIHR indisponible ou illisible.' );
        }
        $job['files'] = $this->find_files_in_dir_and_subdirs( $dir, 'cat-extended-full-*.csv' );
        $job['size'] = array_sum( array_map( 'filesize', $job['files'] ) );
        if ( ! $job['size'] ) {
            throw new RuntimeException( 'Catalogue Extended absent ou vide.' );
        }
    }

    public function delta_batch( &$job ) {
        global $wpdb;
        $start = microtime( true );
        if ( empty( $job['pending'] ) ) {
            $before = $job['bytes'];
            $data = $this->build_products_from_extended_full( '', null, $job );
            if ( $before === $job['bytes'] && $job['files'] ) {
                throw new RuntimeException( 'Fichier Extended invalide ou inaccessible.' );
            }
            $job['read'] += count( $data );
            $allowed = array_filter( array_map( 'trim', (array) get_option( 'bihrwi_cat_l1_whitelist', array() ) ) );
            if ( $allowed ) {
                $data = array_filter( $data, static function( $row ) use ( $allowed ) {
                    return in_array( $row['cat_l1'], $allowed, true );
                } );
            }
            if ( ! $data ) {
                return;
            }
            $this->save_merged_products( $data );
            $job['pending'] = array_keys( $data );
        }
        $marks = implode( ',', array_fill( 0, count( $job['pending'] ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE product_code IN ($marks)", $job['pending']
        ) );
        if ( count( $rows ) !== count( $job['pending'] ) || $wpdb->last_error ) {
            throw new RuntimeException( 'Lecture incomplète du lot de produits.' );
        }
        $ids = array_filter( wp_list_pluck( $rows, 'product_id' ) );
        if ( $ids ) {
            update_meta_cache( 'post', $ids );
        }
        if ( $job['create'] && count( $ids ) < count( $rows ) ) {
            $this->preload_product_lookup( wp_list_pluck( $rows, 'id' ) );
            // Éviter une recherche non indexée par nouveau produit, y compris si le SKU a changé.
            $links = $wpdb->get_results( $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key='_bihr_product_code' AND meta_value IN ($marks)", $job['pending']
            ) );
            if ( $wpdb->last_error ) {
                throw new RuntimeException( 'Vérification des références impossible.' );
            }
            foreach ( $links as $link ) {
                $this->product_lookup_cache[ $link->meta_value ] = (int) $link->post_id;
            }
            $this->product_lookup_cache += array_fill_keys( $job['pending'], 0 );
        }
        $job['pending'] = array();
        $processed = 0;
        $previous = wp_defer_term_counting();
        wp_defer_term_counting( true );
        try {
            foreach ( $rows as $index => $row ) {
                if ( $index && microtime( true ) - $start >= 5 ) {
                    $job['pending'] = wp_list_pluck( array_slice( $rows, $index ), 'product_code' );
                    break;
                }
                ++$processed;
                try {
                    $this->apply_delta( $row, $job );
                } catch ( Throwable $e ) {
                    ++$job['errors'];
                    $job['error'] = 'Produit ' . $row->product_code . ' — ' . $e->getMessage();
                    $this->logger->error( $job['error'] );
                }
            }
        } finally {
            wp_defer_term_counting( $previous );
        }
        $elapsed = max( 0.1, microtime( true ) - $start );
        $job['limit'] = max( 1, min( 400, 2 * $job['limit'], (int) ( 4 * $processed / $elapsed ) ) );
    }

    private function apply_delta( $row, &$job ) {
        $id = (int) $row->product_id;
        $code = $row->product_code;
        if ( ! $id ) {
            if ( ! $job['create'] ) {
                return;
            }
            if ( ! $row->name || $row->dealer_price_ht <= 0 || null === $row->stock_level ) {
                ++$job['skipped'];
                return;
            }
            if ( $this->find_existing_product( $row->new_part_number, $code ) ) {
                throw new RuntimeException( 'Référence déjà utilisée, vérifier la liaison.' );
            }
            $this->product_rows_cache[ $row->id ] = $row;
            $id = $this->import_to_woocommerce( $row->id, true, false, true );
            $this->product_lookup_cache[ $code ] = $id;
            ++$job['created'];
            if ( $job['ai'] ) {
                update_post_meta( $id, '_bihr_ai_run', $job['id'] );
                ++$job['queued'];
            }
            return;
        }

        if ( get_post_meta( $id, '_bihr_product_code', true ) !== $code ) {
            throw new RuntimeException( 'Liaison WooCommerce à vérifier.' );
        }
        $price = $row->dealer_price_ht > 0
            ? wc_format_decimal( $this->calculate_price_with_margin( $row->dealer_price_ht, $row->category ), wc_get_price_decimals() )
            : null;
        $qty = $row->stock_level;
        if ( null === $qty || null === $price ) {
            ++$job['incomplete'];
        }
        $change_price = null !== $price && (
            wc_format_decimal( get_post_meta( $id, '_regular_price', true ), wc_get_price_decimals() ) !== $price ||
            (float) get_post_meta( $id, '_bihr_supplier_price', true ) !== (float) $row->dealer_price_ht
        );
        $change_stock = null !== $qty && (
            (string) $qty !== get_post_meta( $id, '_stock', true ) ||
            'yes' !== get_post_meta( $id, '_manage_stock', true ) ||
            ( $qty > 0 ? 'instock' : 'outofstock' ) !== get_post_meta( $id, '_stock_status', true )
        );
        if ( $change_price || $change_stock ) {
            $product = wc_get_product( $id );
            if ( ! $product || ! $product->is_type( 'simple' ) || 'trash' === $product->get_status() ) {
                throw new RuntimeException( 'Produit simple indisponible.' );
            }
            if ( $change_price ) {
                $product->set_regular_price( $price );
                $product->update_meta_data( '_bihr_supplier_price', $row->dealer_price_ht );
            }
            if ( $change_stock ) {
                $product->set_manage_stock( true );
                $product->set_stock_quantity( (int) $qty );
                $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
            }
            $product->save();
            ++$job['updated'];
        } else {
            ++$job['unchanged'];
        }
        if ( $row->image_url && ! get_post_meta( $id, '_thumbnail_id', true ) ) {
            update_post_meta( $id, '_bihr_pending_image_url', $row->image_url );
        }
    }
}
