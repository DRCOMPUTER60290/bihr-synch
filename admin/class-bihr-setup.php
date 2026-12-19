<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Setup {
    const META = '_bihrwi_setup_step';
    const STEPS = array( 'check' => 'Boutique', 'connect' => 'Connexion', 'stock' => 'Stocks', 'review' => 'Vérification' );

    public static function register() {
        add_action( 'admin_menu', static function() {
            add_submenu_page( 'bihr-dashboard', 'Configuration BIHR', 'Assistant de configuration',
                'manage_options', 'bihr-setup', array( self::class, 'render' ) );
        }, 20 );
        add_action( 'admin_post_bihrwi_setup', array( self::class, 'submit' ) );
        add_action( 'admin_enqueue_scripts', static function( $hook ) {
            if ( false !== strpos( $hook, 'bihr-setup' ) ) {
                wp_enqueue_style( 'bihr-setup', BIHRWI_PLUGIN_URL . 'admin/css/setup.css', array(), BIHRWI_VERSION );
            }
        } );
    }

    public static function step() {
        $step = get_user_meta( get_current_user_id(), self::META, true );
        return isset( self::STEPS[ $step ] ) ? $step : 'check';
    }

    public static function checks() {
        $folder = WP_CONTENT_DIR . '/uploads/bihr-import';
        return array(
            'WooCommerce actif' => class_exists( 'WooCommerce' ),
            'Chiffrement OpenSSL disponible' => function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' ),
            'Dossier des catalogues accessible en écriture' => ( is_dir( $folder ) || wp_mkdir_p( $folder ) ) && is_writable( $folder ),
        );
    }

    public static function advance( $input ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'forbidden', 'Accès réservé aux administrateurs.' );
        }
        $step = self::step();
        if ( ( $input['step'] ?? '' ) !== $step ) {
            return new WP_Error( 'outdated', 'Cette étape a déjà changé. Rechargez la page.' );
        }
        $steps = array_keys( self::STEPS );
        $index = array_search( $step, $steps, true );
        if ( 'back' === ( $input['move'] ?? '' ) ) {
            update_user_meta( get_current_user_id(), self::META, $steps[ max( 0, $index - 1 ) ] );
            return true;
        }
        if ( in_array( false, self::checks(), true ) ) {
            return new WP_Error( 'requirements', 'Vérifiez WooCommerce, OpenSSL et les permissions du dossier des catalogues.' );
        }
        if ( 'connect' === $step ) {
            $result = BihrWI_Connection::connect(
                sanitize_text_field( $input['username'] ?? '' ),
                is_string( $input['password'] ?? null ) ? $input['password'] : ''
            );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }
        if ( 'stock' === $step ) {
            $mode = $input['mode'] ?? 'keep';
            if ( ! in_array( $mode, array( 'keep', 'manual', 'daily', 'weekly' ), true ) ) {
                return new WP_Error( 'mode', 'Choisissez une fréquence proposée.' );
            }
            if ( 'keep' !== $mode ) {
                $old = get_option( 'bihrwi_stock_sync_settings', array() );
                $manual = 'manual' === $mode;
                $result = BihrWI_Stock_Schedule::save(
                    ! $manual, $manual ? ( $old['frequency'] ?? 'daily' ) : $mode,
                    $manual ? ( $old['time'] ?? '02:00' ) : sanitize_text_field( $input['time'] ?? '' )
                );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
            }
        }
        if ( 'review' === $step && ( ! get_option( 'bihrwi_username' ) || ! get_option( 'bihrwi_password' ) ) ) {
            return new WP_Error( 'missing', 'Revenez à la connexion et vérifiez le compte BIHR.' );
        }
        update_user_meta( get_current_user_id(), self::META, $steps[ $index + 1 ] ?? 'done' );
        return true;
    }

    public static function submit() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Accès refusé.', '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'bihrwi_setup', 'bihrwi_nonce' );
        $result = self::advance( wp_unslash( $_POST ) );
        $page = 'bihr-setup';
        if ( is_wp_error( $result ) ) {
            set_transient( 'bihrwi_setup_error_' . get_current_user_id(), $result->get_error_message(), 60 );
        } elseif ( 'done' === get_user_meta( get_current_user_id(), self::META, true ) ) {
            $page = 'bihr-dashboard&bihr_setup_done=1';
        }
        wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
        exit;
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Accès refusé.', '', array( 'response' => 403 ) );
        }
        $step = self::step();
        $key = 'bihrwi_setup_error_' . get_current_user_id();
        $error = get_transient( $key );
        delete_transient( $key );
        $stock = get_option( 'bihrwi_stock_sync_settings', array() );
        $next = wp_next_scheduled( 'bihrwi_auto_stock_sync' );
        $schedule = empty( $stock['enabled'] ) ? 'Manuelle' : ( $next ? 'Prochain passage le ' . wp_date( 'd/m/Y à H:i', $next ) : 'Activée, prochain passage à vérifier' );
        include BIHRWI_PLUGIN_DIR . 'admin/views/setup.php';
    }
}
