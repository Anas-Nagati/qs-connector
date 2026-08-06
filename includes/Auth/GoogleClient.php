<?php
namespace QSConnector\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps Google_Client for OAuth2 authentication.
 *
 * Scopes:
 *   - DRIVE_READONLY     — list and download sheets from Drive
 *   - SPREADSHEETS       — read AND write sheets (required for question-ID write-back)
 *
 * If previously authorised with SPREADSHEETS_READONLY the stored token will NOT
 * have the write scope. The admin must disconnect and reconnect to obtain a new token.
 */
class GoogleClient {

    private static ?\Google_Client $instance = null;

    public static function get(): \Google_Client {
        if ( self::$instance ) return self::$instance;

        $client_id     = get_option( 'qs_connector_google_client_id', '' );
        $client_secret = get_option( 'qs_connector_google_client_secret', '' );

        if ( ! $client_id || ! $client_secret ) {
            throw new \RuntimeException(
                'Google API credentials are not configured. Please visit QS Connector → Settings.'
            );
        }

        $client = new \Google_Client();
        $client->setClientId( $client_id );
        $client->setClientSecret( $client_secret );
        $client->setRedirectUri( self::redirect_uri() );
        $client->setScopes( [
            \Google_Service_Drive::DRIVE_READONLY,
            \Google_Service_Sheets::SPREADSHEETS,
        ] );
        $client->setAccessType( 'offline' );
        $client->setPrompt( 'consent' );

        $token = TokenStorage::get();
        if ( $token ) {
            $client->setAccessToken( $token );

            if ( $client->isAccessTokenExpired() ) {
                $refresh = $client->getRefreshToken();
                if ( ! $refresh ) {
                    TokenStorage::delete();
                    throw new \RuntimeException(
                        'Google access token expired and no refresh token is available. Please reconnect.'
                    );
                }
                $new_token = $client->fetchAccessTokenWithRefreshToken( $refresh );
                if ( isset( $new_token['error'] ) ) {
                    TokenStorage::delete();
                    throw new \RuntimeException(
                        'Failed to refresh Google token: ' . $new_token['error_description']
                    );
                }
                TokenStorage::save( $client->getAccessToken() );
            }
        }

        self::$instance = $client;
        return $client;
    }

    public static function auth_url(): string {
        $client = new \Google_Client();
        $client->setClientId( get_option( 'qs_connector_google_client_id', '' ) );
        $client->setClientSecret( get_option( 'qs_connector_google_client_secret', '' ) );
        $client->setRedirectUri( self::redirect_uri() );
        $client->setScopes( [
            \Google_Service_Drive::DRIVE_READONLY,
            \Google_Service_Sheets::SPREADSHEETS,
        ] );
        $client->setAccessType( 'offline' );
        $client->setPrompt( 'consent' );
        return $client->createAuthUrl();
    }

    public static function handle_oauth_callback( string $code ): void {
        $client = new \Google_Client();
        $client->setClientId( get_option( 'qs_connector_google_client_id', '' ) );
        $client->setClientSecret( get_option( 'qs_connector_google_client_secret', '' ) );
        $client->setRedirectUri( self::redirect_uri() );

        $token = $client->fetchAccessTokenWithAuthCode( $code );

        if ( isset( $token['error'] ) ) {
            throw new \RuntimeException( 'OAuth error: ' . $token['error_description'] );
        }

        TokenStorage::save( $token );
    }

    public static function disconnect(): void {
        $token = TokenStorage::get();
        if ( $token ) {
            try {
                $client = self::get();
                $client->revokeToken();
            } catch ( \Exception $e ) {
                // Best-effort revocation; delete locally regardless.
            }
        }
        TokenStorage::delete();
        self::$instance = null;
    }

    public static function is_connected(): bool {
        return TokenStorage::has();
    }

    public static function redirect_uri(): string {
        return admin_url( 'admin.php?page=qs-connector&qs_connector_oauth=callback' );
    }
}
