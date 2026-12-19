<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Orders {
    /**
     * Récupère les données détaillées d'une commande via BIHR (GET /api/v2.1/Order/Data)
     * en utilisant le TicketId stocké dans les métadonnées WooCommerce.
     */
    public function ajax_get_order_data() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission refusée.', 'bihr-synch' ) ) );
        }

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $force    = ! empty( sanitize_text_field( wp_unslash( $_POST['force'] ?? '' ) ) );

        if ( ! $order_id ) {
            wp_send_json_error( array( 'message' => __( 'Paramètre order_id manquant.', 'bihr-synch' ) ) );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( array( 'message' => __( 'Commande introuvable.', 'bihr-synch' ) ) );
        }

        $bihr_ticket_id = get_post_meta( $order_id, '_bihr_api_ticket_id', true );
        if ( empty( $bihr_ticket_id ) ) {
            wp_send_json_error( array( 'message' => 'BIHR TicketId manquant pour cette commande.' ) );
        }

        // NB: Le Swagger BIHR indique que /Order/Data attend `orderId` = order generation ticket ID.
        // On utilise donc directement le TicketId BIHR stocké sur la commande.

        // Cache simple via post_meta pour éviter de frapper l’API inutilement.
        $cached_json = get_post_meta( $order_id, '_bihr_order_data_json', true );
        $cached_at   = get_post_meta( $order_id, '_bihr_order_data_fetched_at', true );
        if ( ! $force && ! empty( $cached_json ) ) {
            $decoded = json_decode( $cached_json, true );
            if ( json_last_error() === JSON_ERROR_NONE ) {
                wp_send_json_success(
                    array(
                        'ticket_id'  => $bihr_ticket_id,
                        'fetched_at' => $cached_at,
                        'data'       => $decoded,
                        'cached'     => true,
                    )
                );
            }
        }

        $this->logger->log( "AJAX: Order/Data pour commande WC #{$order_id} (TicketId={$bihr_ticket_id})" );
        $data = $this->api_client->get_order_data( $bihr_ticket_id );

        if ( ! $data ) {
            wp_send_json_error( array( 'message' => 'Impossible de récupérer Order/Data côté BIHR (voir logs).', ) );
        }

        update_post_meta( $order_id, '_bihr_order_data_json', wp_json_encode( $data ) );
        update_post_meta( $order_id, '_bihr_order_data_fetched_at', current_time( 'mysql' ) );

        wp_send_json_success(
            array(
                'ticket_id'  => $bihr_ticket_id,
                'fetched_at' => current_time( 'mysql' ),
                'data'       => $data,
                'cached'     => false,
            )
        );
    }

    public function render_orders_settings_page() {
        // Gestion de la sauvegarde des paramètres
        if ( isset( $_POST['bihrwi_save_order_settings'] ) ) {
            check_admin_referer( 'bihrwi_order_settings_action', 'bihrwi_order_settings_nonce' );

            update_option( 'bihrwi_auto_sync_orders', isset( $_POST['bihrwi_auto_sync_orders'] ) ? 1 : 0 );
            update_option( 'bihrwi_auto_checkout', isset( $_POST['bihrwi_auto_checkout'] ) ? 1 : 0 );
            update_option( 'bihrwi_weekly_free_shipping', isset( $_POST['bihrwi_weekly_free_shipping'] ) ? 1 : 0 );
            update_option( 'bihrwi_delivery_mode', sanitize_text_field( $_POST['bihrwi_delivery_mode'] ?? 'Default' ) );

            $success_message = 'Paramètres de commandes sauvegardés avec succès.';
        }

        // Récupération des options
        $auto_sync_orders      = get_option( 'bihrwi_auto_sync_orders', 1 );
        $auto_checkout         = get_option( 'bihrwi_auto_checkout', 1 );
        $weekly_free_shipping  = get_option( 'bihrwi_weekly_free_shipping', 1 );
        $delivery_mode         = get_option( 'bihrwi_delivery_mode', 'Default' );

        include BIHRWI_PLUGIN_DIR . 'admin/views/orders-settings-page.php';
    }
}
