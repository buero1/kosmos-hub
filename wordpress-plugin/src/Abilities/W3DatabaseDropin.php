<?php
namespace KosmosBridge\Abilities;

defined( 'ABSPATH' ) || exit;

final class W3DatabaseDropin {
	const BACKUP_PREFIX = 'kosmos_bridge_w3_db_php_';
	const MAX_BYTES = 65536;
	// Stock wp-content/db.php from W3 Total Cache 2.8.2, 2.9.2 and 2.10.1–2.11.1.
	const STOCK_HASHES = array(
		'e38a2ae2ec78ae233b22ee242a6a084366fe34bc59960e7f79bf6f4bf836fbc0',
		'2f08b9d24303a0da6f22c57ac35f405cc60e98701662a6256f743325f07e42a0',
		'0221a85de26af075daaea1f88a0ab6a715c13823300d49a95b2aa78d5c6c200f',
	);

	public static function inspect() {
		$path = WP_CONTENT_DIR . '/db.php';
		clearstatcache( true, $path );
		if ( is_link( $path ) ) {
			return array( 'kind' => 'unverified' );
		}
		if ( ! file_exists( $path ) ) {
			return array( 'kind' => 'absent' );
		}
		$contents = is_file( $path ) && is_readable( $path ) ? @file_get_contents( $path, false, null, 0, self::MAX_BYTES + 1 ) : false;
		if ( ! is_string( $contents ) || strlen( $contents ) > self::MAX_BYTES ) {
			return array( 'kind' => 'unverified' );
		}
		$hash = self::stock_hash( $contents );
		if ( in_array( $hash, self::STOCK_HASHES, true ) || self::matches_installed_template( $contents, $hash ) ) {
			if ( isset( $GLOBALS['w3tc_dbcluster_config'] ) || file_exists( WP_CONTENT_DIR . '/db-cluster-config.php' )
				|| ( defined( 'W3TC_FILE_DB_CLUSTER_CONFIG' ) && file_exists( W3TC_FILE_DB_CLUSTER_CONFIG ) ) ) {
				return array( 'kind' => 'cluster' );
			}
			return array( 'kind' => 'w3', 'contents' => $contents );
		}
		if ( false !== stripos( $contents, 'W3 Total Cache' ) || false !== stripos( $contents, 'DbCache_Wpdb' )
			|| false !== stripos( $contents, 'w3_instance' ) || false !== stripos( $contents, 'w3-total-cache' ) ) {
			return array( 'kind' => 'unverified' );
		}
		return array( 'kind' => 'other' );
	}

	public static function backup( $contents ) {
		// Store exact bytes in a non-autoloaded option outside the public file tree.
		$key = self::BACKUP_PREFIX . hash( 'sha256', $contents );
		$encoded = base64_encode( $contents );
		add_option( $key, $encoded, '', false );
		if ( get_option( $key ) !== $encoded ) {
			throw new \RuntimeException( 'Die W3-Datenbankdatei konnte nicht gesichert werden.' );
		}
		return $key;
	}

	public static function remove( $contents ) {
		$current = self::inspect();
		if ( null === $contents && in_array( $current['kind'], array( 'absent', 'other' ), true ) ) {
			return;
		}
		if ( null !== $contents && 'absent' === $current['kind'] ) {
			return; // The W3 deactivation hook already removed the backed-up file.
		}
		if ( 'w3' !== $current['kind'] || $current['contents'] !== $contents
			|| ! @unlink( WP_CONTENT_DIR . '/db.php' ) || 'absent' !== self::inspect()['kind'] ) {
			throw new \RuntimeException( 'Die gesicherte W3-Datenbankdatei konnte nicht eindeutig entfernt werden.' );
		}
	}

	public static function restore( $contents ) {
		$path = WP_CONTENT_DIR . '/db.php';
		$current = self::inspect();
		if ( 'w3' === $current['kind'] && $current['contents'] === $contents ) {
			return true;
		}
		if ( 'absent' !== $current['kind'] ) {
			return false;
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
		return file_get_contents( $path ) === $contents;
	}

	private static function stock_hash( $contents ) {
		return hash( 'sha256', str_replace( "\r\n", "\n", $contents ) );
	}

	private static function matches_installed_template( $contents, $hash ) {
		if ( false === strpos( $contents, 'W3 Total Cache Database module' ) || false === strpos( $contents, 'DbCache_Wpdb' ) ) {
			return false;
		}
		$path = WP_PLUGIN_DIR . '/w3-total-cache/wp-content/db.php';
		$vendor = is_readable( $path ) ? @file_get_contents( $path, false, null, 0, self::MAX_BYTES + 1 ) : false;
		return is_string( $vendor ) && hash_equals( $hash, self::stock_hash( $vendor ) );
	}
}
