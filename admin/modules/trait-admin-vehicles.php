<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Vehicles {
	/**
	 * AJAX: Import de la liste des véhicules depuis VehiclesList.csv
	 */
	public function ajax_import_vehicles() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission refusée' ) );
		}

		try {
			$compatibility = new BihrWI_Vehicle_Compatibility();
			$result = $compatibility->import_vehicles_list();

			if ( $result['success'] ) {
				wp_send_json_success( array(
					'message' => sprintf(
                        /* translators: 1: nombre de véhicules importés, 2: nombre d'échecs */
                        'Import terminé : %1$d véhicules importés, %2$d échecs',
						$result['imported'],
						$result['errors']
					),
					'imported' => $result['imported'],
					'errors' => $result['errors']
				) );
			} else {
				wp_send_json_error( array( 'message' => $result['message'] ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Import de compatibilités pour une marque spécifique
	 */
	/**
	 * AJAX: Import de compatibilité par marque avec support de progression
	 */
	public function ajax_import_compatibility() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission refusée' ) );
		}

		$brand = isset( $_POST['brand'] ) ? sanitize_text_field( $_POST['brand'] ) : '';
		$batch_start = isset( $_POST['batch_start'] ) ? intval( $_POST['batch_start'] ) : 0;

		if ( empty( $brand ) ) {
			wp_send_json_error( array( 'message' => 'Marque non spécifiée' ) );
		}

		try {
			$compatibility = new BihrWI_Vehicle_Compatibility();
			$result = $compatibility->import_brand_compatibility( $brand, null, $batch_start );

			if ( $result['success'] ) {
				wp_send_json_success( array(
					'message' => sprintf(
                        /* translators: 1: marque, 2: nombre de compatibilités */
                        '%1$s : %2$d compatibilités importées (batch)',
						$brand,
						$result['imported']
					),
					'imported'      => $result['imported'],
					'errors'        => $result['errors'],
					'brand'         => $brand,
					'progress'      => $result['progress'],
					'processed'     => $result['processed'],
					'total_lines'   => $result['total_lines'],
					'is_complete'   => $result['is_complete'],
					'next_batch'    => $result['next_batch'],
				) );
			} else {
				wp_send_json_error( array( 'message' => $result['message'] ?? 'Erreur d\'import' ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Import de toutes les compatibilités (toutes les marques)
	 */
	/**
	 * AJAX: Import de toutes les compatibilités avec progression par batch
	 */
	public function ajax_import_all_compatibility() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission refusée' ) );
		}

		$brand = isset( $_POST['brand'] ) ? sanitize_text_field( $_POST['brand'] ) : '';
		$batch_start = isset( $_POST['batch_start'] ) ? intval( $_POST['batch_start'] ) : 0;

		if ( empty( $brand ) ) {
			wp_send_json_error( array( 'message' => 'Marque non spécifiée' ) );
		}

		try {
			$compatibility = new BihrWI_Vehicle_Compatibility();
			$result = $compatibility->import_brand_compatibility( $brand, null, $batch_start );

			if ( $result['success'] ) {
				wp_send_json_success( array(
					'message' => sprintf(
						'%s : %d compatibilités importées (batch)',
						$brand,
						$result['imported']
					),
					'imported'      => $result['imported'],
					'errors'        => $result['errors'],
					'brand'         => $brand,
					'progress'      => $result['progress'],
					'processed'     => $result['processed'],
					'total_lines'   => $result['total_lines'],
					'is_complete'   => $result['is_complete'],
					'next_batch'    => $result['next_batch'],
				) );
			} else {
				wp_send_json_error( array( 'message' => $result['message'] ?? 'Erreur d\'import' ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Créer/Recréer les tables de compatibilité
	 */
	public function ajax_create_compatibility_tables() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission refusée' ) );
		}

		try {
			$compatibility = new BihrWI_Vehicle_Compatibility();
			$compatibility->create_tables();

			wp_send_json_success( array(
				'message' => 'Tables créées avec succès !'
			) );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

    /**
     * AJAX: Import véhicules (alias async)
     */
    public function ajax_import_vehicles_async() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission refusée.', 'bihr-synch' ) ) );
        }
        $this->ajax_import_vehicles();
    }

    /**
     * AJAX: Purge des données de compatibilité
     */
    public function ajax_clear_compatibility() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        try {
            $compatibility = new BihrWI_Vehicle_Compatibility();
            $result = $compatibility->clear_data();

            wp_send_json_success( array(
                'message' => 'Tables vidées',
                'stats'   => $result,
            ) );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Upload VehiclesList.zip
     */
    public function ajax_upload_vehicles_zip() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        if ( empty( $_FILES['vehicles_zip'] ) || ! isset( $_FILES['vehicles_zip']['tmp_name'] ) ) {
            wp_send_json_error( array( 'message' => 'Aucun fichier reçu' ) );
        }

        try {
            $upload = wp_handle_upload( $_FILES['vehicles_zip'], array( 'test_form' => false ) );
            if ( isset( $upload['error'] ) ) {
                wp_send_json_error( array( 'message' => $upload['error'] ) );
            }

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $unzip = $compatibility->unzip_to_import_dir( $upload['file'] );

            if ( ! $unzip['success'] ) {
                wp_send_json_error( array( 'message' => $unzip['message'] ) );
            }

            wp_send_json_success( array(
                'message' => 'Archive VehiclesList.zip importée et extraite',
                'path'    => $upload['file'],
            ) );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Upload LinksList.zip
     */
    public function ajax_upload_links_zip() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        if ( empty( $_FILES['links_zip'] ) || ! isset( $_FILES['links_zip']['tmp_name'] ) ) {
            wp_send_json_error( array( 'message' => 'Aucun fichier reçu' ) );
        }

        try {
            $upload = wp_handle_upload( $_FILES['links_zip'], array( 'test_form' => false ) );
            if ( isset( $upload['error'] ) ) {
                wp_send_json_error( array( 'message' => $upload['error'] ) );
            }

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $unzip = $compatibility->unzip_to_import_dir( $upload['file'] );

            if ( ! $unzip['success'] ) {
                wp_send_json_error( array( 'message' => $unzip['message'] ) );
            }

            wp_send_json_success( array(
                'message' => 'Archive LinksList.zip importée et extraite',
                'path'    => $upload['file'],
            ) );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Upload d'un ZIP contenant les nouveaux dossiers BIHR (Extended / HardPart / RiderGear)
     */
    public function ajax_upload_new_catalog_zip() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        $field = isset( $_FILES['catalog_zip'] ) ? 'catalog_zip' : ( isset( $_FILES['new_catalog_zip'] ) ? 'new_catalog_zip' : '' );
        if ( empty( $field ) || ! isset( $_FILES[ $field ]['tmp_name'] ) ) {
            wp_send_json_error( array( 'message' => 'Aucun fichier reçu' ) );
        }

        try {
            $upload = wp_handle_upload( $_FILES[ $field ], array( 'test_form' => false ) );
            if ( isset( $upload['error'] ) ) {
                wp_send_json_error( array( 'message' => $upload['error'] ) );
            }

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $unzip = $compatibility->unzip_to_import_dir( $upload['file'] );

            if ( ! $unzip['success'] ) {
                wp_send_json_error( array( 'message' => $unzip['message'] ) );
            }

            // Scanner les sous-dossiers extraits
            $import_dir = $unzip['target'];
            $folders    = array(
                'Extended'  => $import_dir . 'Extended/',
                'HardPart'  => $import_dir . 'HardPart/',
                'RiderGear' => $import_dir . 'RiderGear/',
            );
            $found = array_filter( $folders, 'is_dir' );

            wp_send_json_success( array(
                'message'      => 'Archive extraite. ' . count( $found ) . ' dossier(s) BIHR détecté(s): ' . implode( ', ', array_keys( $found ) ),
                'folders_found' => array_keys( $found ),
                'import_dir'   => $import_dir,
            ) );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Scanne les dossiers du nouveau format et retourne les fichiers détectés
     */
    public function ajax_scan_catalog_folder() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        $upload_dir = wp_upload_dir();
        $import_dir = trailingslashit( $upload_dir['basedir'] ) . 'bihr-import/';

        $folders = array(
            'Extended'  => $import_dir . 'Extended/',
            'HardPart'  => $import_dir . 'HardPart/',
            'RiderGear' => $import_dir . 'RiderGear/',
        );

        $compatibility = new BihrWI_Vehicle_Compatibility();
        $scan_result   = array();

        foreach ( $folders as $label => $dir ) {
            if ( ! is_dir( $dir ) ) {
                $scan_result[ $label ] = array( 'exists' => false, 'files' => array() );
                continue;
            }
            $files = $compatibility->scan_catalog_folder( $dir );
            $scan_result[ $label ] = array( 'exists' => true, 'files' => $files );
        }

        wp_send_json_success( array( 'scan' => $scan_result, 'import_dir' => $import_dir ) );
    }

    /**
     * AJAX: Import des véhicules depuis le nouveau format (avec auto-détection des colonnes)
     */
    public function ajax_import_new_catalog_vehicles() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        $file_path = isset( $_POST['file_path'] ) ? sanitize_text_field( wp_unslash( $_POST['file_path'] ) ) : '';
        $truncate  = ! empty( $_POST['truncate'] ) && $_POST['truncate'] !== 'false';

        // Sécurité : le fichier doit être dans le dossier d'import
        $upload_dir = wp_upload_dir();
        $import_dir = realpath( $upload_dir['basedir'] . '/bihr-import/' );
        $real_path  = realpath( $file_path );

        if ( ! $real_path || strpos( $real_path, $import_dir ) !== 0 ) {
            wp_send_json_error( array( 'message' => 'Chemin de fichier non autorisé' ) );
        }

        try {
            $compatibility = new BihrWI_Vehicle_Compatibility();
            $result        = $compatibility->import_vehicles_from_csv_autodetect( $real_path, $truncate );

            if ( $result['success'] ) {
                wp_send_json_success( array(
                    'message'  => sprintf( '%d véhicules importés, %d erreurs', $result['imported'], $result['errors'] ),
                    'imported' => $result['imported'],
                    'errors'   => $result['errors'],
                ) );
            } else {
                wp_send_json_error( array( 'message' => $result['message'] ) );
            }
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Import des liens véhicule-produit (nouveau format, avec progression par batch)
     */
    public function ajax_import_new_catalog_links() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        $file_path   = isset( $_POST['file_path'] ) ? sanitize_text_field( wp_unslash( $_POST['file_path'] ) ) : '';
        $source_name = isset( $_POST['source_name'] ) ? sanitize_text_field( $_POST['source_name'] ) : 'BIHR';
        $batch_start = isset( $_POST['batch_start'] ) ? absint( $_POST['batch_start'] ) : 0;

        // Sécurité : le fichier doit être dans le dossier d'import
        $upload_dir = wp_upload_dir();
        $import_dir = realpath( $upload_dir['basedir'] . '/bihr-import/' );
        $real_path  = realpath( $file_path );

        if ( ! $real_path || strpos( $real_path, $import_dir ) !== 0 ) {
            wp_send_json_error( array( 'message' => 'Chemin de fichier non autorisé' ) );
        }

        try {
            $compatibility = new BihrWI_Vehicle_Compatibility();
            $result        = $compatibility->import_links_from_csv_autodetect( $real_path, $source_name, $batch_start );

            if ( $result['success'] ) {
                wp_send_json_success( array(
                    'message'     => sprintf( '%d liens importés (batch)', $result['imported'] ),
                    'imported'    => $result['imported'],
                    'errors'      => $result['errors'],
                    'total_lines' => $result['total_lines'],
                    'processed'   => $result['processed'],
                    'progress'    => $result['progress'],
                    'is_complete' => $result['is_complete'],
                    'next_batch'  => $result['next_batch'],
                ) );
            } else {
                wp_send_json_error( array( 'message' => $result['message'] ) );
            }
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * Handler POST: Import de la liste des véhicules
     */
    public function handle_import_vehicles() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission refusée' );
        }

        check_admin_referer( 'bihrwi_import_vehicles_action', 'bihrwi_import_vehicles_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-compatibility' ), admin_url( 'admin.php' ) );

        try {
            // Construire le chemin du fichier
            $upload_dir = wp_upload_dir();
            $import_dir = $upload_dir['basedir'] . '/bihr-import/';
            $file_path = $import_dir . 'VehiclesList.csv';

            if ( ! file_exists( $file_path ) ) {
                $redirect_url = add_query_arg( 'error', urlencode( 'Fichier VehiclesList.csv introuvable dans ' . $import_dir ), $redirect_url );
                wp_safe_redirect( $redirect_url );
                exit;
            }

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $result = $compatibility->import_vehicles_list( $file_path );

            if ( $result['success'] ) {
                $redirect_url = add_query_arg( array(
                    'vehicles_imported' => $result['imported']
                ), $redirect_url );
            } else {
                $redirect_url = add_query_arg( 'error', urlencode( $result['message'] ), $redirect_url );
            }

        } catch ( Exception $e ) {
                $scheduled = wp_schedule_event( $next_run, $recurrence, 'bihrwi_auto_prices_generation' );
                if ( false === $scheduled ) {
                    $this->logger->log( 'WP-Cron: échec planification Prices (intervalle manquant?).' );
                } else {
                    $this->logger->log( 'Planning Prices sauvegardé. Prochaine exécution: ' . wp_date( 'Y-m-d H:i:s', $next_run ) );
                }
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Handler POST: Import de compatibilités pour une marque
     */
    public function handle_import_compatibility() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission refusée' );
        }

        check_admin_referer( 'bihrwi_import_compatibility_action', 'bihrwi_import_compatibility_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-compatibility' ), admin_url( 'admin.php' ) );
        $brand = isset( $_POST['brand'] ) ? sanitize_text_field( $_POST['brand'] ) : '';

        if ( empty( $brand ) ) {
            $redirect_url = add_query_arg( 'error', urlencode( 'Marque non spécifiée' ), $redirect_url );
            wp_safe_redirect( $redirect_url );
            exit;
        }

        try {
            // Construire le chemin du fichier
            $upload_dir = wp_upload_dir();
            $import_dir = $upload_dir['basedir'] . '/bihr-import/';
            $file_path = $import_dir . '[' . $brand . '].csv';

            if ( ! file_exists( $file_path ) ) {
                $redirect_url = add_query_arg( 'error', urlencode( 'Fichier [' . $brand . '].csv introuvable' ), $redirect_url );
                wp_safe_redirect( $redirect_url );
                exit;
            }

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $result = $compatibility->import_brand_compatibility( $brand, $file_path );

            if ( $result['success'] ) {
                $redirect_url = add_query_arg( array(
                    'compatibility_imported' => intval( $result['imported'] ?? 0 ),
                    'brand'                   => urlencode( $brand )
                ), $redirect_url );
            } else {
                $redirect_url = add_query_arg( 'error', urlencode( $result['message'] ), $redirect_url );
            }

        } catch ( Exception $e ) {
            $redirect_url = add_query_arg( 'error', urlencode( $e->getMessage() ), $redirect_url );
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Handler POST: Import de toutes les compatibilités
     */
    public function handle_import_all_compatibility() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission refusée' );
        }

        check_admin_referer( 'bihrwi_import_all_compatibility_action', 'bihrwi_import_all_compatibility_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-compatibility' ), admin_url( 'admin.php' ) );

        try {
            $upload_dir = wp_upload_dir();
            $import_dir = $upload_dir['basedir'] . '/bihr-import/';

            $compatibility = new BihrWI_Vehicle_Compatibility();
            $brands = array( 'SHIN YO', 'TECNIUM', 'V BIKE', 'V PARTS', 'VECTOR', 'VICMA' );

            $total_imported = 0;
            $total_errors = 0;

            foreach ( $brands as $brand ) {
                $file_path = $import_dir . '[' . $brand . '].csv';

                if ( file_exists( $file_path ) ) {
                    $result = $compatibility->import_brand_compatibility( $brand, $file_path );

                    if ( $result['success'] ) {
                        $total_imported += $result['imported'];
                        $total_errors += $result['errors'];
                    }
                }
            }

            $redirect_url = add_query_arg( array(
                'compatibility_imported' => $total_imported,
                'brand' => 'Toutes les marques'
            ), $redirect_url );

        } catch ( Exception $e ) {
            $redirect_url = add_query_arg( 'error', urlencode( $e->getMessage() ), $redirect_url );
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }
}
