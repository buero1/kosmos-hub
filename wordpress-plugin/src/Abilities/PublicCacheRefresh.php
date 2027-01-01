<?php
namespace KosmosBridge\Abilities;

use KosmosBridge\Security\SiteAuth;

defined( 'ABSPATH' ) || exit;

final class PublicCacheRefresh {
	const PREPARE = 'kosmos-bridge/prepare-public-cache-refresh';
	const LOCK = 'kosmos_bridge_public_cache_refresh';

	public static function definition() {
		return array(
			'name' => self::PREPARE,
			'label' => 'Öffentliche Seiten zum Vorladen vorbereiten',
			'description' => 'Resets generated Elementor styles and clears WP Super Cache, then returns public WordPress pages.',
			'category' => 'kosmos-bridge',
			'input_schema' => array( 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false ),
			'meta' => array( 'public' => true, 'show_in_rest' => true, 'annotations' => array(
				'readonly' => false, 'destructive' => false, 'idempotent' => true,
			) ),
		);
	}

	public static function authorized() {
		return SiteAuth::is_authenticated();
	}

	public static function prepare() {
		if ( ! self::authorized() ) {
			return new \WP_Error( 'cache_refresh_forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', array( 'status' => 403 ) );
		}
		if ( false !== get_transient( self::LOCK ) ) {
			return new \WP_Error( 'cache_refresh_busy', 'Die Cache-Vorbereitung läuft bereits.', array( 'status' => 409 ) );
		}
		set_transient( self::LOCK, true, 120 );
		try {
			$urls = array( home_url( '/' ) );
			$pages = get_posts( array(
				'post_type' => 'page',
				'post_status' => 'publish',
				'has_password' => false,
				'numberposts' => -1,
				'orderby' => 'ID',
				'order' => 'ASC',
				'suppress_filters' => true,
			) );
			foreach ( $pages as $page ) {
				$url = get_permalink( $page );
				if ( is_string( $url ) && '' !== $url ) {
					$urls[] = $url;
				}
			}

			$elementor = did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' );
			$files = $elementor ? ( \Elementor\Plugin::$instance->files_manager ?? null ) : null;
			if ( $elementor && ! is_callable( array( $files, 'clear_cache' ) ) ) {
				return new \WP_Error( 'cache_refresh_elementor_unavailable', 'Der Elementor-Dateicache konnte nicht geöffnet werden.', array( 'status' => 409 ) );
			}
			if ( $elementor ) {
				$files->clear_cache();
			}

			// Remove cached HTML after invalidating the files it references.
			$super_cache = defined( 'WP_CACHE' ) && WP_CACHE && ! empty( $GLOBALS['cache_enabled'] )
				&& function_exists( 'wp_cache_clear_cache' );
			if ( $super_cache ) {
				wp_cache_clear_cache();
			}
			return array(
				'urls' => array_values( array_unique( $urls ) ),
				'elementor_reset' => (bool) $elementor,
				'super_cache_active' => (bool) $super_cache,
			);
		} finally {
			delete_transient( self::LOCK );
		}
	}
}
