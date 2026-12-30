<?php

namespace LearnPress\Services\MiniApp;

use LearnPress\Helpers\Singleton;

defined( 'ABSPATH' ) || exit;

/**
 * Check the code of an app after AI wrote it, and before it is published.
 *
 * It only helps the administrator to decide and can be fooled: the iframe is what keeps data safe.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
class MiniAppReviewService {
	use Singleton;

	const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

	/**
	 * name => [ parts of ui, pattern ]
	 */
	const RULES = array(
		'location'        => array( array( 'js' ), '/\blocation\b/' ),
		'window.open'     => array( array( 'js' ), '/\bwindow\s*\.\s*open\b|(?<![.\w])open\s*\(/' ),
		'WebRTC'          => array( array( 'html', 'js' ), '/RTCPeerConnection|RTCDataChannel/i' ),
		'network request' => array( array( 'html', 'js' ), '/(?<![.\w])fetch\s*\(|\b(window|self|globalThis)\s*\.\s*fetch\b|\b(XMLHttpRequest|WebSocket|WebTransport|EventSource|sendBeacon|importScripts)\b|\bimport\s*\(/' ),
		'eval'            => array( array( 'html', 'js' ), '/\beval\b|\bnew\s+Function\b|(?<![.\w])Function\s*\(/' ),
		'meta tag'        => array( array( 'html', 'js' ), '/<\s*meta\b/i' ),
		'script tag'      => array( array( 'html', 'js' ), '/<\s*\/?\s*script\b/i' ),
		'embedded page'   => array( array( 'html', 'js' ), '/<\s*(iframe|frame|object|embed|base|link)\b|createElement\s*\(\s*["\'`](iframe|frame|object|embed|base|link|script|meta)\b/i' ),
		'inline handler'  => array( array( 'html', 'js' ), '/<[a-z][a-z0-9-]*(?=[\s\/])[^>]*[\s"\'\/]on[a-z]+\s*=/i' ),
		'external URL'    => array( array( 'html', 'css', 'js' ), '/\b(https?|wss?|ftp):\/\/|["\'`(=]\s*\/\/[a-z0-9]|@import\b/i' ),
		'password field'  => array( array( 'html', 'js' ), '/\btype\b["\'`]?\s*[=:,]\s*["\'`]?\s*password\b/i' ),
	);

	public function init() {
	}

	/**
	 * Find code that is not allowed in an app.
	 *
	 * @param array $payload
	 *
	 * @return string[] Descriptions, empty when nothing is found.
	 */
	public function scan( array $payload ): array {
		$found = array();
		foreach ( self::RULES as $name => list( $parts, $pattern ) ) {
			foreach ( $parts as $part ) {
				$code = str_replace( self::SVG_NAMESPACE, '', $payload['ui'][ $part ] ?? '' );
				// False is an error of the pattern, for example too much backtracking.
				if ( 0 !== preg_match( $pattern, $code ) ) {
					/* translators: 1: name of code that is not allowed, 2: html, css or js. */
					$found[] = sprintf( __( '%1$s in %2$s', 'learnpress' ), $name, $part );
				}
			}
		}

		return $found;
	}

	/**
	 * Personal data and revenue in the queries of an app: everyone who can open it sees them.
	 *
	 * @param array $payload
	 *
	 * @return string[] Descriptions, empty when nothing is found.
	 */
	public function get_sensitive_data( array $payload ): array {
		$labels = array(
			'student_name'  => __( 'student names', 'learnpress' ),
			'student_email' => __( 'student emails', 'learnpress' ),
			'revenue'       => __( 'revenue', 'learnpress' ),
		);
		$names  = array();
		foreach ( $payload['queries'] ?? array() as $query ) {
			$names = array_merge( $names, $query['dimensions'] ?? array(), $query['measures'] ?? array() );
		}

		return array_values( array_intersect_key( $labels, array_flip( $names ) ) );
	}
}
