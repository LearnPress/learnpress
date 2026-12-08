<?php
/**
 * Make implicit nullable parameters of the prefixed vendor explicit, PHP 8.4 deprecates the implicit form.
 * Runs after Strauss. firebase/php-jwt fixed this only in releases that require PHP 8.0, LearnPress supports 7.4.
 *
 * @package LearnPress
 */

foreach ( glob( dirname( __DIR__ ) . '/vendor/prefixed/firebase/php-jwt/src/*.php' ) as $file ) {
	$code  = file_get_contents( $file );
	$fixed = preg_replace( '/([(,]\s*)((?:string|int|array|stdClass)\s+&?\$\w+\s*=\s*null)/', '$1?$2', $code );
	if ( $fixed !== $code ) {
		file_put_contents( $file, $fixed );
	}
}
