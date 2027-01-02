<?php
namespace DevOwl\RealCookieBanner {
	final class Core {
		public static function getInstance() { return new self(); }
		public function getBanner() { return $this; }
		public function getCustomize() { return $this; }
		public function localizeIds() {
			return array( 'customizeIdsBanner' => array( 'settings' => array( 'body' => array( 'description' => 'rcb_description' ) ) ) );
		}
	}
}

namespace DevOwl\RealCookieBanner\settings {
	final class General {
		const SETTING_BANNER_ACTIVE = 'test_banner_active';
		public static function getInstance() { return new self(); }
		public function isBannerActive() { return get_option( self::SETTING_BANNER_ACTIVE ); }
	}
}

namespace KosmosBridge\Security {
	final class SiteAuth {
		public static function is_authenticated() { return true; }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	function __( $message, $domain ) { return $message; }
	function get_option( $name ) { return $GLOBALS['rcb_options'][ $name ] ?? false; }
	function sanitize_option( $name, $value ) { return 'rcb_description' === $name ? trim( $value ) : $value; }
	function update_option( $name, $value ) { $GLOBALS['rcb_options'][ $name ] = $value; }
	function add_option( $name, $value ) {
		if ( isset( $GLOBALS['rcb_options'][ $name ] ) ) { return false; }
		update_option( $name, $value );
		return true;
	}
	function delete_option( $name ) { unset( $GLOBALS['rcb_options'][ $name ] ); }
	function get_post( $id ) { return $id === 8 ? $GLOBALS['combined_legal_page'] : null; }
	function get_posts( $args ) {
		return $args['post_type'] === 'rcb-banner-link' ? array(
			(object) array( 'ID' => 101, 'post_status' => 'publish' ),
			(object) array( 'ID' => 102, 'post_status' => 'publish' ),
		) : array();
	}
	function get_post_meta( $id, $name, $single ) {
		return array( 'pageType' => $id === 101 ? 'legalNotice' : 'privacyPolicy', 'pageId' => 8 )[ $name ] ?? array();
	}
	function is_plugin_active( $plugin ) { return $GLOBALS['test_borlabs_active']; }
	function deactivate_plugins( $plugin, $silent, $network ) { $GLOBALS['test_borlabs_active'] = false; }
	function activate_plugin( $plugin, $redirect, $network ) { $GLOBALS['test_borlabs_active'] = true; }
	function is_multisite() { return false; }
	function wp_generate_uuid4() { return 'test'; }
	function home_url( $path ) { return 'https://example.test' . $path; }
	function rest_url() { return home_url( '/wp-json/' ); }
	function get_permalink( $id ) { return home_url( '/rechtliches/' ); }
	function add_query_arg( $key, $value, $url ) { return $url . '?' . $key . '=' . $value; }
	function wp_remote_get( $url, $args ) {
		if ( strpos( $url, '/?kosmos_banner_check' ) !== false && strpos( $url, '/wp-json/' ) === false && strpos( $url, '/rechtliches/' ) === false ) {
			$GLOBALS['test_home_timeout'] = $args['timeout'];
		}
		return strpos( $url, '/rechtliches/' ) !== false ? $GLOBALS['test_shared_status'] : 200;
	}
	function wp_remote_retrieve_response_code( $response ) { return $response; }
	function is_wp_error( $result ) { return $result instanceof WP_Error; }
	final class WP_Error {
		public $code;
		public function __construct( $code, $message, $data ) { $this->code = $code; }
	}
	function check( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	require __DIR__ . '/../wordpress-plugin/src/Abilities/RealCookieBanner.php';
	$class = \KosmosBridge\Abilities\RealCookieBanner::class;
	$prepare_settings = new ReflectionMethod( $class, 'settings_for_import' );
	$prepare_settings->setAccessible( true );
	$settings = array(
		'SETTING_OPERATOR_CONTACT_ADDRESS' => '',
		'SETTING_OPERATOR_CONTACT_EMAIL' => '',
		'SETTING_OPERATOR_CONTACT_PHONE' => '+49 1234',
		'SETTING_GCM_LIST_PURPOSES' => '',
		'SETTING_OPERATOR_CONTACT_FORM_ID' => 0,
	);
	$prepared = $prepare_settings->invoke( null, $settings );
	check( $prepared === array_diff_key( $settings, array(
		'SETTING_OPERATOR_CONTACT_ADDRESS' => true,
		'SETTING_OPERATOR_CONTACT_EMAIL' => true,
	) ), 'Leave site-specific contacts in place while preserving explicit contacts and other settings.' );
	$skip = new ReflectionMethod( $class, 'skip_matching_texts' );
	$skip->setAccessible( true );
	$verify = new ReflectionMethod( $class, 'only_matching_option_errors' );
	$verify->setAccessible( true );
	$GLOBALS['rcb_options'] = array( 'rcb_description' => 'Existing description', 'rcb_consent' => 'opt-in' );
	$template = array( 'settings' => array( 'SETTING_CONSENT' => 'opt-in' ), 'customizeBanner' => array( 'body' => array( 'description' => ' Existing description ' ) ) );
	$import = $template;
	$skip->invokeArgs( null, array( &$import ) );
	check( ! isset( $import['customizeBanner']['body']['description'] ), 'Skip values WordPress already holds in sanitized form.' );

	$options = array( 'SETTING_CONSENT' => 'rcb_consent' );
	$option_error = array( array( 'message' => 'Setting/Option <code>rcb_description</code> could not be updated. Skipped.' ) );
	check( $verify->invoke( null, $option_error, $template, $options ), 'Recognize a reported no-op when the expected value is already stored.' );
	check( ! $verify->invoke( null, array( array( 'message' => 'Google Maps blocker could not be created.' ) ), $template, $options ), 'Do not accept unrelated import errors.' );
	$GLOBALS['rcb_options']['rcb_description'] = 'Different description';
	check( ! $verify->invoke( null, $option_error, $template, $options ), 'Do not accept an option that failed to save.' );
	$import = $template;
	$skip->invokeArgs( null, array( &$import ) );
	check( isset( $import['customizeBanner']['body']['description'] ), 'Keep a real setting change in the import.' );
	require __DIR__ . '/../wordpress-plugin/src/Abilities/PrivacyElementorPage.php';
	$page = \KosmosBridge\Abilities\PrivacyElementorPage::class;
	$GLOBALS['combined_legal_page'] = (object) array(
		'post_type' => 'page', 'post_status' => 'publish', 'post_password' => '', 'post_content' => 'Impressum und Datenschutz',
	);
	$before = $page::snapshot( 8 );
	$request = array(
		'legalNotice' => 8, 'privacyPolicy' => 8,
		'privacyTemplate' => file_get_contents( __DIR__ . '/../server/app/templates/privacy_elementor_without_maps.json' ),
		'privacyRevision' => $page::revision( $before ), 'runKey' => str_repeat( 'b', 32 ),
	);
	$GLOBALS['rcb_options'][ $class::STATE ] = 'complete';
	$GLOBALS['test_borlabs_active'] = true;
	$GLOBALS['test_shared_status'] = 503;
	$result = $class::finish_privacy( $request );
	check( is_wp_error( $result ) && 'rcb_switch_reverted_privacy' === $result->code, 'Reject an unreachable shared page.' );
	check( $GLOBALS['test_borlabs_active'] && ! get_option( 'test_banner_active' ), 'Restore the banner state when the shared page check fails.' );
	check( $GLOBALS['test_home_timeout'] === 20, 'Use the standard homepage timeout by default.' );
	$GLOBALS['test_shared_status'] = 200;
	$result = $class::finish_privacy( $request + array( 'homeCheckTimeoutSeconds' => 45 ) );
	check( is_array( $result ) && $result['banner_active'] && ! $result['privacy_replaced'], 'Finish a shared page without applying the Elementor template.' );
	check( $result['links'] === array( 'legalNotice' => 8, 'privacyPolicy' => 8 ), 'Confirm both links on the same page.' );
	check( $page::snapshot( 8 ) === $before && ! $GLOBALS['test_borlabs_active'], 'Preserve the existing legal content and replace Borlabs.' );
	check( $GLOBALS['test_home_timeout'] === 45, 'Use the bounded override for the homepage request.' );
	check( is_wp_error( $class::finish_privacy( $request + array( 'homeCheckTimeoutSeconds' => 46 ) ) ), 'Reject a timeout above the supported maximum.' );
	echo "Bridge Real Cookie Banner import and shared page contracts passed.\n";
}
