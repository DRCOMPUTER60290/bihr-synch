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
            'last_error' => $state['last_error'] ?? '',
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
            BihrWI_Tasks::later( self::HOOK );
        }
    }

    public static function cron() {
        if ( ! get_option( self::STOP ) ) {
            self::run( false, true );
        }
    }

    public static function run( $start = false, $background = false, $managed = false ) {
        $locked = BihrWI_Tasks::acquire( self::LOCK, 180 );
        if ( ! $locked ) {
            if ( ! $managed ) { self::schedule(); }
            return array( 'busy' => true ) + self::status();
        }
        try {
            $state = self::state();
            if ( $start ) {
                delete_option( self::STOP );
            } elseif ( get_option( self::STOP ) || ( ! $background && ! $state['active'] ) ) {
                return self::status();
            }
            if ( ! $state['active'] || ( $start && ! $state['done'] && $state['failed'] >= 8 ) ) {
                $state = array( 'cursor' => 0, 'done' => 0, 'failed' => 0, 'active' => true );
            }
            delete_option( 'bihrwi_image_dl_total' );
            update_option( self::STATE, $state, false );
            if ( ! $managed ) { self::schedule(); }
            if ( ! $start ) {
                self::batch( $state, $background, $managed );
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
            BihrWI_Tasks::release( self::LOCK, $locked );
        }
    }

    private static function batch( &$state, $background, $managed ) {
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
        $sync = new BihrWI_Product_Images( new BihrWI_Logger() );
        $deadline = microtime( true ) + ( $background ? 15 : 3 );
        foreach ( $rows as $index => $row ) {
            if ( get_option( self::STOP ) ) {
                break;
            }
            if ( 0 === $index % 3 ) {
                $sync->prepare_images( wp_list_pluck( array_slice( $rows, $index, 3 ), 'post_id' ) );
            }
            if ( $managed && get_post_thumbnail_id( $row->post_id ) ) {
                // Une miniature ajoutée manuellement après la mise en file reste prioritaire.
                delete_post_meta( $row->post_id, '_bihr_pending_image_url' );
            } elseif ( $sync->process_pending_image( (int) $row->post_id ) ) {
                ++$state['done'];
            } else {
                ++$state['failed'];
                $state['last_error'] = 'Produit #' . $row->post_id . ' — ' . $sync->last_image_error();
                // Éviter de parcourir tout le catalogue si aucun téléchargement ne réussit.
                if ( ! $state['done'] && $state['failed'] >= 8 ) {
                    $state['active'] = false;
                    $state['last_error'] .= ' Arrêt automatique après 8 échecs sans succès.';
                }
            }
            $state['cursor'] = (int) $row->meta_id;
            update_option( self::STATE, $state, false );
            if ( ! $state['active'] || microtime( true ) >= $deadline ) {
                break;
            }
        }
    }
}
