<?php
namespace KosmosBridge\Abilities;

defined( 'ABSPATH' ) || exit;

final class W3PageCacheDropin {
	const BACKUP_PREFIX = 'kosmos_bridge_w3_advanced_cache_php_';
	// Unmodified advanced-cache.php from W3 Total Cache 2.8.2, 2.9.2, and 2.10.1–2.11.1.
	private const STOCK_HASHES = array(
		'84f74352a763f7363386af2fefa88e42248108620a7cfa7cef6953711f111ff3',
		'3d54193346e3fa8bfe8ed2abd5b9033e323ad7e2cf813620831adb6162fdddd7',
	);

	public static function verified_contents( $path ) {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$contents = @file_get_contents( $path, false, null, 0, 65537 );
		if ( ! is_string( $contents ) || strlen( $contents ) > 65536 ) {
			return null;
		}
		$hash = self::normalized_hash( $contents );
		if ( in_array( $hash, self::STOCK_HASHES, true ) ) {
			return $contents;
		}
		if ( false === strpos( $contents, 'W3 Total Cache advanced cache module' ) ||
			false === strpos( $contents, 'PgCache_ContentGrabber' ) ) {
			return null;
		}
		$vendor = WP_PLUGIN_DIR . '/w3-total-cache/wp-content/advanced-cache.php';
		$stock = is_readable( $vendor ) ? @file_get_contents( $vendor, false, null, 0, 65537 ) : false;
		return is_string( $stock ) && hash_equals( $hash, self::normalized_hash( $stock ) ) ? $contents : null;
	}

	public static function backup( $contents ) {
		$key = self::BACKUP_PREFIX . hash( 'sha256', $contents );
		$encoded = base64_encode( $contents );
		add_option( $key, $encoded, '', false );
		return get_option( $key ) === $encoded ? $key : null;
	}

	public static function remove( $path, $contents ) {
		if ( self::verified_contents( $path ) !== $contents || ! @unlink( $path ) ) {
			return false;
		}
		clearstatcache( true, $path );
		return ! file_exists( $path ) && ! is_link( $path );
	}

	public static function restore( $path, $contents ) {
		if ( self::verified_contents( $path ) === $contents ) {
			return true;
		}
		$stream = @fopen( $path, 'xb' );
		if ( false === $stream ) {
			return false;
		}
		$written = fwrite( $stream, $contents );
		fclose( $stream );
		if ( strlen( $contents ) !== $written ) {
			@unlink( $path );
			return false;
		}
		return self::verified_contents( $path ) === $contents;
	}

	private static function normalized_hash( $contents ) {
		return hash( 'sha256', str_replace( "\r\n", "\n", $contents ) );
	}
}
