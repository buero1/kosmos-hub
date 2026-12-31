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

namespace {
	define( 'ABSPATH', __DIR__ );
	function __( $message, $domain ) { return $message; }
	function get_option( $name ) { return $GLOBALS['rcb_options'][ $name ] ?? false; }
	function sanitize_option( $name, $value ) { return 'rcb_description' === $name ? trim( $value ) : $value; }
	function check( $condition, $message ) {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	require __DIR__ . '/../wordpress-plugin/src/Abilities/RealCookieBanner.php';
	$class = \KosmosBridge\Abilities\RealCookieBanner::class;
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
	echo "Bridge Real Cookie Banner import contracts passed.\n";
}
