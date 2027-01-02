<?php
namespace KosmosBridge\Abilities;

use KosmosBridge\Security\SiteAuth;

defined( 'ABSPATH' ) || exit;

class SuperCacheProfile {
	const APPLY = 'kosmos-bridge/apply-super-cache-profile';
	const STATUS = 'kosmos-bridge/super-cache-profile-status';
	const PLUGIN = 'wp-super-cache/wp-cache.php';
	const W3 = 'w3-total-cache/w3-total-cache.php';
	const LOCK = 'kosmos_bridge_super_cache_profile_lock';
	const SETTINGS = array(
		'wp_cache_mod_rewrite' => 0,
		'wp_cache_not_logged_in' => 2,
		'wp_cache_clear_on_post_edit' => 1,
		'wp_cache_refresh_single_only' => 0,
		'cache_max_time' => 7776000,
		'cache_schedule_type' => 'interval',
		'cache_time_interval' => 600,
		'wp_cache_preload_on' => 0,
		'cache_enabled' => true,
		'super_cache_enabled' => true,
	);

	public static function definitions() {
		return array(
			self::definition( self::STATUS, 'WP-Super-Cache-Profil prüfen', 'Verifies the active page cache and the saved profile.', true ),
			self::definition( self::APPLY, 'WP-Super-Cache-Profil anwenden', 'Switches W3 Total Cache to the fixed WP Super Cache profile.', false ),
		);
	}

	private static function definition( $name, $label, $description, $readonly ) {
		return array(
			'name' => $name,
			'label' => $label,
			'description' => $description,
			'category' => 'kosmos-bridge',
			'input_schema' => array( 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false ),
			'meta' => array( 'public' => true, 'show_in_rest' => true, 'annotations' => array(
				'readonly' => $readonly, 'destructive' => false, 'idempotent' => true,
			) ),
		);
	}

	public static function authorized() {
		return SiteAuth::is_authenticated();
	}

	public static function status() {
		if ( ! self::authorized() ) {
			return self::error( 'forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		return self::profile_status( W3DatabaseDropin::inspect()['kind'] );
	}

	private static function profile_status( $db_dropin_kind ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		return array(
			'configured' => is_plugin_active( self::PLUGIN ) && ! is_plugin_active( self::W3 )
				&& defined( 'WP_CACHE' ) && WP_CACHE
				&& self::matches_settings() && self::has_super_cache_dropin()
				&& wp_next_scheduled( 'wp_cache_gc' ) && ! self::has_expert_rules()
				&& in_array( $db_dropin_kind, array( 'absent', 'other' ), true ),
			'w3_active' => is_plugin_active( self::W3 ),
			'plugin_active' => is_plugin_active( self::PLUGIN ),
			'timeout_seconds' => (int) ( $GLOBALS['cache_max_time'] ?? 0 ),
			'w3_db_dropin' => $db_dropin_kind,
		);
	}

	public static function apply() {
		if ( ! self::authorized() ) {
			return self::error( 'forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		if ( is_multisite() ) {
			return self::error( 'multisite', 'WordPress-Multisite benötigt eine separate Cache-Konfiguration.' );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			return self::error( 'locked', 'Das Cache-Profil wird auf dieser Website bereits angewendet.' );
		}
		$buffer_level = ob_get_level();
		ob_start();
		try {
			return self::switch_profile();
		} catch ( \Throwable $error ) {
			return self::error( 'unconfirmed', 'Die Cache-Umstellung konnte nicht bestätigt werden. Bitte den Zustand in WordPress prüfen.' );
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			delete_option( self::LOCK );
		}
	}

	private static function switch_profile() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$db_dropin = W3DatabaseDropin::inspect();
		$previous = self::profile_status( $db_dropin['kind'] );
		if ( $previous['configured'] ) {
			return array( 'w3_deactivated' => false, 'changed' => false, 'w3_db_backup_option' => null );
		}
		if ( 'cluster' === $db_dropin['kind'] ) {
			return self::error( 'w3_db_cluster', 'Die W3-Datenbankdatei gehört zu einer Datenbank-Cluster-Konfiguration.' );
		}
		if ( 'unverified' === $db_dropin['kind'] ) {
			return self::error( 'w3_db_unverified', 'Die vorhandene db.php konnte nicht eindeutig geprüft werden.' );
		}
		if ( ! is_file( WP_PLUGIN_DIR . '/' . self::PLUGIN ) || defined( 'DISABLE_SUPERCACHE' ) ) {
			return self::error( 'unsupported', 'WP Super Cache fehlt oder der Seiten-Cache ist serverseitig deaktiviert.' );
		}
		$dropin = WP_CONTENT_DIR . '/advanced-cache.php';
		$orphan = null;
		if ( is_link( $dropin ) ) {
			return self::error( 'other_cache', 'Ein symbolischer Link belegt advanced-cache.php. Bitte zuerst die Cache-Konfiguration prüfen.' );
		}
		if ( is_file( $dropin ) && ! self::has_super_cache_dropin() ) {
			if ( $previous['w3_active'] ) {
				$contents = file_get_contents( $dropin );
				$recognized = is_string( $contents ) && false !== stripos( $contents, 'w3-total-cache' );
			} else {
				$orphan = W3PageCacheDropin::verified_contents( $dropin );
				$recognized = null !== $orphan;
			}
			if ( ! $recognized ) {
				return self::error( 'other_cache', 'Ein anderer Seitencache belegt advanced-cache.php. Bitte zuerst die Cache-Konfiguration prüfen.' );
			}
		}
		$htaccess = get_home_path() . '.htaccess';
		if ( self::has_expert_rules() && ( ! is_writable( $htaccess ) || ! self::balanced_expert_rules( $htaccess ) ) ) {
			return self::error( 'expert_rules', 'Die bisherigen WP-Super-Cache-Regeln in .htaccess können nicht sicher entfernt werden.' );
		}

		$db_contents = $db_dropin['contents'] ?? null;
		$db_backup = null;
		if ( null !== $db_contents ) {
			try {
				$db_backup = W3DatabaseDropin::backup( $db_contents );
			} catch ( \RuntimeException $error ) {
				return self::error( 'w3_db_backup_failed', $error->getMessage() );
			}
		}
		$page_backup = null === $orphan ? null : W3PageCacheDropin::backup( $orphan );
		if ( null !== $orphan && null === $page_backup ) {
			return self::error( 'w3_page_backup_failed', 'Die alte W3-Cache-Datei advanced-cache.php konnte nicht gesichert werden.' );
		}
		$orphan_removed = false;
		$old_settings = array_intersect_key( $GLOBALS, self::settings() );
		$checking_db_dropin = false;
		try {
			if ( null !== $orphan ) {
				$orphan_removed = W3PageCacheDropin::remove( $dropin, $orphan );
				if ( ! $orphan_removed ) {
					return self::error( 'w3_page_cleanup_failed', 'Die gesicherte W3-Cache-Datei advanced-cache.php konnte nicht sicher entfernt werden.' );
				}
			}
			if ( $previous['w3_active'] ) {
				deactivate_plugins( self::W3 );
				if ( is_plugin_active( self::W3 ) || ( is_file( $dropin ) && ! self::has_super_cache_dropin() ) ) {
					throw new \RuntimeException( 'W3 Total Cache oder sein Cache-Drop-in blieb aktiv.' );
				}
			}
			if ( ! $previous['plugin_active'] ) {
				$activation = activate_plugin( self::PLUGIN );
				if ( is_wp_error( $activation ) || ! is_plugin_active( self::PLUGIN ) ) {
					throw new \RuntimeException( 'WordPress konnte WP Super Cache nicht aktivieren.' );
				}
			}
			// W3 can remove WP_CACHE from wp-config.php while its value stays true in this request.
			// WP Super Cache normally skips its file check when it sees that runtime value.
			if ( $previous['w3_active'] ) {
				$GLOBALS['wp_cache_check_wp_config'] = true;
			}
			if ( ! function_exists( 'wp_cache_setting' ) || ! function_exists( 'wpsc_check_advanced_cache' )
				|| ! wp_cache_verify_config_file() || ! wpsc_check_advanced_cache() || ! self::check_wp_cache_config() ) {
				throw new \RuntimeException( 'WP Super Cache konnte seine Konfigurationsdateien nicht einrichten.' );
			}
			foreach ( self::settings() as $field => $value ) {
				if ( ( ! isset( $GLOBALS[ $field ] ) || $GLOBALS[ $field ] != $value ) && ! wp_cache_setting( $field, $value ) ) {
					throw new \RuntimeException( 'WP Super Cache konnte das Profil nicht speichern.' );
				}
			}
			if ( ! wp_next_scheduled( 'wp_cache_gc' ) && ! wp_schedule_single_event( time() + 600, 'wp_cache_gc' ) ) {
				throw new \RuntimeException( 'Die automatische Cache-Bereinigung konnte nicht geplant werden.' );
			}
			if ( self::has_expert_rules() && ( ! function_exists( 'wpsc_remove_marker' )
				|| ! wpsc_remove_marker( $htaccess, 'WPSuperCache' ) || self::has_expert_rules() ) ) {
				throw new \RuntimeException( 'Die bisherigen Expert-Regeln konnten nicht entfernt werden.' );
			}
			$checking_db_dropin = true;
			W3DatabaseDropin::remove( $db_contents );
		} catch ( \Throwable $error ) {
			if ( ! $previous['plugin_active'] && is_plugin_active( self::PLUGIN ) ) {
				deactivate_plugins( self::PLUGIN );
			} elseif ( $previous['plugin_active'] && function_exists( 'wp_cache_setting' ) ) {
				foreach ( $old_settings as $field => $value ) {
					wp_cache_setting( $field, $value );
				}
			}
			if ( $previous['w3_active'] && ! is_plugin_active( self::W3 ) ) {
				activate_plugin( self::W3 );
			}
			if ( $previous['w3_active'] && null !== $db_contents && ! W3DatabaseDropin::restore( $db_contents ) ) {
				return self::error( 'w3_db_rollback_unconfirmed', 'Die Wiederherstellung der W3-Datenbankdatei konnte nicht bestätigt werden. Die Sicherung ist vorhanden.' );
			}
			if ( $orphan_removed && ! W3PageCacheDropin::restore( $dropin, $orphan ) ) {
				return self::error( 'w3_page_rollback_unconfirmed', 'Die Sicherung der alten W3-Cache-Datei ist vorhanden. Die Wiederherstellung konnte nicht bestätigt werden.' );
			}
			return self::error( $checking_db_dropin ? 'w3_db_cleanup_failed' : 'switch_failed', $error->getMessage() . ' Bitte den Cache-Status in WordPress kontrollieren.' );
		}
		wp_clear_scheduled_hook( 'wp_cache_preload_hook' );
		wp_clear_scheduled_hook( 'wp_cache_full_preload_hook' );
		wp_cache_clear_cache();
		return array( 'w3_deactivated' => $previous['w3_active'], 'changed' => true, 'w3_db_backup_option' => $db_backup, 'w3_page_backup_option' => $page_backup );
	}

	private static function check_wp_cache_config() {
		// Activation can write WP_CACHE while this request still sees WordPress's false default.
		// The Hub verifies the effective value in a separate request.
		if ( defined( 'WP_CACHE' ) && ! WP_CACHE ) {
			$file = is_file( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';
			$config = is_readable( $file ) ? file_get_contents( $file ) : false;
			if ( is_string( $config ) && preg_match( '/^[\t ]*define\s*\(\s*([\x27"])WP_CACHE\1\s*,\s*true\s*\)\s*;/mi', $config ) ) {
				return true;
			}
		}
		return wp_cache_check_global_config();
	}

	private static function settings() {
		// The plugin normally derives these when its settings screen is opened.
		return self::SETTINGS + array(
			'wp_cache_slash_check' => (int) ( '/' === substr( (string) get_option( 'permalink_structure' ), -1 ) ),
			'wp_cache_home_path' => trailingslashit( (string) wp_parse_url( site_url(), PHP_URL_PATH ) ),
		);
	}

	private static function matches_settings() {
		foreach ( self::settings() as $field => $value ) {
			if ( ! isset( $GLOBALS[ $field ] ) || $GLOBALS[ $field ] != $value ) {
				return false;
			}
		}
		return true;
	}

	private static function has_super_cache_dropin() {
		$file = WP_CONTENT_DIR . '/advanced-cache.php';
		return is_readable( $file ) && false !== strpos( (string) file_get_contents( $file ), 'WP SUPER CACHE' );
	}

	private static function has_expert_rules() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = get_home_path() . '.htaccess';
		return is_readable( $file ) && false !== strpos( (string) file_get_contents( $file ), '# BEGIN WPSuperCache' );
	}

	private static function balanced_expert_rules( $file ) {
		$contents = (string) file_get_contents( $file );
		return 1 === preg_match( '/^# BEGIN WPSuperCache\s*$/m', $contents )
			&& substr_count( $contents, '# BEGIN WPSuperCache' ) === 1
			&& substr_count( $contents, '# END WPSuperCache' ) === 1
			&& strpos( $contents, '# BEGIN WPSuperCache' ) < strpos( $contents, '# END WPSuperCache' );
	}

	private static function error( $code, $message, $status = 409 ) {
		return new \WP_Error( 'kosmos_bridge_super_cache_' . $code, $message, array( 'status' => $status ) );
	}
}

