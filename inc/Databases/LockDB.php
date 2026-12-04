<?php
/**
 * Class LockDB
 *
 * Named lock shared by all PHP workers (MySQL GET_LOCK), to protect check-then-write code.
 * MySQL frees the lock when the connection closes, so a dead request can't keep it.
 *
 * @since 4.5.2
 * @version 1.0.0
 */

namespace LearnPress\Databases;

defined( 'ABSPATH' ) || exit();

class LockDB {
	/**
	 * @param string $key
	 * @param int $timeout seconds to wait.
	 *
	 * @return bool False only when another request still holds the lock.
	 * A database without GET_LOCK returns null, then the code runs without lock as before.
	 */
	public static function acquire( string $key, int $timeout = 10 ): bool {
		global $wpdb;

		return '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $key ), $timeout ) );
	}

	public static function release( string $key ) {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $key ) ) );
	}

	private static function name( string $key ): string {
		global $wpdb;

		// MySQL limits lock names to 64 chars and shares them between all databases of the server.
		return 'lp_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . $wpdb->prefix . $key );
	}
}
