<?php
/**
 * Class JwtManager
 *
 * Encode/decode JWT tokens for REST API v2.
 * Claims are compatible with v1: iss, iat, nbf, exp, data.user.id
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\RestApi\Auth;

use LearnPress\Vendor\Firebase\JWT\BeforeValidException;
use LearnPress\Vendor\Firebase\JWT\ExpiredException;
use LearnPress\Vendor\Firebase\JWT\JWT;
use LearnPress\Vendor\Firebase\JWT\Key;
use LearnPress\Vendor\Firebase\JWT\SignatureInvalidException;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit();

class JwtManager {
	const PASSWORD_RESET_AT = '_lp_password_reset_at';
	const ALG               = 'HS256';
	// HS256 needs a key of at least 256 bits.
	const MIN_KEY_BYTES = 32;

	/**
	 * Get the secret key used to sign tokens. Used by v1 too.
	 * Call it when handling a request, not at plugin load: translations are not loaded yet.
	 *
	 * @return string|WP_Error
	 */
	public function get_secret_key() {
		$secret = '';
		if ( defined( 'LP_SECURE_AUTH_KEY' ) && LP_SECURE_AUTH_KEY ) {
			$secret = LP_SECURE_AUTH_KEY;
		} elseif ( defined( 'SECURE_AUTH_KEY' ) && SECURE_AUTH_KEY
			// Same value as AUTH_KEY: sample phrase in any language. WP core rejects duplicated keys too.
			&& ! ( defined( 'AUTH_KEY' ) && AUTH_KEY === SECURE_AUTH_KEY ) ) {
			$secret = SECURE_AUTH_KEY;
		}

		// A short key or the wp-config-sample.php phrase (maybe translated) lets anyone forge tokens.
		if ( strlen( $secret ) < self::MIN_KEY_BYTES
			|| 'put your unique phrase here' === $secret
			|| __( 'put your unique phrase here' ) === $secret ) { // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
			return new WP_Error(
				'lp_jwt_not_configured',
				esc_html__( 'JWT secret key is not configured. Please contact the administrator.', 'learnpress' ),
				array( 'status' => 500 )
			);
		}

		return $secret;
	}

	/**
	 * Generate a signed token for a user and return it with its expiry timestamp,
	 * so callers do not need to decode the token they just created.
	 *
	 * @param int $user_id
	 *
	 * @return array{token: string, expires_at: int}|WP_Error error when JWT is not configured
	 */
	public function generate_token( int $user_id ) {
		$secret = $this->get_secret_key();
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}

		$issued_at  = time();
		$not_before = apply_filters(
			'learn-press/rest-v2/jwt/not_before',
			$issued_at,
			$user_id
		);
		$expire     = apply_filters(
			'learn-press/rest-v2/jwt/expire',
			$issued_at + WEEK_IN_SECONDS,
			$issued_at,
			$user_id
		);

		$payload = array(
			'iss'  => get_bloginfo( 'url' ),
			'iat'  => $issued_at,
			'nbf'  => $not_before,
			'exp'  => $expire,
			'data' => array(
				'user' => array(
					'id'  => $user_id,
					'pwd' => self::password_fingerprint( get_user_by( 'id', $user_id ) ),
				),
			),
		);

		/**
		 * Let users modify token data before signing.
		 *
		 * @param array $payload
		 * @param int $user_id
		 */
		$payload = apply_filters( 'learn-press/rest-v2/jwt/token_before_sign', $payload, $user_id );

		return array(
			'token'      => JWT::encode( $payload, $secret, self::ALG ),
			'expires_at' => isset( $payload['exp'] ) ? (int) $payload['exp'] : 0,
		);
	}

	/**
	 * Decode and validate a token.
	 *
	 * @param string $token
	 *
	 * @return object|WP_Error decoded payload or error (401 bad signature/expired/bad iss, 500 not configured)
	 */
	public function decode( string $token ) {
		$secret = $this->get_secret_key();
		if ( is_wp_error( $secret ) ) {
			return $secret;
		}

		try {
			$payload = JWT::decode( $token, new Key( $secret, self::ALG ) );
		} catch ( ExpiredException $e ) {
			return new WP_Error(
				'lp_jwt_expired',
				esc_html__( 'Token has expired.', 'learnpress' ),
				array( 'status' => 401 )
			);
		} catch ( SignatureInvalidException $e ) {
			return new WP_Error(
				'lp_jwt_invalid_signature',
				esc_html__( 'Token signature is invalid.', 'learnpress' ),
				array( 'status' => 401 )
			);
		} catch ( BeforeValidException $e ) {
			return new WP_Error(
				'lp_jwt_not_yet_valid',
				esc_html__( 'Token is not yet valid.', 'learnpress' ),
				array( 'status' => 401 )
			);
		} catch ( Throwable $e ) {
			return new WP_Error(
				'lp_jwt_invalid_token',
				esc_html__( 'Token is invalid.', 'learnpress' ),
				array( 'status' => 401 )
			);
		}

		if ( ! isset( $payload->iss ) || $payload->iss !== get_bloginfo( 'url' ) ) {
			return new WP_Error(
				'lp_jwt_bad_iss',
				esc_html__( 'The token issuer does not match this server.', 'learnpress' ),
				array( 'status' => 401 )
			);
		}

		if ( ! isset( $payload->data->user->id ) ) {
			return new WP_Error(
				'lp_jwt_bad_payload',
				esc_html__( 'User ID not found in the token.', 'learnpress' ),
				array( 'status' => 401 )
			);
		}

		if ( ! get_user_by( 'id', absint( $payload->data->user->id ) ) ) {
			return new WP_Error(
				'lp_jwt_user_not_found',
				esc_html__( 'The user of the token no longer exists.', 'learnpress' ),
				array( 'status' => 401 )
			);
		}

		if ( self::is_revoked( $payload ) ) {
			return new WP_Error(
				'lp_jwt_revoked',
				esc_html__( 'Token is no longer valid, please log in again.', 'learnpress' ),
				array( 'status' => 401 )
			);
		}

		return $payload;
	}

	/**
	 * Value which changes when the password of user changes.
	 *
	 * @param object|false $user
	 *
	 * @return string
	 */
	public static function password_fingerprint( $user ): string {
		return $user ? wp_hash( (string) ( $user->user_pass ?? '' ) ) : '';
	}

	/**
	 * Token was issued before the password of user changed. Used by v1 too (same secret).
	 *
	 * @param object $payload decoded token.
	 *
	 * @return bool
	 */
	public static function is_revoked( $payload ): bool {
		$user = get_user_by( 'id', absint( $payload->data->user->id ?? 0 ) );
		if ( ! $user ) {
			return true;
		}

		if ( isset( $payload->data->user->pwd ) ) {
			return ! hash_equals( self::password_fingerprint( $user ), (string) $payload->data->user->pwd );
		}

		$reset_at = (int) get_user_meta( $user->ID, self::PASSWORD_RESET_AT, true );
		return $reset_at > 0 && (int) ( $payload->iat ?? 0 ) <= $reset_at;
	}

	/**
	 * Save the time of password change, to revoke tokens issued without the pwd claim.
	 *
	 * @param string $password
	 * @param int $user_id
	 */
	public static function on_set_password( $password, $user_id ) {
		update_user_meta( (int) $user_id, self::PASSWORD_RESET_AT, time() );
	}

	/**
	 * wp_update_user() changes the password without firing wp_set_password.
	 *
	 * @param int $user_id
	 * @param object $old_user_data
	 */
	public static function on_profile_update( $user_id, $old_user_data ) {
		$user = get_user_by( 'id', $user_id );
		if ( $user && $user->user_pass !== $old_user_data->user_pass ) {
			update_user_meta( (int) $user_id, self::PASSWORD_RESET_AT, time() );
		}
	}
}
