<?php
defined( 'ABSPATH' ) || exit;

/** File commune au navigateur et au planificateur WordPress. */
class BihrWI_Image_Queue {
    const STATE = 'bihrwi_image_dl_state';
    const STOP  = 'bihrwi_image_dl_stopped';
    const LOCK  = 'bihrwi_image_dl_lock';
    const HOOK  = 'bihrwi_mass_image_event';

    private static function state() {
        return get_option( self::STATE, array(
            'cursor' => 0,
            'done'   => 0,
            'failed' => 0,
            'active' => (bool) get_option( 'bihrwi_image_dl_total' ),
        ) );
    }

    public static function status() {
        global $wpdb;
        $state = self::state();
        $remaining = $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_bihr_pending_image_url'"
        );
        if ( null === $remaining ) {
            throw new RuntimeException( 'Comptage des images impossible.' );
        }
        // Un import peut alimenter la file pendant le téléchargement.
        return array(
            'remaining' => (int) $remaining,
            'done'      => $state['done'],
            'total'     => $state['done'] + (int) $remaining,
            'failed'    => min( $state['failed'], (int) $remaining ),
            'started'   => $state['active'],
            'stopped'   => (bool) get_option( self::STOP ),
        );
    }

    public static function stop() {
        update_option( self::STOP, 1, false );
        wp_clear_scheduled_hook( self::HOOK );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK, array(), 'bihr-synch' );
        }
    }

    public static function schedule() {
        if ( ! get_option( self::STOP ) && ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_single_event( time() + 10, self::HOOK );
        }
    }

    public static function cron() {
        if ( ! get_option( self::STOP ) ) {
            self::run( false, true );
        }
    }

    public static function run( $start = false, $background = false ) {
        global $wpdb;
        // La clé unique de wp_options arbitre entre cron et onglets. Un processus
        // interrompu laisse un verrou récupérable après trois minutes.
        $token = time() . ':' . wp_generate_uuid4();
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
            self::LOCK, (string) ( time() - 180 )
        ) );
        $locked = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::LOCK, $token
        ) );
        if ( false === $locked ) {
            throw new RuntimeException( 'Verrouillage des images impossible.' );
        }
        if ( ! $locked ) {
            self::schedule();
            return array( 'busy' => true ) + self::status();
        }
        try {
            $state = self::state();
            if ( $start ) {
                delete_option( self::STOP );
            } elseif ( get_option( self::STOP ) || ( ! $background && ! $state['active'] ) ) {
                return self::status();
            }
            if ( ! $state['active'] ) {
                $state = array( 'cursor' => 0, 'done' => 0, 'failed' => 0, 'active' => true );
            }
            delete_option( 'bihrwi_image_dl_total' );
            update_option( self::STATE, $state, false );
            self::schedule();
            if ( ! $start ) {
                self::batch( $state, $background );
            }
            $status = self::status();
            if ( ! $status['remaining'] || ! $state['active'] ) {
                $state['active'] = false;
                update_option( self::STATE, $state, false );
                $status['started'] = false;
                wp_clear_scheduled_hook( self::HOOK );
            }
            return $status;
        } finally {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                self::LOCK, $token
            ) );
        }
    }

    private static function batch( &$state, $background ) {
        global $wpdb;
        // Avancer même en cas d'échec. Les lignes en erreur restent pour la prochaine passe.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT meta_id, post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_bihr_pending_image_url' AND meta_id > %d
             ORDER BY meta_id LIMIT %d",
            $state['cursor'], $background ? 25 : 8
        ) );
        if ( $wpdb->last_error ) {
            throw new RuntimeException( 'Lecture de la file impossible.' );
        }
        if ( ! $rows ) {
            $state['active'] = false;
            update_option( self::STATE, $state, false );
            return;
        }
        $sync = new BihrWI_Product_Sync( new BihrWI_Logger() );
        $deadline = microtime( true ) + ( $background ? 15 : 3 );
        foreach ( $rows as $row ) {
            if ( get_option( self::STOP ) ) {
                break;
            }
            if ( $sync->process_pending_image( (int) $row->post_id ) ) {
                ++$state['done'];
            } else {
                ++$state['failed'];
            }
            $state['cursor'] = (int) $row->meta_id;
            update_option( self::STATE, $state, false );
            if ( microtime( true ) >= $deadline ) {
                break;
            }
        }
    }
}
