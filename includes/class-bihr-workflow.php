<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Workflow {
    const KEY = 'bihrwi_workflow';
    const HISTORY = 'bihrwi_workflow_history';
    const HOOK = 'bihrwi_workflow_tick';
    const STAGES = array(
        'request' => 'Connexion et demande du catalogue',
        'wait' => 'Préparation chez BIHR',
        'download' => 'Téléchargement et extraction',
        'catalog' => 'Catalogue, prix et stocks',
        'images' => 'Images en attente',
        'ai' => 'Descriptions IA',
        'done' => 'Terminé',
    );

    public static function register() {
        add_action( self::HOOK, array( self::class, 'tick' ), 10, 0 );
        add_action( 'wp_ajax_bihrwi_workflow', array( self::class, 'ajax' ) );
    }

    public static function ajax() {
        check_ajax_referer( self::KEY );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Accès refusé.', 403 );
        }
        $cmd = sanitize_key( $_POST['cmd'] ?? '' );
        if ( 'status' !== $cmd ) {
            $result = self::tick( $cmd, ! empty( $_POST['create'] ), ! empty( $_POST['ai'] ) );
            if ( false === $result && 'tick' !== $cmd ) {
                wp_send_json_error( 'Lot en cours.', 409 );
            }
        }
        wp_send_json_success( self::status() );
    }

    public static function status() {
        $job = get_option( self::KEY, array() );
        if ( ! $job ) {
            return array( 'state' => 'idle', 'label' => 'Prêt', 'percent' => 0 );
        }
        $job['label'] = self::STAGES[ $job['stage'] ];
        $job['percent'] = (int) min( 100, max( 0, $job['percent'] ) );
        unset( $job['pending'], $job['files'], $job['ticket'], $job['download'], $job['id'] );
        return $job;
    }

    private static function directory( $job ) {
        return WP_CONTENT_DIR . '/uploads/bihr-run-' . $job['id'] . '/';
    }

    private static function cleanup( $job ) {
        $dir = self::directory( $job );
        if ( is_dir( $dir ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            $fs = new WP_Filesystem_Direct( null );
            $fs->delete( $dir, true );
        }
    }

    public static function tick( $cmd = 'tick', $create = false, $ai = false ) {
        $key = 'bihrwi_lock_workflow';
        $token = BihrWI_Tasks::acquire( $key );
        if ( ! $token ) {
            BihrWI_Tasks::later( self::HOOK );
            return false;
        }
        try {
            $job = get_option( self::KEY, array() );
            $state = $job['state'] ?? 'idle';
            if ( 'start' === $cmd && ! in_array( $state, array( 'running', 'paused' ), true ) ) {
                if ( $job ) {
                    self::cleanup( $job );
                }
                $job = array(
                    'id' => wp_generate_uuid4(), 'stage' => 'request', 'state' => 'running',
                    'create' => $create, 'ai' => $create && $ai && ( new BihrWI_AI_Enrichment() )->is_enabled(),
                    'started' => time(), 'percent' => 0, 'offset' => 0, 'bytes' => 0, 'limit' => 20,
                    'read' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'errors' => 0,
                    'skipped' => 0, 'incomplete' => 0, 'queued' => 0, 'processed' => 0, 'images' => 0,
                    'error' => '', 'polls' => 0, 'elapsed' => 0,
                );
            } elseif ( 'pause' === $cmd && 'running' === $state ) {
                $job['state'] = 'paused';
            } elseif ( 'resume' === $cmd && in_array( $state, array( 'paused', 'failed' ), true ) ) {
                $job['state'] = 'running';
                $job['polls'] = 0;
                $job['error'] = '';
            } elseif ( 'stop' === $cmd && in_array( $state, array( 'running', 'paused', 'failed' ), true ) ) {
                $job['state'] = 'stopped';
            } elseif ( 'tick' === $cmd && 'running' === $state ) {
                BihrWI_Tasks::later( self::HOOK, 5 );
                $next = $job;
                try {
                    self::advance( $next );
                    $job = $next;
                } catch ( Throwable $e ) {
                    $job['state'] = 'failed';
                    $job['error'] = $e->getMessage();
                    ( new BihrWI_Logger() )->error( 'Synchronisation — ' . $job['error'] );
                }
            } else {
                return;
            }
            if ( 'running' === $job['state'] ) {
                BihrWI_Tasks::later( self::HOOK, 5 );
            } else {
                wp_clear_scheduled_hook( self::HOOK );
            }
            if ( in_array( $job['state'], array( 'done', 'stopped' ), true ) ) {
                if ( 'images' === $job['stage'] && ! empty( $job['image_started'] ) ) {
                    BihrWI_Image_Queue::stop();
                }
                self::cleanup( $job );
                $history = get_option( self::HISTORY, array() );
                array_unshift( $history, array_intersect_key( $job, array_flip( array(
                    'started', 'state', 'created', 'updated', 'unchanged', 'images', 'errors',
                ) ) ) );
                update_option( self::HISTORY, array_slice( $history, 0, 10 ), false );
            }
            update_option( self::KEY, $job, false );
        } finally {
            BihrWI_Tasks::release( $key, $token );
        }
    }

    private static function advance( &$j ) {
        $logger = new BihrWI_Logger();
        $api = new BihrWI_API_Client( $logger );
        $sync = new BihrWI_Product_Sync( $logger );
        switch ( $j['stage'] ) {
            case 'request':
                $j['ticket'] = $api->start_catalog_generation( 'Extended' );
                $j['stage'] = 'wait';
                $j['percent'] = 3;
                break;
            case 'wait':
                $response = $api->get_catalog_status( $j['ticket'] );
                $status = strtoupper( $response['status'] ?? '' );
                if ( 'DONE' === $status && ! empty( $response['downloadId'] ) ) {
                    $j['download'] = $response['downloadId'];
                    $j['stage'] = 'download';
                    $j['percent'] = 6;
                } elseif ( ++$j['polls'] >= 180 || in_array( $status, array( 'DONE', 'ERROR', 'FAILED' ), true ) ) {
                    throw new RuntimeException( 'Impossible de récupérer le catalogue Extended.' );
                }
                break;
            case 'download':
                $sync->open_archive( $api->download_catalog_file( $j['download'], 'extended' ), self::directory( $j ), $j );
                $j['stage'] = 'catalog';
                $j['percent'] = 10;
                break;
            case 'catalog':
                $locks = array();
                try {
                    foreach ( array( 'bihrwi_lock_products', 'bihrwi_lock_stock', 'bihrwi_lock_prices' ) as $key ) {
                        $token = BihrWI_Tasks::acquire( $key );
                        if ( ! $token ) {
                            return;
                        }
                        $locks[ $key ] = $token;
                    }
                    $start = microtime( true );
                    $sync->delta_batch( $j );
                    $j['elapsed'] += microtime( true ) - $start;
                    $ratio = min( 1, $j['bytes'] / $j['size'] );
                    $j['percent'] = 10 + 60 * $ratio;
                    $j['eta'] = $ratio ? ceil( $j['elapsed'] * ( 1 - $ratio ) / $ratio ) : null;
                    if ( ! $j['files'] && empty( $j['pending'] ) ) {
                        if ( ! $j['read'] ) {
                            throw new RuntimeException( 'Aucune référence lisible.' );
                        }
                        $j['stage'] = 'images';
                        unset( $j['eta'] );
                    }
                } finally {
                    foreach ( $locks as $key => $token ) {
                        BihrWI_Tasks::release( $key, $token );
                    }
                }
                break;
            case 'images':
                $s = BihrWI_Image_Queue::run( empty( $j['image_started'] ), true, true );
                if ( ! empty( $s['busy'] ) ) {
                    return;
                }
                $j['image_started'] = true;
                $j['images'] = $s['done'];
                $j['remaining'] = $s['remaining'];
                $j['percent'] = 70 + ( $j['queued'] ? 20 : 29 ) * $s['done'] / max( 1, $s['total'] );
                if ( $s['started'] && ! $s['stopped'] ) {
                    return;
                }
                if ( $s['remaining'] ) {
                    $j['errors'] += max( 1, $s['failed'] );
                    $j['error'] = $s['last_error'] ?: 'File d’images interrompue.';
                }
                if ( $j['queued'] ) {
                    $j['stage'] = 'ai';
                    return;
                }
                self::finish( $j );
                break;
            case 'ai':
                self::enrich( $j );
                break;
        }
    }

    private static function finish( &$j ) {
        $j['stage'] = $j['state'] = 'done';
        $j['percent'] = 100;
    }

    private static function enrich( &$j ) {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_bihr_ai_run' AND meta_value=%s LIMIT 1", $j['id']
        ) );
        if ( ! $id ) {
            self::finish( $j );
            return;
        }
        $product = wc_get_product( $id );
        $ai = new BihrWI_AI_Enrichment();
        $text = $product && $ai->is_enabled() ? $ai->generate_descriptions(
            $product->get_name(), wp_get_attachment_url( $product->get_image_id() ) ?: '',
            get_post_meta( $id, '_bihr_product_code', true )
        ) : false;
        if ( is_array( $text ) && ! empty( $text['long_description'] ) ) {
            $product->set_description( wp_kses_post( $text['long_description'] ) . "\n" . $product->get_description() );
            if ( ! empty( $text['short_description'] ) ) {
                $product->set_short_description( wp_kses_post( $text['short_description'] ) );
            }
            $product->save();
        } else {
            ++$j['errors'];
            $j['error'] = 'Échec de l’enrichissement IA du produit #' . $id;
        }
        delete_post_meta( $id, '_bihr_ai_run', $j['id'] );
        $j['percent'] = 90 + 9 * ++$j['processed'] / max( 1, $j['queued'] );
    }
}
