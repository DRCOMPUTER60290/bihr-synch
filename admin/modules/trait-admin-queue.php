<?php
defined( 'ABSPATH' ) || exit;

trait BihrWI_Admin_Queue {
    public function ajax_stop_mass_import() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Permission denied.' ) );
        }

        BihrWI_Tasks::lock_import_request();
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';

        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$queue_table}'" ) === $queue_table ) {
            $wpdb->query( "TRUNCATE TABLE `{$queue_table}`" );
        }

        $crons = array( 'bihrwi_mass_import_event', 'bihrwi_mass_image_event' );
        foreach ( $crons as $hook ) {
            $timestamp = wp_next_scheduled( $hook );
            if ( $timestamp ) {
                wp_unschedule_event( $timestamp, $hook );
            }
        }

        delete_option( 'bihrwi_mass_import_stats' );

        wp_send_json_success( array( 'message' => 'Import arrêté.' ) );
    }

    public function ajax_kill_cli_import() {
        check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => 'Permission refusée.' ) );
        }
        $patterns = array( 'wp bihr import_products', 'wp bihr process_queue', 'wp bihr parallel_queue' );
        $current  = getmypid();
        $killed   = 0;
        $found    = array();
        foreach ( $patterns as $pattern ) {
            $raw = (string) shell_exec( 'pgrep -fa ' . escapeshellarg( $pattern ) . ' 2>/dev/null' );
            if ( empty( $raw ) ) continue;
            foreach ( explode( "\n", trim( $raw ) ) as $line ) {
                if ( empty( $line ) ) continue;
                $parts = explode( ' ', $line, 2 );
                $pid   = (int) $parts[0];
                if ( $pid <= 0 || $pid === $current ) continue;
                $found[] = $pid;
                if ( function_exists( 'posix_kill' ) ) {
                    posix_kill( $pid, 15 );
                    sleep( 2 );
                    if ( posix_kill( $pid, 0 ) ) posix_kill( $pid, 9 );
                } else {
                    shell_exec( 'kill -9 ' . (int) $pid );
                }
                $killed++;
            }
        }
        if ( $killed > 0 ) {
            wp_send_json_success( array(
                'message' => sprintf( '%d processus CLI arrêté(s). PIDs : %s', $killed, implode( ', ', $found ) ),
                'killed'  => $killed,
            ) );
        } else {
            wp_send_json_success( array( 'message' => 'Aucun processus CLI en cours.', 'killed' => 0 ) );
        }
    }

    /**
     * Handler du formulaire "Import massif en tâche de fond"
     *
     * Lance un job WP‑Cron qui va importer tous les produits correspondant aux
     * filtres actuels, par batch, sans rester sur la page admin.
     */
    public function handle_start_mass_import() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Permissions insuffisantes.', 'bihr-synch' ) );
        }

        check_admin_referer( 'bihrwi_start_mass_import_action', 'bihrwi_start_mass_import_nonce' );

        // Récupérer les filtres depuis le POST (mêmes noms que pour la page produits)
        $filter_search    = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $filter_stock     = isset( $_POST['stock_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['stock_filter'] ) ) : '';
        $filter_price_min = isset( $_POST['price_min'] ) ? sanitize_text_field( wp_unslash( $_POST['price_min'] ) ) : '';
        $filter_price_max = isset( $_POST['price_max'] ) ? sanitize_text_field( wp_unslash( $_POST['price_max'] ) ) : '';
        $filter_category  = isset( $_POST['category_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['category_filter'] ) ) : '';
        $filter_cat_l1    = isset( $_POST['cat_l1'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l1'] ) ) : '';
        $filter_cat_l2    = isset( $_POST['cat_l2'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l2'] ) ) : '';
        $filter_cat_l3    = isset( $_POST['cat_l3'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l3'] ) ) : '';
        $filter_cat_l2_not = isset( $_POST['cat_l2_not'] ) ? sanitize_text_field( wp_unslash( $_POST['cat_l2_not'] ) ) : '';

        // Récupérer tous les IDs non encore importés correspondant à ces filtres
        $ids = $this->product_sync->get_all_filtered_product_ids(
            $filter_search,
            $filter_stock,
            $filter_price_min,
            $filter_price_max,
            $filter_category,
            $filter_cat_l1,
            $filter_cat_l2,
            $filter_cat_l3,
            $filter_cat_l2_not,
            true
        );

        if ( empty( $ids ) ) {
            wp_safe_redirect(
                add_query_arg(
                    array(
                        'page'                  => 'bihr-products',
                        'mass_import_started'   => 0,
                        'mass_import_no_result' => 1,
                    ),
                    admin_url( 'admin.php' )
                )
            );
            exit;
        }

        BihrWI_Tasks::lock_import_request();
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';

        // Vider la queue précédente
        $wpdb->query( "TRUNCATE TABLE `{$queue_table}`" );

        // Insérer les IDs en bulk par lots de 500 pour ne pas dépasser les limites SQL
        foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '(%d, %s)' ) );
            $flat_values  = array();
            foreach ( $chunk as $id ) {
                $flat_values[] = $id;
                $flat_values[] = 'pending';
            }
            $sql = $wpdb->prepare(
                "INSERT INTO `{$queue_table}` (bihr_id, status) VALUES {$placeholders}",
                $flat_values
            );
            $wpdb->query( $sql );
        }

        // Stats légères (pas les 83 000 IDs) dans wp_options
        update_option( 'bihrwi_mass_import_stats', array(
            'total'      => count( $ids ),
            'started_at' => time(),
            'success'    => 0,
            'errors'     => 0,
        ) );

        // Planifier le premier batch produits
        BihrWI_Tasks::later( BihrWI_Tasks::IMPORT );
        // Planifier le cron image en parallèle (démarre 30s après)
        BihrWI_Image_Queue::schedule();

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'                => 'bihr-products',
                    'mass_import_started' => 1,
                ),
                admin_url( 'admin.php' )
            )
        );
        exit;
    }

    /**
     * AJAX : initialise la queue pour l'import navigateur, sans redirection.
     * Même logique que handle_start_mass_import() mais retourne JSON.
     */
    public function ajax_browser_start_import() {
        check_ajax_referer( 'bihrwi_browser_import_nonce', '_wpnonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé', 403 );
        }

        $filter_search     = isset( $_POST['search'] )          ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
        $filter_stock      = isset( $_POST['stock_filter'] )    ? sanitize_text_field( wp_unslash( $_POST['stock_filter'] ) ) : '';
        $filter_price_min  = isset( $_POST['price_min'] )       ? sanitize_text_field( wp_unslash( $_POST['price_min'] ) ) : '';
        $filter_price_max  = isset( $_POST['price_max'] )       ? sanitize_text_field( wp_unslash( $_POST['price_max'] ) ) : '';
        $filter_category   = isset( $_POST['category_filter'] ) ? sanitize_text_field( wp_unslash( $_POST['category_filter'] ) ) : '';
        $filter_cat_l1     = isset( $_POST['cat_l1'] )          ? sanitize_text_field( wp_unslash( $_POST['cat_l1'] ) ) : '';
        $filter_cat_l2     = isset( $_POST['cat_l2'] )          ? sanitize_text_field( wp_unslash( $_POST['cat_l2'] ) ) : '';
        $filter_cat_l3     = isset( $_POST['cat_l3'] )          ? sanitize_text_field( wp_unslash( $_POST['cat_l3'] ) ) : '';
        $filter_cat_l2_not = isset( $_POST['cat_l2_not'] )      ? sanitize_text_field( wp_unslash( $_POST['cat_l2_not'] ) ) : '';

        $ids = $this->product_sync->get_all_filtered_product_ids(
            $filter_search, $filter_stock, $filter_price_min, $filter_price_max,
            $filter_category, $filter_cat_l1, $filter_cat_l2, $filter_cat_l3, $filter_cat_l2_not,
            true
        );

        if ( empty( $ids ) ) {
            wp_send_json_error( 'Aucun produit ne correspond aux filtres sélectionnés.' );
            return;
        }

        BihrWI_Tasks::lock_import_request();
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';
        wp_clear_scheduled_hook( BihrWI_Tasks::IMPORT );
        $wpdb->query( "TRUNCATE TABLE `{$queue_table}`" );

        foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '(%d, %s)' ) );
            $flat_values  = array();
            foreach ( $chunk as $id ) {
                $flat_values[] = $id;
                $flat_values[] = 'pending';
            }
            $wpdb->query( $wpdb->prepare(
                "INSERT INTO `{$queue_table}` (bihr_id, status) VALUES {$placeholders}",
                $flat_values
            ) );
        }

        update_option( 'bihrwi_mass_import_stats', array(
            'total'      => count( $ids ),
            'mode'       => 'browser',
            'started_at' => time(),
            'success'    => 0,
            'errors'     => 0,
        ) );

        wp_send_json_success( array(
            'total'   => count( $ids ),
            'message' => sprintf( '%d produits ajoutés à la file d\'attente.', count( $ids ) ),
        ) );
    }

    /**
     * AJAX : retourne l'état courant de la file d'import (pending, total).
     * Utilisé au chargement de la page pour détecter un import interrompu.
     */
    public function ajax_browser_queue_status() {
        check_ajax_referer( 'bihrwi_browser_import_nonce', '_wpnonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé', 403 );
        }
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';
        $pending     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$queue_table}` WHERE status = %s", 'pending' ) );
        $total       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$queue_table}`" );
        $stats       = get_option( 'bihrwi_mass_import_stats', array() );
        wp_send_json_success( array(
            'pending'   => $pending,
            'total'     => $total,
            'stats'     => $stats,
            'has_queue' => $pending > 0,
        ) );
    }

    /**
     * AJAX : vide la file d'import (annulation d'un import interrompu).
     */
    public function ajax_browser_clear_queue() {
        check_ajax_referer( 'bihrwi_browser_import_nonce', '_wpnonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé', 403 );
        }
        BihrWI_Tasks::lock_import_request();
        global $wpdb;
        $queue_table = $wpdb->prefix . 'bihr_import_queue';
        wp_clear_scheduled_hook( BihrWI_Tasks::IMPORT );
        $wpdb->query( "TRUNCATE TABLE `{$queue_table}`" );
        delete_option( 'bihrwi_mass_import_stats' );
        wp_send_json_success( array( 'message' => 'File d\'import vidée.' ) );
    }

    /**
     * AJAX : supprime les doublons de wp_bihr_products, conserve MAX(id) par product_code.
     */
    public function ajax_deduplicate_products() {
        check_ajax_referer( 'bihrwi_deduplicate_nonce', '_wpnonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé', 403 );
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'bihr_products' );

        // Compter les doublons avant suppression
        $total_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
        $unique_skus  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT product_code) FROM `{$table}`" );
        $duplicates   = $total_before - $unique_skus;

        if ( $duplicates <= 0 ) {
            wp_send_json_success( array(
                'deleted'  => 0,
                'total'    => $total_before,
                'message'  => 'Aucun doublon trouvé.',
            ) );
        }

        // Supprime toutes les lignes sauf MAX(id) par product_code
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is esc_sql'd, no user input
        $wpdb->query(
            "DELETE FROM `{$table}`
             WHERE id NOT IN (
                 SELECT max_id FROM (
                     SELECT MAX(id) AS max_id FROM `{$table}` GROUP BY product_code
                 ) AS keep
             )"
        );

        $deleted = $wpdb->rows_affected;

        wp_send_json_success( array(
            'deleted'  => $deleted,
            'total'    => $total_before - $deleted,
            'message'  => $deleted . ' doublon(s) supprimé(s). ' . ( $total_before - $deleted ) . ' produits uniques conservés.',
        ) );
    }
}
