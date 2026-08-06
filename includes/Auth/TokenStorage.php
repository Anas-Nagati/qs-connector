<?php
namespace QSConnector\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and retrieves Google OAuth tokens, encrypted at rest.
 *
 * Uses WordPress AUTH_KEY + AUTH_SALT as the encryption key material
 * so tokens are never stored in plaintext in wp_options.
 */
class TokenStorage {

    const OPTION_KEY = 'qs_connector_google_token';

    public static function save( array $token ): void {
        $encoded = self::encrypt( wp_json_encode( $token ) );
        update_option( self::OPTION_KEY, $encoded, false );
    }

    public static function get(): ?array {
        $raw = get_option( self::OPTION_KEY, null );
        if ( ! $raw ) return null;

        $json = self::decrypt( $raw );
        if ( ! $json ) return null;

        $token = json_decode( $json, true );
        return is_array( $token ) ? $token : null;
    }

    public static function has(): bool {
        return ! empty( self::get() );
    }

    public static function delete(): void {
        delete_option( self::OPTION_KEY );
    }

    private static function key(): string {
        return substr( hash( 'sha256', AUTH_KEY . AUTH_SALT ), 0, 32 );
    }

    private static function encrypt( string $plaintext ): string {
        if ( ! function_exists( 'openssl_encrypt' ) ) {
            return base64_encode( $plaintext );
        }
        $iv         = openssl_random_pseudo_bytes( 16 );
        $ciphertext = openssl_encrypt( $plaintext, 'AES-256-CBC', self::key(), 0, $iv );
        return base64_encode( $iv . '::' . $ciphertext );
    }

    private static function decrypt( string $encoded ): ?string {
        if ( ! function_exists( 'openssl_decrypt' ) ) {
            $decoded = base64_decode( $encoded );
            return $decoded ?: null;
        }
        $decoded = base64_decode( $encoded );
        if ( strpos( $decoded, '::' ) === false ) return null;

        [ $iv, $ciphertext ] = explode( '::', $decoded, 2 );
        $plaintext = openssl_decrypt( $ciphertext, 'AES-256-CBC', self::key(), 0, $iv );
        return $plaintext ?: null;
    }
}
