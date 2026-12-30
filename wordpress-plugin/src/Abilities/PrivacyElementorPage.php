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
		return did_action( 'elementor/loaded' ) && class_exists( '\Elementor\Core\Files\CSS\Post' );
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

	public static function replace( $id, $template, $expected_revision, $run_key, callable $switch ) {
		if ( ! self::supported() || ! shortcode_exists( 'rcb-consent' ) ) {
			return new \WP_Error( 'rcb_privacy_dependencies', 'Elementor oder die Real-Cookie-Banner-Shortcodes fehlen.', array( 'status' => 409 ) );
		}
		if ( null === self::template_variant( $template ) ) {
			return new \WP_Error( 'rcb_privacy_template', 'Die Datenschutzerklärungs-Vorlage entspricht nicht der freigegebenen Datei.', array( 'status' => 400 ) );
		}
		$parsed = json_decode( $template, true );
		$elements = wp_json_encode( $parsed['content'] );
		if ( ! is_string( $elements ) || empty( $parsed['content'] ) ) {
			return new \WP_Error( 'rcb_privacy_template', 'Die Elementor-Vorlage konnte nicht gelesen werden.', array( 'status' => 400 ) );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( wp_check_post_lock( $id ) ) {
			return new \WP_Error( 'rcb_privacy_conflict', 'Die Datenschutzseite ist gerade im WordPress-Editor geöffnet.', array( 'status' => 409 ) );
		}

		$current = self::snapshot( $id );
		$target = array( 'content' => '', 'elements' => array( $elements ), 'mode' => array( 'builder' ) );
		$backup = get_post_meta( $id, self::BACKUP, true );
		$revision = self::revision( $current );
		$same_run = is_array( $backup ) && ( $backup['run'] ?? '' ) === $run_key;
		$already_saved = $current === $target;
		if ( ! ( $already_saved && $same_run ) && ! hash_equals( $expected_revision, $revision ) ) {
			return new \WP_Error( 'rcb_privacy_conflict', 'Die Datenschutzseite wurde seit dem Start geändert. Bitte den Ablauf erneut prüfen.', array( 'status' => 409 ) );
		}
		if ( ! $already_saved ) {
			$backup = array( 'run' => $run_key, 'snapshot' => $current );
			update_post_meta( $id, self::BACKUP, wp_slash( $backup ) );
			if ( get_post_meta( $id, self::BACKUP, true ) !== $backup ) {
				return new \WP_Error( 'rcb_privacy_backup', 'Die Sicherung der Datenschutzseite konnte nicht bestätigt werden.', array( 'status' => 502 ) );
			}
		}
		try {
			if ( ! $already_saved && ! self::write( $id, $target ) ) {
				throw new \RuntimeException();
			}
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
			$result = new \WP_Error( 'rcb_privacy_save', 'Die Elementor-Seite konnte nicht sicher übernommen werden.', array( 'status' => 502 ) );
		}
		if ( $already_saved && ( ! $same_run || ! empty( $backup['complete'] ) ) ) {
			return $result;
		}
		try {
			$restored = self::write( $id, $backup['snapshot'] );
		} catch ( \Throwable $error ) {
			$restored = false;
		}
		if ( ! $restored ) {
			return new \WP_Error( 'rcb_privacy_rollback_failed', 'Die ursprüngliche Datenschutzseite konnte nicht bestätigt werden. Bitte die Website prüfen.', array( 'status' => 502 ) );
		}
		return $result;
	}

	private static function write( $id, $snapshot ) {
		$post = get_post( $id );
		if ( $post->post_content !== $snapshot['content'] &&
			is_wp_error( wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $snapshot['content'] ) ), true ) ) ) {
			return false;
		}
		foreach ( array( self::ELEMENTS => 'elements', self::MODE => 'mode' ) as $meta => $key ) {
			delete_post_meta( $id, $meta );
			foreach ( $snapshot[ $key ] as $value ) {
				add_post_meta( $id, $meta, wp_slash( $value ) );
			}
		}
		clean_post_cache( $id );
		\Elementor\Core\Files\CSS\Post::create( $id )->delete();
		delete_post_meta( $id, '_elementor_element_cache' );
		return self::snapshot( $id ) === $snapshot;
	}

	private static function check_public_page( $id ) {
		$url = add_query_arg( 'kosmos_privacy_check', wp_generate_uuid4(), get_permalink( $id ) );
		$response = wp_remote_get( $url, array(
			'timeout' => 12, 'redirection' => 0, 'limit_response_size' => 2097152,
			'headers' => array( 'Cache-Control' => 'no-cache' ),
		) );
		$html = html_entity_decode( wp_remote_retrieve_body( $response ), ENT_QUOTES, 'UTF-8' );
		return 200 === (int) wp_remote_retrieve_response_code( $response ) &&
			false !== strpos( $html, 'data-elementor-id="' . $id . '"' ) &&
			1 === preg_match( '~<a\b[^>]*href="#consent-change"[^>]*>\s*Privatsphäre-Einstellungen ändern\s*</a>~u', $html ) &&
			1 === preg_match( '~<a\b[^>]*href="#consent-history"[^>]*>\s*Historie der Privatsphäre-Einstellungen\s*</a>~u', $html );
	}
}
