<?php
defined( 'ABSPATH' ) || exit;

final class BihrWI_Connection {
    /** Enregistre uniquement une connexion vérifiée auprès de BIHR. */
    public static function connect( string $username, string $password ) {
        $current = get_option( 'bihrwi_username', '' );
        $saved = get_option( 'bihrwi_password', '' );
        if ( '' === $password && $username === $current && $saved ) {
            $password = bihrwi_decrypt_credential( $saved );
        }
        if ( '' === $username || '' === $password ) {
            return new WP_Error( 'missing', 'Renseignez le compte et son mot de passe. Un changement de compte nécessite le nouveau mot de passe.' );
        }
        try {
            $client = new BihrWI_API_Client( new BihrWI_Logger() );
            $token = $client->request_token( $username, $password );
            $encrypted = bihrwi_encrypt_credential( $password );
            if ( $encrypted === $password || bihrwi_decrypt_credential( $encrypted ) !== $password ) {
                return new WP_Error( 'storage', 'Impossible de protéger le mot de passe. Vérifiez OpenSSL.' );
            }
        } catch ( Throwable $error ) {
            return new WP_Error( 'connection', 'Connexion non validée. Vérifiez vos identifiants et l’accès à l’API BIHR. Les anciens réglages sont conservés.' );
        }
        // Un compte neuf ne doit pas transmettre de commandes sans décision explicite.
        if ( ! $current && ! $saved ) {
            add_option( 'bihrwi_auto_sync_orders', 0 );
            add_option( 'bihrwi_auto_checkout', 0 );
        }
        update_option( 'bihrwi_password', $encrypted, false );
        update_option( 'bihrwi_username', $username, false );
        set_transient( 'bihrwi_api_token', $token, BIHRWI_TOKEN_CACHE_MINUTES * MINUTE_IN_SECONDS );
        return true;
    }
}
