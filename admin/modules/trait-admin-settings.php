<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Settings {
    // === RENDER PAGES ===

    public function render_margins_page() {
        // Blocage premium
        if ( ! bwi_fs()->can_use_premium_code() ) {
            echo '<div class="notice notice-error"><p>Cette page est réservée à la version Pro. <a href="' . esc_url( bwi_fs()->get_upgrade_url() ) . '" target="_blank">Passer à la version Pro</a></p></div>';
            return;
        }
        // Traitement du formulaire de sauvegarde
        if ( isset( $_POST['bihrwi_margins_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bihrwi_margins_nonce'] ) ), 'bihrwi_save_margins' ) && current_user_can( 'manage_woocommerce' ) ) {
            $this->save_margin_settings();
            wp_redirect( add_query_arg( 'margin_saved', '1', admin_url( 'admin.php?page=bihrwi_margins' ) ) );
            exit;
        }
        if ( function_exists('bwi_fs') && bwi_fs()->is__premium_only() ) {
            include BIHRWI_PLUGIN_DIR . 'admin/views/margin-page.php';
        }
    }

    private function save_margin_settings() {
        $settings = array(
            'default_margin_type'  => sanitize_text_field( $_POST['default_margin_type'] ?? 'percentage' ),
            'default_margin_value' => floatval( $_POST['default_margin_value'] ?? 0 ),
            'category_margins'     => array(),
            'price_range_margins'  => array(),
            'priority'             => sanitize_text_field( $_POST['priority'] ?? 'specific' ),
        );

        // Marges par catégorie
        if ( isset( $_POST['category_margins'] ) && is_array( $_POST['category_margins'] ) ) {
            foreach ( $_POST['category_margins'] as $key => $data ) {
                $settings['category_margins'][ $key ] = array(
                    'enabled' => isset( $data['enabled'] ),
                    'type'    => sanitize_text_field( $data['type'] ?? 'percentage' ),
                    'value'   => floatval( $data['value'] ?? 0 ),
                );
            }
        }

        // Marges par tranche de prix
        if ( isset( $_POST['price_range_margins'] ) && is_array( $_POST['price_range_margins'] ) ) {
            foreach ( $_POST['price_range_margins'] as $data ) {
                $settings['price_range_margins'][] = array(
                    'enabled' => isset( $data['enabled'] ),
                    'min'     => floatval( $data['min'] ?? 0 ),
                    'max'     => floatval( $data['max'] ?? 999999 ),
                    'type'    => sanitize_text_field( $data['type'] ?? 'percentage' ),
                    'value'   => floatval( $data['value'] ?? 0 ),
                );
            }
        }

        update_option( 'bihrwi_margin_settings', $settings );
        $this->logger->log( 'Configuration des marges mise à jour' );
    }

    // === HANDLERS FORM ===

    public function handle_authenticate() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_authenticate_action', 'bihrwi_authenticate_nonce' );

        $username   = isset( $_POST['bihrwi_username'] ) ? sanitize_text_field( wp_unslash( $_POST['bihrwi_username'] ) ) : '';
        $password   = is_string( $_POST['bihrwi_password'] ?? null ) ? wp_unslash( $_POST['bihrwi_password'] ) : '';
        $openai_key = isset( $_POST['bihrwi_openai_key'] ) ? sanitize_text_field( wp_unslash( $_POST['bihrwi_openai_key'] ) ) : '';

        if ( ! empty( $openai_key ) ) {
            update_option( 'bihrwi_openai_key', bihrwi_encrypt_credential( $openai_key ) );
        }

        $redirect_dashboard = add_query_arg( array( 'page' => 'bihr-dashboard' ), admin_url( 'admin.php' ) );
        $redirect_auth      = add_query_arg( array( 'page' => 'bihr-auth' ), admin_url( 'admin.php' ) );
        $redirect_url       = $redirect_auth;

        $result = BihrWI_Connection::connect( $username, $password );
        if ( is_wp_error( $result ) ) {
            $redirect_url = add_query_arg( array(
                'bihrwi_auth_error' => 1,
                'bihrwi_msg' => rawurlencode( $result->get_error_message() ),
            ), $redirect_auth );
        } else {
            $redirect_url = add_query_arg( 'bihrwi_auth_success', 1, $redirect_dashboard );
        }

        // Test de la clé OpenAI si renseignée
        if ( ! empty( $openai_key ) ) {
            $ai_enrichment = new BihrWI_AI_Enrichment( $this->logger );
            $test_result = $this->test_openai_key( $openai_key );

            if ( $test_result === true ) {
                $this->logger->log( 'OpenAI: clé API valide et opérationnelle' );
                $redirect_url = add_query_arg( array( 'bihrwi_openai_success' => 1 ), $redirect_url );
            } else {
                $this->logger->log( 'OpenAI: erreur de validation - ' . $test_result );
                $redirect_url = add_query_arg(
                    array(
                        'bihrwi_openai_error' => 1,
                        'bihrwi_openai_msg'   => urlencode( $test_result ),
                    ),
                    $redirect_url
                );
            }
        }

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Test la validité de la clé OpenAI
     * @return bool|string true si valide, message d'erreur sinon
     */
    protected function test_openai_key( $api_key ) {
        $endpoint = 'https://api.openai.com/v1/models';

        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'timeout' => 10,
        );

        $args['redirection'] = 0;
        $response = wp_remote_get( $endpoint, $args );

        if ( is_wp_error( $response ) ) {
            return 'Erreur de connexion : ' . $response->get_error_message();
        }

        $status_code = wp_remote_retrieve_response_code( $response );

        if ( $status_code === 200 ) {
            return true;
        } elseif ( $status_code === 401 ) {
            return 'Clé API invalide ou expirée';
        } elseif ( $status_code === 429 ) {
            return 'Quota dépassé sur votre compte OpenAI';
        } else {
            $body = wp_remote_retrieve_body( $response );
            return 'Erreur HTTP ' . $status_code . ' : ' . substr( $body, 0, 100 );
        }
    }

    public function handle_clear_logs() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_clear_logs_action', 'bihrwi_clear_logs_nonce' );

        $this->logger->clear_logs();

        $redirect_url = add_query_arg(
            array(
                'page'            => 'bihr-logs',
                'bihrwi_cleared'  => 1,
            ),
            admin_url( 'admin.php' )
        );

        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Force l’exécution de WP‑Cron (utile si l’hébergeur bloque les requêtes loopback)
     */
    public function handle_spawn_cron() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Permission denied.' );
        }

        check_admin_referer( 'bihrwi_spawn_cron_action', 'bihrwi_spawn_cron_nonce' );

        $this->logger->log( '[DEBUG] handle_spawn_cron: démarrage...' );

        // Tenter d'exécuter directement les tâches "due"
        $crons = _get_cron_array();
        $now = current_time( 'timestamp' ); // Heure locale du site (UTC+1 pour vous)
        $executed = 0;

        $this->logger->log( '[DEBUG] Heure actuelle (locale): ' . $now . ' (' . wp_date( 'Y-m-d H:i:s', $now ) . ')' );
        $this->logger->log( '[DEBUG] Total d\'événements cron trouvés: ' . count( $crons ?? array() ) );

        if ( $crons ) {
            foreach ( $crons as $timestamp => $cron ) {
                $this->logger->log( '[DEBUG] Événement planifié à ' . $timestamp . ' (' . wp_date( 'Y-m-d H:i:s', $timestamp ) . ') — hooks: ' . implode( ', ', array_keys( $cron ) ) );

                // Inclure les événements passés ET ceux dans les 60 prochaines secondes (marge de sécurité)
                if ( $timestamp <= ( $now + 60 ) ) {
                    foreach ( $cron as $hook => $details ) {
                        if ( strpos( $hook, 'bihrwi' ) !== false ) {
                            $this->logger->log( "[DEBUG] ✓ Exécution directe de: {$hook}" );
                            do_action( $hook );
                            $executed++;
                        }
                    }
                }
            }
        } else {
            $this->logger->log( '[DEBUG] Aucun événement cron trouvé!' );
        }

        $this->logger->log( "[DEBUG] {$executed} événement(s) BIHR exécuté(s) directement" );

        $ok = false;
        if ( function_exists( 'spawn_cron' ) ) {
            // Déclenche le cron en tâche de fond
            spawn_cron();
            $ok = true;
        } else {
            $resp = wp_remote_post( site_url( 'wp-cron.php' ), array( 'timeout' => 3, 'blocking' => false ) );
            $ok = ! is_wp_error( $resp );
        }

        if ( $ok ) {
            $this->logger->log( 'WP‑Cron forcé manuellement (spawn_cron).' );
        } else {
            $this->logger->log( 'WP‑Cron: échec du déclenchement manuel.' );
        }

        $redirect_url = add_query_arg( array( 'page' => 'bihr-logs', 'bihrwi_cron_spawned' => $ok ? 1 : 0, 'executed' => $executed ), admin_url( 'admin.php' ) );
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Endpoint AJAX pour tester la clé OpenAI sans sauvegarder
     */
    public function ajax_test_openai_key() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée.' ) );
        }

        $api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

        if ( empty( $api_key ) ) {
            wp_send_json_error( array( 'message' => 'Veuillez saisir une clé API.' ) );
        }

        $test_result = $this->test_openai_key( $api_key );

        if ( $test_result === true ) {
            wp_send_json_success( array( 'message' => '✓ Clé OpenAI valide et opérationnelle !' ) );
        } else {
            wp_send_json_error( array( 'message' => '✗ ' . $test_result ) );
        }
    }
}
