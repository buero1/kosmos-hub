<?php
namespace KosmosBridge\Security {
	final class SiteAuth {
		public static function is_authenticated() { return true; }
	}
}

namespace {
	$fixture = $argv[1] ?? '';
	$stock = is_readable( $fixture ) ? file_get_contents( $fixture ) : '';
	if ( hash( 'sha256', $stock ) !== '0221a85de26af075daaea1f88a0ab6a715c13823300d49a95b2aa78d5c6c200f' ) {
		throw new RuntimeException( 'Supply the stock W3 Total Cache 2.11.1 wp-content/db.php as the fixture.' );
	}

	$page_fixture = $argv[2] ?? '';
	$page_stock = is_readable( $page_fixture ) ? file_get_contents( $page_fixture ) : '';
	if ( hash( 'sha256', $page_stock ) !== '3d54193346e3fa8bfe8ed2abd5b9033e323ad7e2cf813620831adb6162fdddd7' ) {
		throw new RuntimeException( 'Supply the stock W3 Total Cache 2.11.1 wp-content/advanced-cache.php as the second fixture.' );
	}
	$directory = sys_get_temp_dir() . '/kosmos-w3-dropin-' . bin2hex( random_bytes( 8 ) );
	mkdir( $directory, 0700 );
	mkdir( $directory . '/wp-admin/includes', 0700, true );
	touch( $directory . '/wp-admin/includes/plugin.php' );
	touch( $directory . '/wp-admin/includes/file.php' );
	mkdir( $directory . '/plugins/wp-super-cache', 0700, true );
	touch( $directory . '/plugins/wp-super-cache/wp-cache.php' );
	define( 'ABSPATH', $directory . '/' );
	define( 'WP_CONTENT_DIR', $directory );
	define( 'WP_PLUGIN_DIR', $directory . '/plugins' );
	define( 'WP_CACHE', true );

	function add_option( $key, $value, $unused, $autoload ) {
		if ( isset( $GLOBALS['options'][ $key ] ) || ( ! empty( $GLOBALS['fail_backup'] ) && 0 === strpos( $key, 'kosmos_bridge_w3_db_php_' ) ) ) {
			return false;
		}
		$GLOBALS['options'][ $key ] = $value;
		return true;
	}
	function get_option( $key ) { return $GLOBALS['options'][ $key ] ?? false; }
	function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
	function wp_next_scheduled( $hook ) { return 1; }
	function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
	function site_url() { return 'https://example.test/'; }
	function trailingslashit( $url ) { return rtrim( $url, '/' ) . '/'; }
	function get_home_path() { return ABSPATH; }
	function is_multisite() { return false; }
	function is_plugin_active( $plugin ) { return ! empty( $GLOBALS['active'][ $plugin ] ); }
	function deactivate_plugins( $plugin ) {
		unset( $GLOBALS['active'][ $plugin ] );
		if ( $plugin === 'w3-total-cache/w3-total-cache.php' && ! empty( $GLOBALS['delete_on_deactivation'] ) ) {
			unlink( WP_CONTENT_DIR . '/db.php' );
		}
	}
	function activate_plugin( $plugin ) { $GLOBALS['active'][ $plugin ] = true; }
	function wp_cache_setting( $field, $value ) { $GLOBALS[ $field ] = $value; return true; }
	function wp_cache_verify_config_file() { return true; }
	function wpsc_check_advanced_cache() {
		$file = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( ! file_exists( $file ) && empty( $GLOBALS['fail_profile'] ) ) {
			file_put_contents( $file, '<?php // WP SUPER CACHE' );
		}
		return true;
	}
	function wp_cache_check_global_config() { return empty( $GLOBALS['fail_profile'] ); }
	function wp_clear_scheduled_hook( $hook ) {}
	function wp_cache_clear_cache() {}
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function check( $condition, $message ) {
		if ( ! $condition ) { throw new RuntimeException( $message ); }
	}
	final class WP_Error {
		public $code;
		public function __construct( $code, $message, $data ) { $this->code = $code; }
	}

	require __DIR__ . '/../wordpress-plugin/src/Abilities/W3DatabaseDropin.php';
	require __DIR__ . '/../wordpress-plugin/src/Abilities/W3PageCacheDropin.php';
	require __DIR__ . '/../wordpress-plugin/src/Abilities/SuperCacheProfile.php';
	$profile = \KosmosBridge\Abilities\SuperCacheProfile::class;
	$dropin = \KosmosBridge\Abilities\W3DatabaseDropin::class;
	$db = WP_CONTENT_DIR . '/db.php';
	file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', '<?php // WP SUPER CACHE' );
	try {
		$GLOBALS['active'][ $profile::PLUGIN ] = true;
		foreach ( $profile::SETTINGS as $field => $value ) {
			$GLOBALS[ $field ] = $value;
		}
		$GLOBALS['wp_cache_slash_check'] = 0;
		$GLOBALS['wp_cache_home_path'] = '/';

		$other = '<?php /* Separate database plugin */';
		file_put_contents( $db, $other );
		$result = $profile::apply();
		check( false === $result['changed'] && file_get_contents( $db ) === $other && 'other' === $profile::status()['w3_db_dropin'], 'Leave an unrelated drop-in intact.' );

		file_put_contents( $db, $stock );
		$GLOBALS['fail_backup'] = true;
		check( 'kosmos_bridge_super_cache_w3_db_backup_failed' === $profile::apply()->code, 'A failed backup must stop the switch.' );
		check( $stock === file_get_contents( $db ), 'A failed backup must preserve the original bytes.' );
		$GLOBALS['fail_backup'] = false;

		check( false === $profile::status()['configured'], 'An otherwise configured cache must still report the orphan.' );
		$result = $profile::apply();
		check( ! is_wp_error( $result ) && ! file_exists( $db ), 'Remove the verified orphan.' );
		check( $stock === base64_decode( get_option( $result['w3_db_backup_option'] ), true ), 'Preserve an exact backup outside the web tree.' );
		check( 'absent' === $profile::status()['w3_db_dropin'] && $profile::status()['configured'], 'Verify the healthy cache after removal.' );
		check( false === $profile::apply()['changed'], 'Repeating the setup must be a no-op.' );

		file_put_contents( $db, $stock . '\n// local modification' );
		check( 'kosmos_bridge_super_cache_w3_db_unverified' === $profile::apply()->code && file_exists( $db ), 'Preserve a modified W3 drop-in.' );
		file_put_contents( $db, $stock );
		touch( WP_CONTENT_DIR . '/db-cluster-config.php' );
		check( 'kosmos_bridge_super_cache_w3_db_cluster' === $profile::apply()->code && file_exists( $db ), 'Leave a database cluster intact.' );
		unlink( WP_CONTENT_DIR . '/db-cluster-config.php' );

		$GLOBALS['active'][ $profile::W3 ] = true;
		$GLOBALS['delete_on_deactivation'] = true;
		$GLOBALS['fail_profile'] = true;
		check( is_wp_error( $profile::apply() ) && is_plugin_active( $profile::W3 ), 'Restore the original active cache on a failed switch.' );
		check( $stock === file_get_contents( $db ), 'Preserve the W3 drop-in on rollback.' );

		$GLOBALS['fail_profile'] = false;
		$result = $profile::apply();
		check( $result['w3_deactivated'] && $stock === base64_decode( get_option( $result['w3_db_backup_option'] ), true )
			&& ! file_exists( $db ), 'Back up the active drop-in before W3 deletes it during deactivation.' );

		check( $dropin::restore( $stock ) && $stock === file_get_contents( $db ), 'Restore exact bytes when the deactivation hook already removed the file.' );
		$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
		$unrecognized = $page_stock . "\n// Local change";
		file_put_contents( $advanced, $unrecognized );
		unset( $GLOBALS['active'][ $profile::PLUGIN ], $GLOBALS['active'][ $profile::W3 ] );
		check( 'kosmos_bridge_super_cache_other_cache' === $profile::apply()->code, 'Reject an unverified page cache.' );
		check( file_get_contents( $advanced ) === $unrecognized, 'Preserve an unverified page cache exactly.' );

		file_put_contents( $advanced, $page_stock );
		$GLOBALS['fail_profile'] = true;
		check( is_wp_error( $profile::apply() ) && file_get_contents( $advanced ) === $page_stock, 'Restore the orphaned page-cache file when the switch fails.' );
		check( file_get_contents( $db ) === $stock, 'Preserve the database file when the switch fails.' );
		$GLOBALS['fail_profile'] = false;

		$result = $profile::apply();
		check( ! is_wp_error( $result ) && $profile::status()['configured'], 'Switch with W3 inactive and both W3 files left behind.' );
		check( $page_stock === base64_decode( get_option( $result['w3_page_backup_option'] ), true ), 'Back up the original page-cache file byte for byte.' );
		check( ! file_exists( $db ) && false !== strpos( file_get_contents( $advanced ), 'WP SUPER CACHE' ), 'Install the new page-cache file and remove the old database file.' );

	} finally {
		foreach ( array( $db, WP_CONTENT_DIR . '/advanced-cache.php', WP_CONTENT_DIR . '/db-cluster-config.php', WP_PLUGIN_DIR . '/wp-super-cache/wp-cache.php', ABSPATH . 'wp-admin/includes/plugin.php', ABSPATH . 'wp-admin/includes/file.php' ) as $file ) {
			if ( is_file( $file ) ) { unlink( $file ); }
		}
		rmdir( WP_PLUGIN_DIR . '/wp-super-cache' );
		rmdir( WP_PLUGIN_DIR );
		rmdir( ABSPATH . 'wp-admin/includes' );
		rmdir( ABSPATH . 'wp-admin' );
		rmdir( $directory );
	}
	echo "Bridge W3 database drop-in contracts passed.\n";
}
