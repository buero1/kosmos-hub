<?php
namespace Elementor\Core\Files\CSS {
	final class Post {
		public static function create( $id ) { return new self(); }
		public function delete() {}
	}
}

namespace Elementor {
	final class Plugin {
		public static $instance;
		public $elements_manager;
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	final class WP_Error {
		public $code;
		public function __construct( $code ) { $this->code = $code; }
	}
	final class WP_HTML_Processor {
		private $tags;
		private $index = -1;
		private function __construct( $html ) {
			$document = new DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET );
			$this->tags = $document->getElementsByTagName( '*' );
		}
		public static function create_full_parser( $html ) { return new self( $html ); }
		public function next_tag() { return ++$this->index < $this->tags->length; }
		private function current() { return $this->tags->item( $this->index ); }
		public function get_tag() { return strtoupper( $this->current()->tagName ); }
		public function get_attribute( $attribute ) { return $this->current()->getAttribute( $attribute ); }
		public function has_class( $class ) { return in_array( $class, preg_split( '/\s+/', $this->get_attribute( 'class' ) ), true ); }
		public function get_current_depth() {
			$depth = 0;
			for ( $node = $this->current(); $node instanceof DOMElement; $node = $node->parentNode ) {
				++$depth;
			}
			return $depth;
		}
	}
	function did_action( $action ) { return 1; }
	function shortcode_exists( $shortcode ) { return true; }
	function wp_check_post_lock( $id ) { return false; }
	function get_post( $id ) { return (object) array( 'ID' => $id, 'post_content' => $GLOBALS['content'] ); }
	function wp_update_post( $post, $error ) { throw new RuntimeException( 'Updating fallback would run unrelated WordPress post filters.' ); }
	function wp_slash( $value ) { return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
	function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
	function wp_json_encode( $value ) { return json_encode( $value ); }
	function get_post_meta( $id, $key, $single ) { $values = $GLOBALS['meta'][ $key ] ?? array(); return $single ? ( $values[0] ?? '' ) : $values; }
	function sanitize_meta( $key, $value, $object_type, $subtype ) {
		if ( '_elementor_data' === $key && isset( $GLOBALS['editor_sanitizer'] ) ) {
			$value = $GLOBALS['editor_sanitizer']( $value );
		}
		return '_elementor_data' === $key && is_string( $value ) && strlen( $value ) > 10000
			? str_replace( '<br>', '<br />', $value ) : $value;
	}
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $key ] = array( sanitize_meta( $key, wp_unslash( $value ), 'post', 'page' ) ); }
	function add_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $key ][] = sanitize_meta( $key, wp_unslash( $value ), 'post', 'page' ); }
	function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $key ] ); }
	function clean_post_cache( $id ) {}
	function get_permalink( $id ) { return 'https://example.test/datenschutz/'; }
	function wp_generate_uuid4() { return 'test'; }
	function add_query_arg( $key, $value, $url ) { return $url; }
	function wp_remote_get( $url, $args ) { check( 20 === $args['timeout'], 'Allow slow uncached privacy requests.' ); return $GLOBALS['public_html']; }
	function wp_remote_retrieve_response_code( $response ) { return 200; }
	function wp_remote_retrieve_body( $response ) { return $response; }
	function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

	require __DIR__ . '/../wordpress-plugin/src/Abilities/PrivacyElementorPage.php';
	$template = file_get_contents( __DIR__ . '/../server/app/templates/privacy_elementor_template.json' );
	$without_maps = file_get_contents( __DIR__ . '/../server/app/templates/privacy_elementor_without_maps.json' );
	$page = \KosmosBridge\Abilities\PrivacyElementorPage::class;
	\Elementor\Plugin::$instance = new \Elementor\Plugin();
	\Elementor\Plugin::$instance->elements_manager = new class {
		public function get_element_types( $name ) { return empty( $GLOBALS['containers_disabled'] ) ? new stdClass() : null; }
	};
	check( $page::template_variant( $template ) === 'with_maps', 'Recognize the approved Google Maps template.' );
	check( $page::template_variant( $without_maps ) === 'without_maps', 'Recognize the approved template without Google Maps.' );
	$GLOBALS['content'] = '<p>Previous privacy text.</p>';
	$GLOBALS['meta'] = array( '_elementor_data' => array( '[{"old":"escaped \\ value"}]' ), '_wp_page_template' => array( 'default' ) );
	$before = $page::snapshot( 62 );
	$revision = $page::revision( $before );
	$key = str_repeat( 'a', 32 );
	$success = static function ( $check ) { return $check() ? array( 'banner_active' => true ) : new WP_Error( 'check_failed' ); };
	$GLOBALS['containers_disabled'] = true;
	$result = $page::replace( 62, $template, $revision, $key, $success );
	check( $result->code === 'rcb_privacy_containers_disabled' && $page::snapshot( 62 ) === $before, 'Reject a container template when Elementor does not render containers.' );
	$GLOBALS['containers_disabled'] = false;
	$result = $page::replace( 62, $template, str_repeat( 'b', 64 ), $key, $success );
	check( $result->code === 'rcb_privacy_conflict' && $page::snapshot( 62 ) === $before, 'Changed page must be protected.' );
	$result = $page::replace( 62, $template . ' ', $revision, $key, $success );
	check( $result->code === 'rcb_privacy_template' && $page::snapshot( 62 ) === $before, 'Unexpected template must be rejected.' );
	$GLOBALS['meta']['_elementor_data'] = array( wp_json_encode( array( str_repeat( 'x', 10001 ) . '<br>' ) ) );
	$legacy = $page::snapshot( 62 );
	$result = $page::replace( 62, $template, $page::revision( $legacy ), $key, $success );
	check( $result->code === 'rcb_privacy_rollback_unsafe' && $page::snapshot( 62 ) === $legacy, 'Protect existing metadata that WordPress would change during rollback.' );
	$GLOBALS['meta']['_elementor_data'] = $before['elements'];
	$change = '<a class="rcb-sc-link rcb-sc-link-change" href="/datenschutz/#consent-change"><span>Privatsphäre-Einstellungen ändern</span></a>';
	$history = '<a href="#consent-history" class="rcb-sc-link-history rcb-sc-link">Historie der Privatsphäre-Einstellungen</a>';
	$GLOBALS['public_html'] = '<main data-elementor-id="62">' . $change . '</main><footer>' . $history . '</footer>';
	$result = $page::replace( 62, $template, $revision, $key, $success );
	check( $result->code === 'check_failed' && $page::snapshot( 62 ) === $before, 'Failed switch must restore both the builder data and original text.' );
	$GLOBALS['public_html'] = '<main data-elementor-id="62">' . $change . $history . '</main>';
	$result = $page::replace( 62, $template, $revision, $key, $success );
	check( $result['privacy_page'] === 62 && $result['privacy_replaced'] === true, 'Keep the existing public page.' );
	$encoded_template = wp_json_encode( json_decode( $template, true )['content'] );
	check( get_post_meta( 62, '_elementor_data', true ) === sanitize_meta( '_elementor_data', $encoded_template, 'post', 'page' ), 'Verify the sanitized value that WordPress stores.' );
	check( get_post_meta( 62, '_wp_page_template', true ) === 'default', 'Keep the existing page template.' );
	check( $GLOBALS['content'] === $before['content'], 'Keep the classic WordPress fallback untouched.' );
	check( get_post_meta( 62, $page::BACKUP, true )['snapshot'] === $before, 'Keep the original page backup.' );
	$result = $page::replace( 62, $template, $revision, $key, $success );
	check( $result['privacy_replaced'] === true, 'Same confirmed run may be safely checked again.' );
	$result = $page::replace( 62, $without_maps, $page::revision( $page::snapshot( 62 ) ), str_repeat( 'c', 32 ), $success );
	check( $result['privacy_replaced'] === true, 'The template without Maps keeps the page ID and consent links.' );
	$wordpress = getenv( 'BRIDGE_WORDPRESS_ROOT' );
	if ( $wordpress ) {
		$includes = $wordpress . '/wp-includes';
		require $includes . '/class-wp-token-map.php';
		require $includes . '/utf8.php';
		spl_autoload_register( static function ( $class ) use ( $includes ) {
			if ( 0 === strpos( $class, 'WP_HTML_' ) ) {
				require $includes . '/html-api/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
			}
		} );
		require $includes . '/html-api/html5-named-character-references.php';

		$legacy_html = '<p style="color: red ;"><br /><a target="_blank" rel="noopener" href="/privacy/">Text</a></p>';
		$canonical_html = '<p style="color:red"><br><a rel="noopener" target="_blank" href="/privacy/">Text</a></p>';
		$document = static function ( $html ) {
			return wp_json_encode( array( array( 'settings' => array( 'editor' => $html ) ) ) );
		};
		$original_data = $document( $legacy_html );
		$normalized_data = $document( $canonical_html );
		$GLOBALS['editor_sanitizer'] = static function ( $value ) use ( $original_data, $normalized_data ) {
			return $value === $original_data ? $normalized_data : $value;
		};
		$GLOBALS['meta']['_elementor_data'] = array( $original_data );
		$original = $page::snapshot( 62 );
		$GLOBALS['public_html'] = '<main data-elementor-id="62">' . $change . '</main>';
		$result = $page::replace( 62, $template, $page::revision( $original ), str_repeat( 'd', 32 ), $success );
		check( $result->code === 'check_failed', 'Equivalent markup can progress to the public-page check.' );
		check( get_post_meta( 62, '_elementor_data', true ) === $normalized_data, 'Rollback restores the verified equivalent markup.' );
		check( get_post_meta( 62, $page::BACKUP, true )['snapshot'] === $original, 'Keep the original markup in the backup on rollback.' );

		$GLOBALS['meta']['_elementor_data'] = array( $original_data );
		$GLOBALS['public_html'] = '<main data-elementor-id="62">' . $change . $history . '</main>';
		$result = $page::replace( 62, $template, $page::revision( $original ), str_repeat( 'e', 32 ), $success );
		check( $result['privacy_replaced'] === true, 'Equivalent markup must not block a verified switch.' );

		foreach ( array(
			str_replace( 'color:red', 'color:blue', $canonical_html ),
			str_replace( '/privacy/', '/other/', $canonical_html ),
			str_replace( '>Text<', '>Other<', $canonical_html ),
		) as $unsafe_html ) {
			$unsafe_data = $document( $unsafe_html );
			$GLOBALS['editor_sanitizer'] = static function ( $value ) use ( $original_data, $unsafe_data ) {
				return $value === $original_data ? $unsafe_data : $value;
			};
			$GLOBALS['meta']['_elementor_data'] = array( $original_data );
			$result = $page::replace( 62, $template, $page::revision( $original ), str_repeat( 'f', 32 ), $success );
			check( $result->code === 'rcb_privacy_rollback_unsafe' && $page::snapshot( 62 ) === $original, 'Reject changed CSS values, links, or text before writing.' );
		}
		unset( $GLOBALS['editor_sanitizer'] );
	}

	echo "Bridge privacy-page contracts passed.\n";
}
