<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Catalogs {
    /**
     * Handler pour le bouton "Fusionner les catalogues"
     */
    public function handle_merge_catalogs() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_merge_catalogs_action', 'bihrwi_merge_catalogs_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

        try {
            $count = $this->product_sync->merge_catalogs_from_directory();
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_merge_success' => 1,
                    'bihrwi_merge_count'   => $count,
                ),
                $redirect_url
            );
        } catch ( Exception $e ) {
            $this->logger->log( 'Fusion catalogues: erreur – ' . $e->getMessage() );
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_merge_error' => 1,
                    'bihrwi_msg'         => urlencode( $e->getMessage() ),
                ),
                $redirect_url
            );
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }
	public function handle_reset_data() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Permission denied.' );
    }

    check_admin_referer( 'bihrwi_reset_data_action', 'bihrwi_reset_data_nonce' );

    global $wpdb;

    // 1) On efface la table
    $wpdb->query( $wpdb->prepare( "TRUNCATE TABLE {$wpdb->prefix}bihr_products" ) );

    // 2) On efface les fichiers CSV
    $import_dir = WP_CONTENT_DIR . '/uploads/bihr-import/';
    if ( is_dir( $import_dir ) ) {
        foreach ( glob( $import_dir . '*.csv' ) as $file ) {
            if ( file_exists( $file ) ) {
                wp_delete_file( $file );
            }
        }
        foreach ( glob( $import_dir . '*.zip' ) as $file ) {
            if ( file_exists( $file ) ) {
                wp_delete_file( $file );
            }
        }
    }

    // 3) On supprime les options internes
    delete_option( 'bihrwi_prices_generation' );
    delete_transient( 'bihrwi_api_token' );

    // Redirection avec notification
    $redirect = add_query_arg(
        array(
            'page'                => 'bihr-products',
            'bihrwi_reset_success' => 1,
        ),
        admin_url( 'admin.php' )
    );

    wp_safe_redirect( $redirect );
    exit;
}

	/**
	 * Handler pour télécharger tous les catalogues nécessaires en une seule action
	 */
	public function handle_download_all_catalogs() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Permission denied.' );
		}

		check_admin_referer( 'bihrwi_download_all_action', 'bihrwi_download_all_nonce' );

		$redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

        try {
			$this->logger->log( 'Téléchargement de tous les catalogues: démarrage' );

			// Liste des catalogues à télécharger
			// Extended (cat-extended-full-*.zip) sert pour la hiérarchie,
            // mais on a toujours besoin de References / Images / Stocks / Attributes
            // pour que la fusion produise des produits complets.
			$catalogs = array(
				'References'   => 'References',
                'ExtendedFull' => 'Extended',
				'Attributes'   => 'Attributes',
				'Images'       => 'Images',
				'Stocks'       => 'Stocks',
			);
            $downloaded_files = array();

			foreach ( $catalogs as $name => $path ) {
				$this->logger->log( "Téléchargement du catalogue: {$name}" );

				// 1. Démarrer la génération
				$ticket_id = $this->api_client->start_catalog_generation( $path );
				$this->logger->log( "Ticket ID pour {$name}: {$ticket_id}" );

				// 2. Attendre que le fichier soit prêt (max 5 minutes)
				$max_attempts = 60; // 60 * 5 secondes = 5 minutes
				$attempt      = 0;
				$status       = 'PROCESSING';

				while ( $attempt < $max_attempts && $status === 'PROCESSING' ) {
					sleep( 5 );
					$status_response = $this->api_client->get_catalog_status( $ticket_id );
					$status          = strtoupper( $status_response['status'] ?? '' );
					$attempt++;

					$this->logger->log( "Status {$name} (tentative {$attempt}): {$status}" );
				}

				if ( $status === 'ERROR' ) {
					$error_msg = $status_response['error'] ?? 'Erreur inconnue';
					throw new Exception( "Erreur lors de la génération du catalogue {$name}: {$error_msg}" );
				}

				if ( $status !== 'DONE' ) {
					throw new Exception( "Timeout lors de la génération du catalogue {$name}" );
				}

				// 3. Télécharger le fichier
				$download_id = $status_response['downloadId'] ?? '';
				if ( empty( $download_id ) || $download_id === '00000000000000000000000000000000' ) {
					$this->logger->log( "Catalogue {$name} non disponible (downloadId vide ou nul), passage au suivant" );
					continue; // Passe au catalogue suivant
				}

				$zip_file = $this->api_client->download_catalog_file( $download_id, strtolower( $name ) );
				if ( ! $zip_file ) {
					$this->logger->log( "Échec téléchargement {$name}, passage au suivant" );
					continue; // Passe au catalogue suivant au lieu de planter
				}

				$downloaded_files[ $name ] = $zip_file;
				$this->logger->log( "Catalogue {$name} téléchargé: {$zip_file}" );
			}

			// 4. Extraire tous les fichiers ZIP dans le dossier d'import
			$import_dir = WP_CONTENT_DIR . '/uploads/bihr-import/';
			if ( ! is_dir( $import_dir ) ) {
				wp_mkdir_p( $import_dir );
			}

			$total_extracted = 0;
			foreach ( $downloaded_files as $name => $zip_file ) {
				$extracted = $this->product_sync->extract_zip_to_import_dir( $zip_file );
				$total_extracted += $extracted;
				$this->logger->log( "Extraction {$name}: {$extracted} fichiers" );
			}

			$catalogs_downloaded = count( $downloaded_files );
            $this->logger->log( "Téléchargement terminé: {$catalogs_downloaded} catalogues, {$total_extracted} fichiers CSV extraits" );

			$redirect_url = add_query_arg(
				array(
					'bihrwi_download_success'   => 1,
					'bihrwi_files_count'        => $total_extracted,
					'bihrwi_catalogs_count'     => $catalogs_downloaded,
				),
                $redirect_url
            );

		} catch ( Exception $e ) {
			$this->logger->log( 'Erreur téléchargement catalogues: ' . $e->getMessage() );

			$redirect_url = add_query_arg(
				array(
					'bihrwi_download_error' => 1,
					'bihrwi_msg'            => urlencode( $e->getMessage() ),
				),
				$redirect_url
			);
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Handler AJAX pour le téléchargement de tous les catalogues
	 */
	public function ajax_download_all_catalogs() {
		check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ) );
		}

		try {
			$this->logger->log( 'AJAX: Téléchargement de tous les catalogues' );

            // Liste des catalogues
            // On garde Extended pour les catégories hiérarchiques,
            // mais aussi References / Images / Stocks / Attributes
            // pour avoir toutes les données nécessaires à la fusion.
            $catalogs = array(
                'References'   => 'References',
                'ExtendedFull' => 'Extended',
                'Attributes'   => 'Attributes',
                'Images'       => 'Images',
                'Stocks'       => 'Stocks',
            );
            $downloaded_files = array();
		$failed_catalogs  = array();
		$max_retries      = 3; // Nombre de tentatives pour chaque catalogue

		// Première passe : essayer de télécharger tous les catalogues
		foreach ( $catalogs as $name => $path ) {
			$this->logger->log( "AJAX: Téléchargement du catalogue: {$name}" );

			try {
				$ticket_id       = $this->api_client->start_catalog_generation( $path );

				// Attendre 2 secondes avant de vérifier le statut (rate limit: 1/sec)
				sleep( 2 );

				$max_attempts    = 120; // 120 * 5 sec = 10 minutes max
				$attempt         = 0;

				// Vérifie immédiatement le statut
				$status_response = $this->api_client->get_catalog_status( $ticket_id );
				$status          = strtoupper( $status_response['status'] ?? '' );

				// Continue à vérifier tant que c'est en PROCESSING
				while ( $attempt < $max_attempts && $status === 'PROCESSING' ) {
					sleep( 5 );
					$status_response = $this->api_client->get_catalog_status( $ticket_id );
					$status          = strtoupper( $status_response['status'] ?? '' );
					$attempt++;

					// Log toutes les 6 tentatives (30 secondes)
					if ( $attempt % 6 === 0 ) {
						$elapsed = ( $attempt * 5 ) / 60;
						$this->logger->log( "AJAX: Status {$name}: {$status} (temps écoulé: " . number_format( $elapsed, 1 ) . " min)" );
					}
				}

				if ( $status === 'ERROR' ) {
					$error_msg = $status_response['error'] ?? 'Erreur inconnue';
					$this->logger->log( "AJAX: Erreur génération {$name}: {$error_msg}" );
					$failed_catalogs[ $name ] = $path;
					continue;
				}

				if ( $status === 'PROCESSING' ) {
					$this->logger->log( "AJAX: Catalogue {$name} toujours en PROCESSING après 10 minutes, ajout pour réessai" );
					$failed_catalogs[ $name ] = $path;
					continue;
				}

				if ( $status !== 'DONE' ) {
					$this->logger->log( "AJAX: Statut inattendu pour {$name}: {$status}" );
					$failed_catalogs[ $name ] = $path;
					continue;
				}

				$download_id = $status_response['downloadId'] ?? '';
				if ( empty( $download_id ) || $download_id === '00000000000000000000000000000000' ) {
					$this->logger->log( "AJAX: Catalogue {$name} non disponible (downloadId vide ou nul)" );
					continue; // Ne pas réessayer si le catalogue n'existe pas
				}

				$zip_file = $this->api_client->download_catalog_file( $download_id, strtolower( $name ) );
				if ( ! $zip_file ) {
					$this->logger->log( "AJAX: Échec téléchargement {$name}" );
					$failed_catalogs[ $name ] = $path;
					continue;
				}

				$downloaded_files[ $name ] = $zip_file;
				$this->logger->log( "AJAX: Catalogue {$name} téléchargé avec succès" );

				// Attendre 2 secondes avant le prochain catalogue (rate limit: 1/sec)
				sleep( 2 );

			} catch ( Exception $catalog_error ) {
				$this->logger->log( "AJAX: Exception pour {$name}: " . $catalog_error->getMessage() );
				$failed_catalogs[ $name ] = $path;

				// Attendre 2 secondes même en cas d'erreur pour éviter le rate limit
				sleep( 2 );
			}
		}

		// Réessayer les catalogues échoués
		$retry_count = 0;
		while ( ! empty( $failed_catalogs ) && $retry_count < $max_retries ) {
			$retry_count++;
			$this->logger->log( "AJAX: Nouvelle tentative ({$retry_count}/{$max_retries}) pour " . count( $failed_catalogs ) . " catalogue(s)" );

			// Attendre 15 secondes entre chaque série de réessais pour laisser l'API respirer
			if ( $retry_count > 1 ) {
				$this->logger->log( "AJAX: Pause de 15 secondes avant la nouvelle tentative..." );
				sleep( 15 );
			}

			$still_failed = array();

			foreach ( $failed_catalogs as $name => $path ) {
				$this->logger->log( "AJAX: Réessai du catalogue: {$name}" );

				try {
					$ticket_id       = $this->api_client->start_catalog_generation( $path );

					// Attendre 2 secondes avant de vérifier le statut (rate limit: 1/sec)
					sleep( 2 );

					$max_attempts    = 120; // 10 minutes max
					$attempt         = 0;

					$status_response = $this->api_client->get_catalog_status( $ticket_id );
					$status          = strtoupper( $status_response['status'] ?? '' );

					while ( $attempt < $max_attempts && $status === 'PROCESSING' ) {
						sleep( 5 );
						$status_response = $this->api_client->get_catalog_status( $ticket_id );
						$status          = strtoupper( $status_response['status'] ?? '' );
						$attempt++;

						// Log toutes les 6 tentatives (30 secondes)
						if ( $attempt % 6 === 0 ) {
							$elapsed = ( $attempt * 5 ) / 60;
							$this->logger->log( "AJAX: Réessai {$name}: {$status} (temps écoulé: " . number_format( $elapsed, 1 ) . " min)" );
						}
					}

					if ( $status === 'ERROR' ) {
						$this->logger->log( "AJAX: Erreur lors du réessai de {$name}" );
						$still_failed[ $name ] = $path;
						continue;
					}

					if ( $status === 'PROCESSING' ) {
						$this->logger->log( "AJAX: {$name} toujours en PROCESSING après 10 minutes (réessai)" );
						$still_failed[ $name ] = $path;
						continue;
					}

					if ( $status !== 'DONE' ) {
						$still_failed[ $name ] = $path;
						continue;
					}

					$download_id = $status_response['downloadId'] ?? '';
					if ( empty( $download_id ) || $download_id === '00000000000000000000000000000000' ) {
						continue; // Ne pas réessayer
					}

					$zip_file = $this->api_client->download_catalog_file( $download_id, strtolower( $name ) );
					if ( ! $zip_file ) {
						$still_failed[ $name ] = $path;
						continue;
					}

					$downloaded_files[ $name ] = $zip_file;
					$this->logger->log( "AJAX: Catalogue {$name} téléchargé avec succès (après réessai)" );

					// Attendre 2 secondes avant le prochain catalogue (rate limit: 1/sec)
					sleep( 2 );

				} catch ( Exception $catalog_error ) {
					$this->logger->log( "AJAX: Exception réessai {$name}: " . $catalog_error->getMessage() );
					$still_failed[ $name ] = $path;

					// Attendre 2 secondes même en cas d'erreur pour éviter le rate limit
					sleep( 2 );
				}
			}

			$failed_catalogs = $still_failed;
		}			// Extraction
			$import_dir = WP_CONTENT_DIR . '/uploads/bihr-import/';
			if ( ! is_dir( $import_dir ) ) {
				wp_mkdir_p( $import_dir );
			}

			$total_extracted = 0;
			foreach ( $downloaded_files as $name => $zip_file ) {
				$extracted        = $this->product_sync->extract_zip_to_import_dir( $zip_file );
				$total_extracted += $extracted;
			}

			$catalogs_downloaded = count( $downloaded_files );
			$this->logger->log( "AJAX: Téléchargement terminé - {$catalogs_downloaded} catalogues, {$total_extracted} fichiers" );

			wp_send_json_success( array(
				'files_count'    => $total_extracted,
				'catalogs_count' => $catalogs_downloaded,
			) );

		} catch ( Exception $e ) {
			$this->logger->log( 'AJAX: Erreur - ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

    /**
     * AJAX: Lance la génération des catalogues et retourne un session_id immédiatement.
     * Remplace l'attente serveur par un polling côté client (bihrwi_check_catalog_download_status).
     */
    public function ajax_start_catalog_download() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission refusée.', 'bihr-synch' ) ) );
        }

        $catalogs = array(
            'References'   => 'References',
            'ExtendedFull' => 'Extended',
            'Attributes'   => 'Attributes',
            'Images'       => 'Images',
            'Stocks'       => 'Stocks',
        );

        try {
            $session_id  = substr( md5( uniqid( '', true ) ), 0, 16 );
            $ticket_data = array();

            foreach ( $catalogs as $name => $path ) {
                $ticket_id               = $this->api_client->start_catalog_generation( $path );
                $ticket_data[ $name ] = array(
                    'path'      => $path,
                    'ticket_id' => $ticket_id,
                    'status'    => 'PROCESSING',
                );
                $this->logger->log( "Catalog download lancé: {$name} → ticket {$ticket_id}" );
            }

            set_transient( 'bihrwi_catalog_dl_' . $session_id, $ticket_data, 30 * MINUTE_IN_SECONDS );

            wp_send_json_success( array(
                'session_id' => $session_id,
                'total'      => count( $ticket_data ),
            ) );

        } catch ( Exception $e ) {
            $this->logger->log( 'Catalog start error: ' . $e->getMessage() );
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * AJAX: Vérifie l'état de génération et télécharge/extrait quand tous sont prêts.
     */
    public function ajax_check_catalog_download_status() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission refusée.', 'bihr-synch' ) ) );
        }

        $session_id = sanitize_text_field( isset( $_POST['session_id'] ) ? $_POST['session_id'] : '' );
        if ( empty( $session_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Session invalide.', 'bihr-synch' ) ) );
            return;
        }

        $ticket_data = get_transient( 'bihrwi_catalog_dl_' . $session_id );
        if ( false === $ticket_data ) {
            wp_send_json_error( array( 'message' => __( 'Session expirée. Veuillez recommencer.', 'bihr-synch' ) ) );
            return;
        }

        try {
            $done_count = 0;
            $all_done   = true;

            $delay_between_checks = 1.1; // 1.1s entre chaque vérification (rate limit: 1/sec)
            foreach ( $ticket_data as $name => &$info ) {
                if ( in_array( $info['status'], array( 'DONE', 'ERROR' ), true ) ) {
                    if ( 'DONE' === $info['status'] ) {
                        $done_count++;
                    }
                    continue;
                }

                $status_response = $this->api_client->get_catalog_status( $info['ticket_id'] );
                $status          = strtoupper( $status_response['status'] ?? '' );
                $info['status']  = $status;

                if ( 'DONE' === $status ) {
                    $info['download_id'] = $status_response['downloadId'] ?? '';
                    $done_count++;
                } elseif ( 'ERROR' === $status ) {
                    $info['error'] = $status_response['error'] ?? 'Erreur inconnue';
                } else {
                    $all_done = false;
                }

                // Pause entre chaque appel API pour respecter le rate limit (1/sec)
                usleep( (int) ( $delay_between_checks * 1000000 ) );
            }
            unset( $info );

            set_transient( 'bihrwi_catalog_dl_' . $session_id, $ticket_data, 30 * MINUTE_IN_SECONDS );

            if ( ! $all_done ) {
                wp_send_json_success( array(
                    'status'     => 'processing',
                    'done_count' => $done_count,
                    'total'      => count( $ticket_data ),
                ) );
                return;
            }

            // Tous prêts → télécharger et extraire
            $import_dir = WP_CONTENT_DIR . '/uploads/bihr-import/';
            if ( ! is_dir( $import_dir ) ) {
                wp_mkdir_p( $import_dir );
            }

            $downloaded_files = array();
            foreach ( $ticket_data as $name => $info ) {
                if ( 'DONE' !== $info['status'] ) {
                    continue;
                }
                $download_id = $info['download_id'] ?? '';
                if ( empty( $download_id ) || '00000000000000000000000000000000' === $download_id ) {
                    continue;
                }
                $zip_file = $this->api_client->download_catalog_file( $download_id, strtolower( $name ) );
                if ( $zip_file ) {
                    $downloaded_files[ $name ] = $zip_file;
                    $this->logger->log( "Catalog {$name} téléchargé: {$zip_file}" );
                }
            }

            $total_extracted = 0;
            foreach ( $downloaded_files as $zip_file ) {
                $total_extracted += $this->product_sync->extract_zip_to_import_dir( $zip_file );
            }

            delete_transient( 'bihrwi_catalog_dl_' . $session_id );
            $this->logger->log( 'Catalog download terminé: ' . count( $downloaded_files ) . " catalogues, {$total_extracted} fichiers" );

            wp_send_json_success( array(
                'status'         => 'complete',
                'catalogs_count' => count( $downloaded_files ),
                'files_count'    => $total_extracted,
            ) );

        } catch ( Exception $e ) {
            $this->logger->log( 'Catalog status error: ' . $e->getMessage() );
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

	/**
	 * Handler AJAX pour la fusion des catalogues
	 */
	public function ajax_merge_catalogs() {
		check_ajax_referer( 'bihrwi_merge_catalogs_action', '_wpnonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			$this->send_progress_json( 'error', 'Permission denied.', 0, 1 );
			wp_die();
		}

		// Pas de limite de temps ni d'interruption par le client pour cette opération longue
		set_time_limit( 0 );
		ignore_user_abort( true );

		// Désactiver le cache de sortie pour permettre le streaming
		if ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Accel-Buffering: no' );

		$this->logger->log( 'AJAX: Fusion des catalogues (streaming)' );

		try {
			$this->send_progress_json( 'progress', 'Démarrage de la fusion des catalogues...', 0, 100 );

			$total_products = $this->product_sync->merge_catalogs_from_directory( function( $type, $message, $current, $total, $extra = array() ) {
			    $this->send_progress_json( $type, $message, $current, $total, '', $extra );
			} );

			$this->logger->log( "AJAX: Fusion terminée - {$total_products} produits" );
			$redirect_url = add_query_arg(
			    array(
			        'page'               => 'bihr-products',
			        'bihrwi_merge_success' => 1,
			        'bihrwi_merge_count'   => $total_products,
			    ),
			    admin_url( 'admin.php' )
			);
			$this->send_progress_json( 'complete', "Fusion terminée. {$total_products} produits traités.", $total_products, $total_products, $redirect_url );

		} catch ( Exception $e ) {
			$this->logger->log( 'AJAX: Erreur fusion - ' . $e->getMessage() );
			$this->send_progress_json( 'error', 'Erreur lors de la fusion : ' . $e->getMessage(), 0, 1 );
		}
		wp_die();
	}

	// Helper pour envoyer les données de progression en JSON
	protected function send_progress_json( $type, $message, $current = 0, $total = 0, $redirect_url = '', $extra = array() ) {
		$data = array(
			'type'         => $type,
			'message'      => $message,
			'current'      => $current,
			'total'        => $total,
			'redirect_url' => $redirect_url,
		);
		if ( ! empty( $extra ) ) {
			$data = array_merge( $data, $extra );
		}
		echo json_encode( $data ) . "\n";
		flush();
	}
}
