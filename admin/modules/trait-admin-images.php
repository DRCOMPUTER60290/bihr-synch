<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Images {
    /**
     * AJAX : télécharge un lot d'images en attente (_bihr_pending_image_url).
     * Appelé en boucle par le JS jusqu'à ce que remaining == 0.
     */
    public function ajax_download_pending_images() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        wp_send_json_success( BihrWI_Image_Queue::run() );
    }

    public function ajax_count_pending_images() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        global $wpdb;
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url'"
        );

        wp_send_json_success( array( 'count' => $count ) );
    }

    /**
     * Démarre le téléchargement des images en arrière-plan (WP-Cron).
     */
    public function ajax_start_image_download_bg() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        wp_send_json_success( BihrWI_Image_Queue::run( true ) );
    }

    /**
     * Arrête le téléchargement en arrière-plan (cron + flag stop pour l'AJAX loop).
     */
    public function ajax_stop_image_download_bg() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        BihrWI_Image_Queue::stop();
        wp_send_json_success();
    }

    /**
     * Retourne l'état du téléchargement d'images en arrière-plan.
     */
    public function ajax_image_download_status() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        wp_send_json_success( BihrWI_Image_Queue::status() );
    }
}
