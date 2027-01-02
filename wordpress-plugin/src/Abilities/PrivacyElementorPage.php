<?php
namespace KosmosBridge\Abilities;

defined( 'ABSPATH' ) || exit;

final class PrivacyElementorPage {
	const TEMPLATE_SHA256 = 'f529b1fce16383d2b92789e8da7ddc9e24d776ff4bff0c06adeacde683415ef2';
	const TEMPLATE_WITHOUT_MAPS_SHA256 = '1efca0a0a4efda8c348442dae1025088058dcc1828c18d5b696bc2a8784c298b';
	const BACKUP = '_kosmos_bridge_privacy_page_backup';
	const ELEMENTS = '_elementor_data';
	const MODE = '_elementor_edit_mode';

	public static function supported() {
		return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Core\Files\CSS\Post' ) &&
			class_exists( '\WP_HTML_Processor' ) && method_exists( '\WP_HTML_Processor', 'create_full_parser' );
	}

	public static function supports_containers() {
		return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Plugin' ) &&
			null !== \Elementor\Plugin::$instance->elements_manager->get_element_types( 'container' );
	}

	public static function snapshot( $id ) {
		$post = get_post( $id );
		return array(
			'content' => $post->post_content,
			'elements' => get_post_meta( $id, self::ELEMENTS, false ),
			'mode' => get_post_meta( $id, self::MODE, false ),
		);
	}

	public static function revision( $snapshot ) {
		return hash( 'sha256', serialize( $snapshot ) );
	}

	public static function template_variant( $template ) {
		if ( ! is_string( $template ) || strlen( $template ) > 262144 ) {
			return null;
		}
		$hash = hash( 'sha256', $template );
		if ( hash_equals( self::TEMPLATE_SHA256, $hash ) ) {
			return 'with_maps';
		}
		return hash_equals( self::TEMPLATE_WITHOUT_MAPS_SHA256, $hash ) ? 'without_maps' : null;
	}

	private static function restorable_snapshot( $snapshot ) {
		if ( ! is_array( $snapshot ) || ! is_string( $snapshot['content'] ?? null ) ) {
			return false;
		}
		foreach ( array( 'elements', 'mode' ) as $key ) {
			if ( ! is_array( $snapshot[ $key ] ?? null ) ) {
				return false;
			}
			foreach ( $snapshot[ $key ] as $value ) {
				if ( ! is_string( $value ) ) {
					return false;
				}
			}
		}
		return true;
	}

	public static function replace( $id, $template, $expected_revision, $run_key, callable $switch ) {
		if ( ! self::supported() || ! shortcode_exists( 'rcb-consent' ) ) {
			return new \WP_Error( 'rcb_privacy_dependencies', 'Elementor oder die Real-Cookie-Banner-Shortcodes fehlen.', array( 'status' => 409 ) );
		}
		if ( null === self::template_variant( $template ) ) {
			return new \WP_Error( 'rcb_privacy_template', 'Die Datenschutzerklärungs-Vorlage entspricht nicht der freigegebenen Datei.', array( 'status' => 400 ) );
		}
		if ( ! self::supports_containers() ) {
			return new \WP_Error( 'rcb_privacy_containers_disabled', 'Elementor-Flexbox-Container sind auf dieser Website deaktiviert. Die Datenschutzvorlage benötigt Container.', array( 'status' => 409 ) );
		}
		$parsed = json_decode( $template, true );
		$elements = wp_json_encode( $parsed['content'] );
		if ( ! is_string( $elements ) || empty( $parsed['content'] ) ) {
			return new \WP_Error( 'rcb_privacy_template', 'Die Elementor-Vorlage konnte nicht gelesen werden.', array( 'status' => 400 ) );
		}
		// Elementor registers a metadata sanitizer in REST requests. Compare the
		// persisted document against the result of that same WordPress sanitizer.
		$sanitized = sanitize_meta( self::ELEMENTS, $elements, 'post', 'page' );
		$sanitized_elements = is_string( $sanitized ) ? json_decode( $sanitized, true ) : null;
		if ( ! is_array( $sanitized_elements ) || ! $sanitized_elements ) {
			return new \WP_Error( 'rcb_privacy_template', 'Elementor hat keine gültigen Elemente aus der Vorlage übernommen.', array( 'status' => 409 ) );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( wp_check_post_lock( $id ) ) {
			return new \WP_Error( 'rcb_privacy_conflict', 'Die Datenschutzseite ist gerade im WordPress-Editor geöffnet.', array( 'status' => 409 ) );
		}

		$current = self::snapshot( $id );
		// Elementor renders the document from post meta. Leave the classic WordPress fallback
		// untouched so save_post hooks and post-content filters cannot rewrite it during rollback.
		$target = array( 'content' => $current['content'], 'elements' => array( $sanitized ), 'mode' => array( 'builder' ) );
		$write_values = array_replace( $target, array( 'elements' => array( $elements ) ) );
		$backup = get_post_meta( $id, self::BACKUP, true );
		$revision = self::revision( $current );
		$same_run = is_array( $backup ) && ( $backup['run'] ?? '' ) === $run_key;
		$already_saved = $current === $target;
		if ( ! ( $already_saved && $same_run ) && ! hash_equals( $expected_revision, $revision ) ) {
			return new \WP_Error( 'rcb_privacy_conflict', 'Die Datenschutzseite wurde seit dem Start geändert. Bitte den Ablauf erneut prüfen.', array( 'status' => 409 ) );
		}
		if ( ! $already_saved ) {
			if ( ! self::restorable_snapshot( $current ) ) {
				return new \WP_Error( 'rcb_privacy_rollback_unsafe', 'Die vorhandenen Elementor-Daten haben ein Format, das die Bridge nicht exakt wiederherstellen kann. Die Datenschutzseite wurde nicht geändert.', array( 'status' => 409 ) );
			}
			$backup = array( 'run' => $run_key, 'snapshot' => $current );
			update_post_meta( $id, self::BACKUP, wp_slash( $backup ) );
			if ( get_post_meta( $id, self::BACKUP, true ) !== $backup ) {
				return new \WP_Error( 'rcb_privacy_backup', 'Die Sicherung der Datenschutzseite konnte nicht bestätigt werden.', array( 'status' => 502 ) );
			}
		}
		$checking = false;
		try {
			if ( ! $already_saved && ! self::write( $id, $write_values, $target ) ) {
				throw new \RuntimeException();
			}
			$checking = true;
			$result = $switch( static function () use ( $id ) {
				return self::check_public_page( $id );
			} );
			if ( ! is_wp_error( $result ) ) {
				if ( ! $already_saved || ( $same_run && empty( $backup['complete'] ) ) ) {
					$backup['complete'] = true;
					update_post_meta( $id, self::BACKUP, wp_slash( $backup ) );
				}
				return $result + array( 'privacy_page' => $id, 'privacy_url' => get_permalink( $id ), 'privacy_replaced' => true );
			}
		} catch ( \Throwable $error ) {
			$result = $checking
				? new \WP_Error( 'rcb_privacy_check_error', 'Die Abschlussprüfung der Datenschutzseite konnte nicht ausgeführt werden.', array( 'status' => 502 ) )
				: new \WP_Error( 'rcb_privacy_save_restored', 'Die Elementor-Daten konnten nicht gespeichert werden. Der ursprüngliche Inhalt ist bestätigt.', array( 'status' => 502 ) );
		}
		if ( $already_saved && ( ! $same_run || ! empty( $backup['complete'] ) ) ) {
			return $result;
		}
		try {
			$original = $backup['snapshot'] ?? null;
			$restored = self::restorable_snapshot( $original ) && hash_equals( $expected_revision, self::revision( $original ) )
				&& self::write( $id, $original, $original, true );
		} catch ( \Throwable $error ) {
			$restored = false;
		}
		if ( ! $restored ) {
			return new \WP_Error( 'rcb_privacy_rollback_failed', 'Die ursprüngliche Datenschutzseite konnte nicht bestätigt werden. Bitte die Website prüfen.', array( 'status' => 502 ) );
		}
		return $result;
	}

	private static function write( $id, $snapshot, $expected = null, $restoring = false ) {
		if ( get_post( $id )->post_content !== $snapshot['content'] ) {
			return false;
		}
		foreach ( array( self::ELEMENTS => 'elements', self::MODE => 'mode' ) as $meta => $key ) {
			$current = get_post_meta( $id, $meta, false );
			if ( $current === $snapshot[ $key ] ) {
				continue;
			}
			if ( count( $current ) === 1 && count( $snapshot[ $key ] ) === 1 ) {
				self::write_meta( $id, $meta, $snapshot[ $key ][0], true, $restoring );
				continue;
			}
			delete_post_meta( $id, $meta );
			foreach ( $snapshot[ $key ] as $value ) {
				self::write_meta( $id, $meta, $value, false, $restoring );
			}
		}
		clean_post_cache( $id );
		\Elementor\Core\Files\CSS\Post::create( $id )->delete();
		delete_post_meta( $id, '_elementor_element_cache' );
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $id );
		}
		return self::snapshot( $id ) === ( $expected ?? $snapshot );
	}

	private static function write_meta( $id, $meta, $value, $replace, $restoring ) {
		$write = $replace ? 'update_post_meta' : 'add_post_meta';
		if ( ! $restoring ) {
			$write( $id, $meta, wp_slash( $value ) );
			return;
		}

		// Restore only the exact value previously read from this page and verified
		// in the backup. The new template still uses normal metadata sanitization.
		$hook = 'sanitize_post_meta_' . $meta . '_for_page';
		$restore = static function () use ( $hook, $value, &$restore ) {
			remove_filter( $hook, $restore, PHP_INT_MAX );
			return $value;
		};
		add_filter( $hook, $restore, PHP_INT_MAX );
		try {
			$write( $id, $meta, wp_slash( $value ) );
		} finally {
			remove_filter( $hook, $restore, PHP_INT_MAX );
		}
	}

	private static function check_public_page( $id ) {
		$url = add_query_arg( 'kosmos_privacy_check', wp_generate_uuid4(), get_permalink( $id ) );
		$response = wp_remote_get( $url, array(
			'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 2097152,
			'headers' => array( 'Cache-Control' => 'no-cache' ),
		) );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		// Match the RCB links using their stable classes and fragments, even when a
		// theme or HTML optimizer changes the label markup or the relative URL.
		$tags = \WP_HTML_Processor::create_full_parser( wp_remote_retrieve_body( $response ) );
		if ( ! $tags ) {
			return false;
		}
		$seen = array();
		$depth = null;
		while ( $tags->next_tag() ) {
			$current_depth = $tags->get_current_depth();
			if ( null !== $depth && $current_depth <= $depth ) {
				break;
			}
			if ( null === $depth && (string) $id === $tags->get_attribute( 'data-elementor-id' ) ) {
				$depth = $current_depth;
			}
			if ( null === $depth || 'A' !== $tags->get_tag() ) {
				continue;
			}
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) ) {
				continue;
			}
			foreach ( array( 'change', 'history' ) as $action ) {
				if ( $tags->has_class( 'rcb-sc-link-' . $action ) && 'consent-' . $action === wp_parse_url( $href, PHP_URL_FRAGMENT ) ) {
					$seen[ $action ] = true;
				}
			}
		}
		return count( $seen ) === 2;
	}
}
