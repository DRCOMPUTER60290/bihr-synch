<?php
defined( 'ABSPATH' ) || exit;

/** Coordination commune aux requêtes admin, à WP-Cron et à Action Scheduler. */
final class BihrWI_Tasks {
    const IMPORT = 'bihrwi_mass_import_event';
    const STOCK = 'bihrwi_continue_stock';
    const STATE = 'bihrwi_stock_job';

    public static function register() {
        foreach ( array(
            self::IMPORT => array( self::class, 'products' ),
            self::STOCK => array( self::class, 'stock' ),
            'bihrwi_auto_stock_sync' => static function() {
                if ( ! empty( get_option( 'bihrwi_stock_sync_settings', array() )['enabled'] ) ) {
                    self::stock( true );
                }
            },
            'bihrwi_auto_prices_generation' => static function() {
                self::exclusive( 'prices', static function() {
                    ( new BihrWI_Admin( true ) )->run_auto_prices_generation();
                } );
            },
            BihrWI_Image_Queue::HOOK => array( 'BihrWI_Image_Queue', 'cron' ),
        ) as $hook => $worker ) {
            add_action( $hook, static function() use ( $worker, $hook ) {
                try {
                    $worker();
                } catch ( Throwable $error ) {
                    ( new BihrWI_Logger() )->error( $hook . ' — ' . $error->getMessage() );
                    update_option( 'bihrwi_task_error', array( 'hook' => $hook, 'time' => time() ), false );
                }
            }, 10, 0 );
        }
        add_action( 'wp_ajax_bihrwi_tasks', function() {
            check_ajax_referer( 'bihrwi_ajax_nonce', 'nonce' );
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( array( 'message' => 'Accès refusé.' ), 403 );
            }
            try {
                $snapshot = self::snapshot();
            } catch ( Throwable $error ) {
                wp_send_json_error( array( 'message' => 'Suivi temporairement indisponible.' ), 503 );
            }
            wp_send_json_success( $snapshot );
        } );
    }

    // Le propriétaire seul peut libérer son verrou, y compris après expiration.
    public static function acquire( $key, $seconds = 420 ) {
        global $wpdb;
        $token = time() . ':' . wp_generate_uuid4();
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
            $key, (string) ( time() - $seconds )
        ) );
        $locked = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $key, $token
        ) );
        if ( false === $locked ) {
            throw new RuntimeException( 'Verrouillage BIHR impossible.' );
        }
        return $locked ? $token : false;
    }

    public static function release( $key, $token ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            $key, $token
        ) );
    }

    private static function exclusive( $task, $callback ) {
        $key = 'bihrwi_lock_' . $task;
        $token = self::acquire( $key );
        if ( ! $token ) {
            return false;
        }
        try {
            return $callback();
        } finally {
            self::release( $key, $token );
        }
    }

    public static function lock_import_request() {
        $key = 'bihrwi_lock_products';
        $token = self::acquire( $key );
        if ( ! $token ) {
            if ( wp_doing_ajax() ) {
                wp_send_json_error( 'Lot en cours, réessayez dans quelques instants.', 409 );
            }
            wp_die( 'Un lot est déjà en cours. Réessayez dans quelques instants.' );
        }
        // wp_send_json et les redirections interrompent le traitement par exit.
        register_shutdown_function( array( self::class, 'release' ), $key, $token );
    }

    public static function later( $hook, $delay = 10 ) {
        if ( ! wp_next_scheduled( $hook ) && ! wp_schedule_single_event( time() + $delay, $hook )
            && ! wp_next_scheduled( $hook ) ) {
            ( new BihrWI_Logger() )->error( 'Planification impossible — ' . $hook );
            update_option( 'bihrwi_task_error', array( 'hook' => $hook, 'time' => time() ), false );
            return false;
        }
    }

    public static function products() {
        $stats = get_option( 'bihrwi_mass_import_stats' );
        if ( ! $stats || 'browser' === ( $stats['mode'] ?? '' ) ) {
            return;
        }
        self::later( self::IMPORT, 450 );
        self::exclusive( 'products', function() {
            global $wpdb;
            ( new BihrWI_Admin( true ) )->run_mass_import_batch();
            $more = $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}bihr_import_queue WHERE status='pending' LIMIT 1" );
            if ( ! $wpdb->last_error ) {
                wp_clear_scheduled_hook( self::IMPORT );
                if ( $more ) {
                    self::later( self::IMPORT );
                }
            }
        } );
    }

    private static function stock_sql() {
        global $wpdb;
        return " FROM {$wpdb->posts} p WHERE p.post_type='product' AND p.post_status='publish'
            AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID
                AND m.meta_key='_bihr_product_code' AND m.meta_value <> '')";
    }

    public static function stock( $start = false ) {
        return self::exclusive( 'stock', function() use ( $start ) {
            global $wpdb;
            $job = get_option( self::STATE, array() );
            $sql = self::stock_sql();
            if ( empty( $job['active'] ) ) {
                if ( ! $start ) {
                    return $job;
                }
                $range = $wpdb->get_row( 'SELECT COUNT(*) AS items, MAX(p.ID) AS last_id' . $sql );
                if ( ! $range ) {
                    throw new RuntimeException( 'Lecture des produits impossible.' );
                }
                $job = array(
                    'active' => true, 'total' => (int) $range->items, 'last' => (int) $range->last_id,
                    'cursor' => 0, 'success' => 0, 'failed' => 0, 'started' => time(),
                );
                update_option( self::STATE, $job, false );
            }
            self::later( self::STOCK, 450 );
            $ids = $wpdb->get_col( $wpdb->prepare(
                'SELECT p.ID' . $sql . ' AND p.ID > %d AND p.ID <= %d ORDER BY p.ID LIMIT 12',
                $job['cursor'], $job['last']
            ) );
            if ( $wpdb->last_error ) {
                throw new RuntimeException( 'Lecture du lot de stocks impossible.' );
            }
            $logger = new BihrWI_Logger();
            $api = new BihrWI_API_Client( $logger );
            $deadline = microtime( true ) + 12;
            foreach ( $ids as $id ) {
                $ok = false;
                try {
                    $product = wc_get_product( $id );
                    $code = get_post_meta( $id, '_bihr_product_code', true );
                    $result = $product && $code !== '' ? $api->get_real_time_stock( $code ) : false;
                    if ( isset( $result['stock_level'] ) ) {
                        $qty = $result['stock_level'];
                        $product->set_stock_quantity( $qty );
                        $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
                        $ok = (bool) $product->save();
                    }
                } catch ( Throwable $error ) {
                    $logger->error( 'Stock indisponible pour le produit #' . $id );
                }
                ++$job[ $ok ? 'success' : 'failed' ];
                $job['cursor'] = (int) $id;
                update_option( self::STATE, $job, false );
                if ( microtime( true ) >= $deadline ) {
                    break;
                }
                if ( $job['cursor'] < $job['last'] ) {
                    usleep( 1100000 );
                }
            }
            $job['active'] = ! empty( $ids ) && $job['cursor'] < $job['last'];
            $elapsed = time() - $job['started'];
            $job['duration'] = sprintf( '%02d:%02d:%02d', intdiv( $elapsed, 3600 ), intdiv( $elapsed % 3600, 60 ), $elapsed % 60 );
            if ( ! $job['active'] ) {
                $job['total'] = $job['success'] + $job['failed'];
                $job['timestamp'] = current_time( 'timestamp' );
                update_option( 'bihrwi_last_stock_sync_log', $job, false );
                $settings = get_option( 'bihrwi_stock_sync_settings', array() );
                $settings['last_sync'] = $job['timestamp'];
                update_option( 'bihrwi_stock_sync_settings', $settings );
            }
            update_option( self::STATE, $job, false );
            wp_clear_scheduled_hook( self::STOCK );
            if ( $job['active'] ) {
                self::later( self::STOCK, 2 );
            }
            return $job;
        } );
    }

    public static function snapshot() {
        global $wpdb;
        $counts = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}bihr_import_queue GROUP BY status", OBJECT_K );
        if ( $wpdb->last_error ) {
            throw new RuntimeException( 'File de produits indisponible.' );
        }
        $error = get_option( 'bihrwi_task_error', array() );
        $images = BihrWI_Image_Queue::status();
        return array(
            'products' => array(
                'total' => array_sum( wp_list_pluck( $counts, 'n' ) ),
                'success' => (int) ( $counts['done']->n ?? 0 ),
                'failed' => (int) ( $counts['error']->n ?? 0 ),
            ),
            'images' => $images,
            'stock' => get_option( self::STATE, get_option( 'bihrwi_last_stock_sync_log', array() ) ),
            'prices' => array(
                'active' => ! empty( get_option( 'bihrwi_prices_generation', array() )['ticket_id'] ),
                'last' => get_option( 'bihrwi_prices_last_run', '' ),
            ),
            'warning' => ! empty( $error['time'] ) && time() - $error['time'] < HOUR_IN_SECONDS,
            'cron' => ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON,
        );
    }
}
