<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Schedules {

	public function handle_check_prices_now() {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( 'Permission denied.' );
    }

    check_admin_referer( 'bihrwi_check_prices_now_action', 'bihrwi_check_prices_now_nonce' );

    $redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

    $status_data = get_option( 'bihrwi_prices_generation', array() );

    if ( empty( $status_data['ticket_id'] ) ) {
        $redirect_url = add_query_arg(
            array(
                'bihrwi_check_status' => 'noticket'
            ),
            $redirect_url
        );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    try {
        $logger = new BihrWI_Logger();
        $api    = new BihrWI_API_Client( $logger );

        $ticket_id = $status_data['ticket_id'];

        // On interroge directement l’API : GenerationStatus
        $status_response = $api->get_catalog_status( $ticket_id );
        $status          = strtoupper( $status_response['status'] ?? '' );

        // Mise à jour du dernier statut affichable
        $status_data['last_status']  = $status;
        $status_data['last_checked'] = current_time( 'mysql' );
        update_option( 'bihrwi_prices_generation', $status_data );

        if ( $status === 'PROCESSING' ) {
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_check_status' => 'processing',
                ),
                $redirect_url
            );
        }

        elseif ( $status === 'ERROR' ) {
            $error_msg = $status_response['error'] ?? 'Erreur inconnue.';
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_check_status' => 'error',
                    'bihrwi_msg'          => urlencode( $error_msg ),
                ),
                $redirect_url
            );
        }

        elseif ( $status === 'DONE' && ! empty( $status_response['downloadId'] ) ) {
            $download_id = $status_response['downloadId'];

            $file_path = $api->download_catalog_file( $download_id, 'prices' );

            if ( $file_path ) {
                // Fichier téléchargé avec succès
                $logger->log( "Catalogue Prices téléchargé: {$file_path}" );
                delete_option( 'bihrwi_prices_generation' );

                // Lancer automatiquement la fusion des catalogues
                $logger->log( "Démarrage automatique de la fusion des catalogues..." );

                try {
                    $product_sync = new BihrWI_Product_Sync( $logger );
                    $total_products = $product_sync->merge_catalogs_from_directory();

                    if ( $total_products > 0 ) {
                        $logger->log( "Fusion automatique réussie: {$total_products} produits" );

                        $redirect_url = add_query_arg(
                            array(
                                'bihrwi_check_status' => 'done_and_merged',
                                'bihrwi_file'         => urlencode( $file_path ),
                                'total_products'      => $total_products,
                            ),
                            $redirect_url
                        );
                    } else {
                        $logger->log( "Échec de la fusion automatique" );

                        $redirect_url = add_query_arg(
                            array(
                                'bihrwi_check_status' => 'done_merge_failed',
                                'bihrwi_file'         => urlencode( $file_path ),
                            ),
                            $redirect_url
                        );
                    }
                } catch ( Exception $merge_error ) {
                    $logger->log( "Exception lors de la fusion: " . $merge_error->getMessage() );

                    $redirect_url = add_query_arg(
                        array(
                            'bihrwi_check_status' => 'done',
                            'bihrwi_file'         => urlencode( $file_path ),
                            'merge_error'         => urlencode( $merge_error->getMessage() ),
                        ),
                        $redirect_url
                    );
                }
            } else {
                $redirect_url = add_query_arg(
                    array(
                        'bihrwi_check_status' => 'downloadfail',
                    ),
                    $redirect_url
                );
            }
        }

    } catch ( Exception $e ) {
        $redirect_url = add_query_arg(
            array(
                'bihrwi_check_status' => 'exception',
                'bihrwi_msg'          => urlencode( $e->getMessage() ),
            ),
            $redirect_url
        );
    }

    wp_safe_redirect( $redirect_url );
    exit;
}

    public function handle_start_prices_generation() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_start_prices_action', 'bihrwi_start_prices_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

        try {
            // Démarre la génération du catalog Prices (l'API ajoutera /Full automatiquement)
            $ticket_id = $this->api_client->start_catalog_generation( 'Prices' );

            update_option(
                'bihrwi_prices_generation',
                array(
                    'ticket_id'  => $ticket_id,
                    'started_at' => current_time( 'mysql' ),
                )
            );

            $this->logger->log( 'Prices: génération démarrée (ticket_id=' . $ticket_id . ').' );

            // On force un cron dans 5 minutes
            wp_schedule_single_event( time() + 300, 'bihrwi_check_prices_catalog_event' );

            $redirect_url = add_query_arg( array( 'bihrwi_prices_started' => 1 ), $redirect_url );
        } catch ( Exception $e ) {
            $this->logger->log( 'Prices: erreur démarrage – ' . $e->getMessage() );
            $redirect_url = add_query_arg(
                array(
                    'bihrwi_prices_error' => 1,
                    'bihrwi_msg'          => urlencode( $e->getMessage() ),
                ),
                $redirect_url
            );
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Handler POST: sauvegarde de la whitelist des catégories autorisées à l'import.
     */
    public function handle_save_cat_whitelist() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }
        check_admin_referer( 'bihrwi_cat_whitelist_action', 'bihrwi_cat_whitelist_nonce' );

        $raw = isset( $_POST['bihrwi_cat_l1_whitelist'] ) ? (array) $_POST['bihrwi_cat_l1_whitelist'] : array();
        $whitelist = array_map( 'sanitize_text_field', array_map( 'wp_unslash', $raw ) );
        $whitelist = array_values( array_filter( $whitelist ) );

        update_option( 'bihrwi_cat_l1_whitelist', $whitelist );

        wp_redirect( add_query_arg( array( 'page' => 'bihr-products', 'bihrwi_whitelist_saved' => 1 ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Handler POST: sauvegarde du planning de génération du catalog Prices
     */
    public function handle_save_prices_schedule() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_prices_schedule_action', 'bihrwi_prices_schedule_nonce' );

        $redirect_url = add_query_arg( array( 'page' => 'bihr-products' ), admin_url( 'admin.php' ) );

        $enabled  = isset( $_POST['prices_schedule_enabled'] );
        $weekday  = sanitize_text_field( $_POST['prices_schedule_weekday'] ?? 'monday' );
        $interval = sanitize_text_field( $_POST['prices_schedule_interval'] ?? 'weekly' ); // weekly | biweekly
        $time     = sanitize_text_field( $_POST['prices_schedule_time'] ?? '02:00' );

        $settings = array(
            'enabled'  => $enabled,
            'weekday'  => $weekday,
            'interval' => $interval,
            'time'     => $time,
        );

        update_option( 'bihrwi_prices_schedule', $settings );

        // Déplanifie l'ancien cron
        $timestamp = wp_next_scheduled( 'bihrwi_auto_prices_generation' );
        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, 'bihrwi_auto_prices_generation' );
        }

        // Replanifie si activé
        if ( $enabled ) {
            $next_run = $this->calculate_next_prices_time( $weekday, $time, $interval );
            $recurrence = $interval === 'biweekly' ? 'biweekly' : 'weekly';
            wp_schedule_event( $next_run, $recurrence, 'bihrwi_auto_prices_generation' );
            $this->logger->log( 'Planning Prices sauvegardé. Prochaine exécution: ' . wp_date( 'Y-m-d H:i:s', $next_run ) );
        } else {
            $this->logger->log( 'Planning Prices désactivé.' );
        }

        $redirect_url = add_query_arg( array( 'bihrwi_prices_schedule_saved' => 1 ), $redirect_url );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Handler POST: Exécuter immédiatement la tâche de génération Prices (hors planning)
     */
    public function handle_run_prices_cron_now() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_run_prices_cron_now_action', 'bihrwi_run_prices_cron_now_nonce' );

        // Lancer la génération via le même flux que le cron planifié
        $this->run_auto_prices_generation();

        $redirect_url = add_query_arg( array( 'page' => 'bihr-products', 'bihrwi_prices_started' => 1 ), admin_url( 'admin.php' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /* =========================================================
     *   SYNCHRONISATION AUTOMATIQUE DES STOCKS
     * ======================================================= */

    /**
     * Initialise le WP-Cron pour la synchronisation automatique
     */
    public function setup_stock_sync_cron() {
        $settings = get_option( 'bihrwi_stock_sync_settings', array( 'enabled' => false ) );

        // Si désactivé, supprimer le cron
        if ( empty( $settings['enabled'] ) ) {
            $timestamp = wp_next_scheduled( 'bihrwi_auto_stock_sync' );
            if ( $timestamp ) {
                wp_unschedule_event( $timestamp, 'bihrwi_auto_stock_sync' );
            }
            return;
        }

        // Vérifier si le cron est déjà planifié
        if ( ! wp_next_scheduled( 'bihrwi_auto_stock_sync' ) ) {
            $frequency = $settings['frequency'] ?? 'daily';
            $time = $settings['time'] ?? '02:00';

            // Calculer le timestamp de la première exécution
            $first_run = BihrWI_Stock_Schedule::next_run( $frequency, $time );

            wp_schedule_event( $first_run, $frequency, 'bihrwi_auto_stock_sync' );

            $this->logger->log( "WP-Cron planifié pour synchronisation automatique: " . wp_date( 'Y-m-d H:i:s', $first_run ) );
        }
    }

    /**
     * Calcule le prochain lancement Prices selon un jour de semaine, une heure et un intervalle (weekly/biweekly)
     */
    private function calculate_next_prices_time( $weekday = 'monday', $time = '02:00', $interval = 'weekly' ) {
        // Calcule en heure locale WordPress, convertit en UTC pour WP‑Cron
        $tz  = wp_timezone();
        $now = new DateTimeImmutable( 'now', $tz );

        // Normaliser inputs
        $weekday = strtolower( $weekday );
        $allowed_weekdays = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );
        if ( ! in_array( $weekday, $allowed_weekdays, true ) ) {
            $weekday = 'monday';
        }

        if ( ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
            $time = '02:00';
        }

        list( $hour, $minute ) = explode( ':', $time );
        $weekdayName = ucfirst( $weekday );

        // Obtenir le jour de la semaine actuellement (en minuscules pour comparaison)
        $currentDayName = strtolower( $now->format( 'l' ) );

        // Choisir le créneau imminent: si aujourd'hui correspond et l'heure n'est pas passée, on prend aujourd'hui
        if ( $currentDayName === $weekday ) {
            $candidate = $now->setTime( (int) $hour, (int) $minute );
            $next = ( $now < $candidate ) ? $candidate : $now->modify( 'next ' . $weekdayName )->setTime( (int) $hour, (int) $minute );
        } else {
            $next = $now->modify( 'next ' . $weekdayName )->setTime( (int) $hour, (int) $minute );
        }

        // Pour biweekly, la récurrence sera de 14 jours; le premier lancement reste le prochain créneau
        // Convertir en UTC pour WP‑Cron
        return $next->setTimezone( new DateTimeZone( 'UTC' ) )->getTimestamp();
    }

    /**
     * Handler POST: Sauvegarde des paramètres de synchronisation
     */
    public function handle_save_stock_sync_settings() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Permission refusée' );
        }

        check_admin_referer( 'bihrwi_stock_sync_settings', 'bihrwi_stock_sync_nonce' );

        $enabled = isset( $_POST['sync_enabled'] ) ? true : false;
        $frequency = sanitize_text_field( $_POST['sync_frequency'] ?? 'daily' );
        $time = sanitize_text_field( $_POST['sync_time'] ?? '02:00' );

        $result = BihrWI_Stock_Schedule::save( $enabled, $frequency, $time );
        if ( is_wp_error( $result ) ) {
            wp_die( esc_html( $result->get_error_message() ) );
        }

        $redirect_url = add_query_arg(
            array(
                'page' => 'bihr-imported-products',
                'sync_settings_saved' => '1'
            ),
            admin_url( 'admin.php' )
        );

        wp_redirect( $redirect_url );
        exit;
    }

    /**
     * Planifie ou supprime le cron de génération Prices selon les réglages sauvegardés
     */
    public function setup_prices_schedule_cron() {
        $settings = get_option( 'bihrwi_prices_schedule', array( 'enabled' => false ) );

        if ( empty( $settings['enabled'] ) ) {
            $timestamp = wp_next_scheduled( 'bihrwi_auto_prices_generation' );
            if ( $timestamp ) {
                wp_unschedule_event( $timestamp, 'bihrwi_auto_prices_generation' );
            }
            return;
        }

        if ( ! wp_next_scheduled( 'bihrwi_auto_prices_generation' ) ) {
            $weekday  = $settings['weekday'] ?? 'monday';
            $interval = $settings['interval'] ?? 'weekly';
            $time     = $settings['time'] ?? '02:00';

            $next_run   = $this->calculate_next_prices_time( $weekday, $time, $interval );
            $recurrence = $interval === 'biweekly' ? 'biweekly' : 'weekly';

            wp_schedule_event( $next_run, $recurrence, 'bihrwi_auto_prices_generation' );
            $this->logger->log( "WP-Cron planifié pour Prices: " . wp_date( 'Y-m-d H:i:s', $next_run ) );
        }
    }

    /**
     * Exécution cron: démarre une génération Prices si aucune en cours
     */
    public function run_auto_prices_generation() {
        // Log pour confirmer l'appel réel de la fonction
        $this->logger->log( '[TRACE] run_auto_prices_generation() appelée à ' . current_time( 'mysql' ) );

        // Évite de lancer si un ticket est déjà en cours
        $status_data = get_option( 'bihrwi_prices_generation', array() );
        if ( ! empty( $status_data['ticket_id'] ) ) {
            $this->logger->log( 'Cron Prices: génération déjà en cours, skip.' );
            return;
        }

        try {
            update_option( 'bihrwi_prices_last_run', current_time( 'mysql' ) );
            $ticket_id = $this->api_client->start_catalog_generation( 'Prices' );
            update_option(
                'bihrwi_prices_generation',
                array(
                    'ticket_id'  => $ticket_id,
                    'started_at' => current_time( 'mysql' ),
                )
            );

            // Planifie la première vérification dans 5 minutes
            wp_schedule_single_event( time() + 300, 'bihrwi_check_prices_catalog_event' );

            $this->logger->log( 'Cron Prices: génération démarrée (ticket_id=' . $ticket_id . ').' );
        } catch ( Exception $e ) {
            $this->logger->log( 'Cron Prices: échec démarrage — ' . $e->getMessage() );
        }
    }

    /**
     * AJAX: Synchronisation manuelle immédiate
     */
    public function ajax_manual_stock_sync() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée' ) );
        }

        try {
            $job = BihrWI_Tasks::stock( true );
            if ( false === $job ) {
                wp_send_json_success( get_option( BihrWI_Tasks::STATE, array( 'active' => true ) ) );
            }
            wp_send_json_success( $job );
        } catch ( Throwable $error ) {
            $this->logger->error( 'Échec du lancement de la synchronisation des stocks.' );
            wp_send_json_error( array( 'message' => 'Synchronisation indisponible. Consultez les journaux BIHR.' ) );
        }
    }
}
