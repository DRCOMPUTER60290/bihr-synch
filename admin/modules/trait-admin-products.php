<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Products {
    public function handle_import_product() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_import_product_action', 'bihrwi_import_product_nonce' );

        $product_id = isset( $_POST['bihrwi_product_id'] ) ? intval( $_POST['bihrwi_product_id'] ) : 0;

        $redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

        if ( ! $product_id ) {
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_import_error' => 1,
                    'bihrwi_msg'          => urlencode( 'ID produit invalide.' ),
                ),
                $redirect_url
            );
            wp_safe_redirect( $redirect_url );
            exit;
        }

        try {
            $wc_id       = $this->product_sync->import_to_woocommerce( $product_id );
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_import_success' => 1,
                    'imported_id'           => $wc_id,
                ),
                $redirect_url
            );
        } catch ( Exception $e ) {
            $this->logger->log( 'Import product: erreur – ' . $e->getMessage() );
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_import_error' => 1,
                    'bihrwi_msg'          => urlencode( $e->getMessage() ),
                ),
                $redirect_url
            );
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }

	/**
	 * Handler AJAX pour l'import d'un seul produit
	 */
	public function ajax_import_single_product() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ) );
		}

		$product_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;

		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => 'ID de produit invalide.' ) );
		}

		try {
			$this->logger->log( "AJAX: Import du produit ID {$product_id}" );

			$wc_id = $this->product_sync->import_to_woocommerce( $product_id );

			if ( $wc_id ) {
				$this->logger->log( "AJAX: Produit {$product_id} importé avec succès (WC ID: {$wc_id})" );
				wp_send_json_success( array(
					'wc_id' => $wc_id,
					'message' => 'Produit importé avec succès.'
				) );
			} else {
				$this->logger->log( "AJAX: Échec de l'import du produit {$product_id}" );
				wp_send_json_error( array( 'message' => 'Échec de l\'import du produit.' ) );
			}

		} catch ( Exception $e ) {
			$this->logger->log( "AJAX: Erreur import produit {$product_id} - " . $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

    /**
     * Handler AJAX pour l'import d'un batch de produits (accélération massive de l'import)
     *
     * Réceptionne un tableau d'IDs `product_ids` et les importe dans WooCommerce
     * dans une seule requête, ce qui réduit drastiquement le nombre d'appels AJAX.
     */
    public function ajax_import_products_batch() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        // Éviter le timeout PHP sur les gros batches (max_input_time=360s, wait_timeout=260s)
        @set_time_limit( 360 );

        $product_ids = isset( $_POST['product_ids'] ) ? (array) $_POST['product_ids'] : array();
        $product_ids = array_map( 'intval', $product_ids );
        $product_ids = array_filter( $product_ids );

        if ( empty( $product_ids ) ) {
            wp_send_json_error( array( 'message' => 'Aucun ID de produit valide fourni.' ) );
        }

        if ( count( $product_ids ) > 500 ) {
            $product_ids = array_slice( $product_ids, 0, 500 );
        }

        $skip_images = ! empty( $_POST['skip_images'] ) && '1' === $_POST['skip_images'];
        $skip_ai     = ! empty( $_POST['skip_ai'] ) && '1' === $_POST['skip_ai'];

        // Bufferiser les logs en mémoire pour ce batch
        $this->logger->enable_buffer();

        // Recharger les marges (cache static vidé = nouvelle lecture option)
        $this->product_sync->reset_margin_cache();

        // Identifier les produits déjà importés pour les signaler dans les résultats (sans les re-importer).
        $original_ids = $product_ids;
        $product_ids  = $this->product_sync->filter_unimported_products( $product_ids );
        $skipped_ids  = array_diff( $original_ids, $product_ids );

        $results = array();
        foreach ( $skipped_ids as $sid ) {
            $results[] = array(
                'product_id' => $sid,
                'success'    => true,
                'skipped'    => true,
                'message'    => 'Déjà importé dans WooCommerce.',
            );
        }

        if ( empty( $product_ids ) ) {
            $this->logger->log( 'Batch AJAX: tous les produits sont déjà importés (' . count( $skipped_ids ) . ' ignorés).' );
            $this->logger->flush_buffer();
            $this->logger->disable_buffer();
            wp_send_json_success( array( 'results' => $results, 'skipped' => count( $skipped_ids ) ) );
        }

        // Désactiver les recomptages et notifications pendant le batch
        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( true );
        }
        if ( function_exists( 'wc_defer_transaction_requests' ) ) {
            wc_defer_transaction_requests( true );
        }
        wp_defer_term_counting( true );

        // Préchargement du cache WooCommerce pour éviter N+1 requêtes DB
        $this->product_sync->preload_product_lookup( $product_ids );

        // $results already contains skipped products (déjà importés) from the block above.
        $batch_start = microtime( true );
        $total_bihr = count( $product_ids );

        foreach ( $product_ids as $product_id ) {
            try {
                $wc_id = $this->product_sync->import_to_woocommerce( $product_id, $skip_images, false, $skip_ai );

                if ( $wc_id ) {
                    $results[] = array(
                        'product_id' => $product_id,
                        'wc_id'      => $wc_id,
                        'success'    => true,
                        'message'    => 'Produit importé avec succès.',
                    );
                } else {
                    $results[] = array(
                        'product_id' => $product_id,
                        'success'    => false,
                        'message'    => 'Échec de l\'import du produit.',
                    );
                }
            } catch ( Throwable $e ) {
                $results[] = array(
                    'product_id' => $product_id,
                    'success'    => false,
                    'message'    => $e->getMessage(),
                    'error_code' => method_exists( $e, 'getCode' ) ? $e->getCode() : 0,
                );
                $this->logger->log( sprintf(
                    '[AJAX] Erreur produit #%d : %s [code=%s]',
                    $product_id,
                    $e->getMessage(),
                    method_exists( $e, 'getCode' ) ? $e->getCode() : 0
                ) );
            }
        }

        if ( function_exists( 'wc_defer_transaction_requests' ) ) {
            wc_defer_transaction_requests( false );
        }
        $elapsed = microtime( true ) - $batch_start;

        // Réactiver les recomptages et déclencher les mises à jour finales
        if ( function_exists( 'wc_defer_product_counting' ) ) {
            wc_defer_product_counting( false );
        }
        wp_defer_term_counting( false );

        $this->logger->log( sprintf(
            'Batch AJAX : %d produits en %.1fs (%.2fs/produit)',
            $total_bihr,
            $elapsed,
            $elapsed / max( $total_bihr, 1 )
        ) );
        $this->logger->flush_buffer();
        $this->logger->disable_buffer();

        wp_send_json_success( array( 'results' => $results ) );
    }

	/**
	 * AJAX: Rafraîchir le stock en temps réel depuis l'API BIHR
	 */
	public function ajax_refresh_stock() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permissions insuffisantes.' ) );
		}

		$product_code = sanitize_text_field( $_POST['product_code'] ?? '' );
		$product_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;

		if ( empty( $product_code ) ) {
			wp_send_json_error( array( 'message' => 'Code produit manquant.' ) );
		}

		try {
			$api = new BihrWI_API_Client( $this->logger );
			$stock_data = $api->get_real_time_stock( $product_code );

			if ( $stock_data === false ) {
				wp_send_json_error( array(
					'message' => 'Impossible de récupérer le stock depuis l\'API BIHR.'
				) );
			}

			$stock_level = $stock_data['stock_level'];

			// Si un product_id WooCommerce est fourni, mettre à jour le stock
			if ( $product_id > 0 ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {
					$product->set_stock_quantity( $stock_level );

					// Mise à jour du statut de stock
					if ( $stock_level > 0 ) {
						$product->set_stock_status( 'instock' );
					} else {
						$product->set_stock_status( 'outofstock' );
					}

					$product->save();

                    $this->logger->log( sprintf(
                        /* translators: 1: code produit, 2: ID produit, 3: stock */
                        'Stock WooCommerce mis à jour pour %1$s (ID: %2$d): %3$d unités',
                        $product_code,
                        $product_id,
                        $stock_level
                    ) );
				}
			} else {
                $this->logger->log( sprintf(
                    /* translators: 1: code produit, 2: stock */
                    'Stock temps réel récupéré pour %1$s: %2$d unités (pas de mise à jour WooCommerce)',
                    $product_code,
                    $stock_level
                ) );
			}

			wp_send_json_success( array(
				'stock_level' => $stock_level,
				'product_code' => $product_code,
				'updated' => $product_id > 0
			) );

		} catch ( Exception $e ) {
			$this->logger->log( 'AJAX: Erreur refresh stock - ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

    /**
     * Toggle mode débutant/expert via AJAX
     */
    public function ajax_toggle_beginner_mode() {
        check_ajax_referer( 'bihr_toggle_mode', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        $user_id = get_current_user_id();
        $enabled = ! empty( $_POST['enabled'] );

        update_user_meta( $user_id, '_bihr_beginner_mode', $enabled );

        wp_send_json_success( array(
            'mode' => $enabled ? 'beginner' : 'expert'
        ) );
    }

    /**
     * Endpoint AJAX pour recalculer les catégories depuis cat-ref-full-*.csv (batch processing).
     */
    public function ajax_rebuild_cat_levels() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée.' ) );
        }

        $offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
        $limit  = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 2000;

        $result = $this->product_sync->rebuild_cat_levels_from_catref( $offset, $limit );

        if ( isset( $result['error'] ) ) {
            wp_send_json_error( array( 'message' => $result['error'] ) );
        }

        wp_send_json_success( $result );
    }

    /**
     * Endpoint AJAX pour récupérer les options de filtres dépendants (Niveau 2 ou 3).
     */
    public function ajax_get_cat_children() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée.' ) );
        }

        $level = isset( $_POST['level'] ) ? absint( $_POST['level'] ) : 0;
        $cat_l1 = isset( $_POST['cat_l1'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l1'] ) ) : '';
        $cat_l2 = isset( $_POST['cat_l2'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l2'] ) ) : '';

        if ( $level === 2 ) {
            if ( empty( $cat_l1 ) ) {
                wp_send_json_error( array( 'message' => 'cat_l1 requis pour niveau 2.' ) );
            }
            $options = $this->product_sync->get_distinct_cat_level2( $cat_l1 );
        } elseif ( $level === 3 ) {
            if ( empty( $cat_l1 ) || empty( $cat_l2 ) ) {
                wp_send_json_error( array( 'message' => 'cat_l1 et cat_l2 requis pour niveau 3.' ) );
            }
            $options = $this->product_sync->get_distinct_cat_level3( $cat_l1, $cat_l2 );
        } else {
            wp_send_json_error( array( 'message' => 'Niveau invalide (2 ou 3 requis).' ) );
        }

        // Formater en {value, label} avec traduction française si disponible
        $translator = new BihrWI_Category_Translator();
        $formatted  = array();
        foreach ( $options as $opt ) {
            $formatted[] = array(
                'value' => esc_attr( $opt ),
                'label' => esc_html( $translator->translate_name( $opt ) ),
            );
        }

        wp_send_json_success( array( 'options' => $formatted ) );
    }

    /**
     * Endpoint AJAX pour récupérer tous les IDs de produits correspondant aux filtres actuels.
     */
    public function ajax_get_all_filtered_ids() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée.' ) );
        }

        $search          = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $stock_filter    = isset( $_POST['stock_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['stock_filter'] ) ) : '';
        $price_min       = isset( $_POST['price_min'] ) ? sanitize_text_field( wp_unslash( $_POST['price_min'] ) ) : '';
        $price_max       = isset( $_POST['price_max'] ) ? sanitize_text_field( wp_unslash( $_POST['price_max'] ) ) : '';
        $category_filter = isset( $_POST['category_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['category_filter'] ) ) : '';
        $cat_l1      = isset( $_POST['cat_l1'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l1'] ) ) : '';
        $cat_l2      = isset( $_POST['cat_l2'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l2'] ) ) : '';
        $cat_l3      = isset( $_POST['cat_l3'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l3'] ) ) : '';
        $cat_l2_not  = isset( $_POST['cat_l2_not'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l2_not'] ) ) : '';

        $ids = $this->product_sync->get_all_filtered_product_ids(
            $search,
            $stock_filter,
            $price_min,
            $price_max,
            $category_filter,
            $cat_l1,
            $cat_l2,
            $cat_l3,
            $cat_l2_not,
            true
        );

        wp_send_json_success( array( 'ids' => $ids, 'count' => count( $ids ) ) );
    }
}
