<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Stock_Schedule {
    public static function save( $enabled, $frequency, $time ) {
        $hook = 'bihrwi_auto_stock_sync';
        if ( ! in_array( $frequency, array( 'daily', 'weekly', 'twicedaily', 'hourly' ), true )
            || ! preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time ) ) {
            return new WP_Error( 'schedule', 'Vérifiez la fréquence et l’heure de synchronisation.' );
        }
        $old = get_option( 'bihrwi_stock_sync_settings', array() );
        $settings = array_merge( $old, array(
            'enabled' => (bool) $enabled,
            'frequency' => $frequency,
            'time' => $time,
        ) );
        $previous = wp_next_scheduled( $hook );
        if ( $settings === $old && (bool) $previous === (bool) $enabled ) {
            return true;
        }
        $error = new WP_Error( 'cron', 'WordPress ne peut pas modifier la planification des stocks.' );
        if ( false === wp_clear_scheduled_hook( $hook ) ) {
            return $error;
        }
        if ( $enabled && ! wp_schedule_event( self::next_run( $frequency, $time ), $frequency, $hook ) ) {
            if ( $previous ) {
                wp_schedule_event( $previous, $old['frequency'] ?? 'daily', $hook );
            }
            return $error;
        }
        update_option( 'bihrwi_stock_sync_settings', $settings );
        return true;
    }

    public static function next_run( $frequency, $time = '02:00' ) {
        // Calcule en fuseau horaire du site, puis convertit en UTC pour WP‑Cron
        $tz  = wp_timezone();
        $now = new DateTimeImmutable( 'now', $tz );

        switch ( $frequency ) {
            case 'hourly':
                $next = $now->modify( '+1 hour' );
                break;

            case 'twicedaily':
                // Deux fois par jour: 06:00 et 18:00 (heure locale du site)
                $morning = $now->setTime( 6, 0 );
                $evening = $now->setTime( 18, 0 );
                if ( $now < $morning ) {
                    $next = $morning;
                } elseif ( $now < $evening ) {
                    $next = $evening;
                } else {
                    $next = $now->modify( 'tomorrow' )->setTime( 6, 0 );
                }
                break;

            case 'weekly':
                // Une fois par semaine, le dimanche à l'heure spécifiée (heure locale du site)
                list( $hour, $minute ) = explode( ':', $time );
                $weekdayName = 'Sunday';
                if ( strtolower( $now->format( 'l' ) ) === 'sunday' ) {
                    $candidate = $now->setTime( (int) $hour, (int) $minute );
                    $next = ( $now < $candidate ) ? $candidate : $now->modify( 'next Sunday' )->setTime( (int) $hour, (int) $minute );
                } else {
                    $next = $now->modify( 'next ' . $weekdayName )->setTime( (int) $hour, (int) $minute );
                }
                break;

            case 'daily':
            default:
                // Une fois par jour à l'heure spécifiée (heure locale du site)
                list( $hour, $minute ) = explode( ':', $time );
                $today = $now->setTime( (int) $hour, (int) $minute );
                $next  = ( $now < $today ) ? $today : $now->modify( 'tomorrow' )->setTime( (int) $hour, (int) $minute );
                break;
        }

        // WP‑Cron attend un timestamp UTC
        return $next->setTimezone( new DateTimeZone( 'UTC' ) )->getTimestamp();
    }
}
