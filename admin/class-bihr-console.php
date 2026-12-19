<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Console {
    const PAGES = array(
        'bihr-dashboard' => 'Tableau de bord',
        'bihr-catalogue' => 'Catalogue',
        'bihr-sync' => 'Synchronisations',
        'bihr-orders' => 'Commandes',
        'bihr-settings' => 'Paramètres',
    );
    public static function register() {
        add_action( 'admin_menu', array( self::class, 'menus' ), 999 );
        add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
        add_action( 'admin_head', static function() {
            echo '<style>#adminmenu .bihr-secondary{display:none}</style>';
        } );
        add_action( 'admin_post_bihrwi_expert', static function() {
            check_admin_referer( 'bihrwi_expert' );
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                wp_die( 'Accès refusé.' );
            }
            update_user_meta( get_current_user_id(), '_bihr_beginner_mode', isset( $_POST['expert'] ) ? '0' : '1' );
            wp_safe_redirect( admin_url( 'admin.php?page=bihr-settings' ) );
            exit;
        } );
    }
    public static function menus() {
        global $submenu;
        foreach ( self::PAGES as $slug => $label ) {
            if ( ! in_array( $slug, array( 'bihr-dashboard', 'bihr-orders' ), true ) ) {
                add_submenu_page( 'bihr-dashboard', $label, $label, 'manage_woocommerce', $slug, array( self::class, 'render' ) );
            }
        }
        if ( empty( $submenu['bihr-dashboard'] ) ) {
            return;
        }
        $main = $extra = array();
        foreach ( $submenu['bihr-dashboard'] as $entry ) {
            if ( isset( self::PAGES[ $entry[2] ] ) ) {
                $entry[0] = self::PAGES[ $entry[2] ];
                $main[ $entry[2] ] = $entry;
            } else {
                if ( ! self::expert() && 0 === strpos( $entry[2], 'bihr-' ) ) {
                    $entry[4] = trim( ( $entry[4] ?? '' ) . ' bihr-secondary' );
                }
                $extra[] = $entry;
            }
        }
        $submenu['bihr-dashboard'] = array_merge( array_values( array_replace( array_intersect_key( self::PAGES, $main ), $main ) ), $extra );
    }
    private static function expert() {
        return '0' === get_user_meta( get_current_user_id(), '_bihr_beginner_mode', true );
    }
    public static function assets() {
        if ( isset( self::PAGES[ sanitize_key( $_GET['page'] ?? '' ) ] ) ) {
            wp_enqueue_style( 'bihr-console', BIHRWI_PLUGIN_URL . 'admin/css/console.css', array(), BIHRWI_VERSION );
            wp_enqueue_script( 'bihr-console', BIHRWI_PLUGIN_URL . 'admin/js/console.js', array(), BIHRWI_VERSION, true );
        }
    }
    public static function render() {
        global $wpdb, $submenu;
        $page = sanitize_key( $_GET['page'] ?? '' );
        if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( self::PAGES[ $page ] ) ) {
            return;
        }
        include __DIR__ . '/views/console.php';
    }
}
