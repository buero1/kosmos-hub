<?php
namespace KosmosBridge\Abilities;

use DevOwl\RealCookieBanner\import\Export;
use DevOwl\RealCookieBanner\import\Import;
use DevOwl\RealCookieBanner\settings\General;
use DevOwl\RealCookieBanner\settings\CookieGroup;
use DevOwl\RealCookieBanner\templates\TemplateConsumers;
use KosmosBridge\Security\SiteAuth;

defined( 'ABSPATH' ) || exit;

class RealCookieBanner {
	const PREFLIGHT = 'kosmos-bridge/real-cookie-banner-preflight';
	const APPLY = 'kosmos-bridge/setup-real-cookie-banner';
	const SWITCH = 'kosmos-bridge/switch-real-cookie-banner';
	const FINISH_PRIVACY = 'kosmos-bridge/finish-borlabs-replacement';
	const BORLABS = 'borlabs-cookie/borlabs-cookie.php';
	const STATE = 'kosmos_bridge_real_cookie_banner_setup';
	const LOCK = 'kosmos_bridge_real_cookie_banner_setup_lock';
	const LINK_TYPE = 'rcb-banner-link';
	const TARGETS = array(
		'legalNotice' => array( 'impressum', 'legal-notice', 'imprint' ),
		'privacyPolicy' => array( 'datenschutzerklaerung', 'datenschutz', 'privacy-policy' ),
	);

	public static function definitions() {
		$selection = array(
			'legalNotice' => array( 'type' => 'integer', 'minimum' => 1 ),
			'privacyPolicy' => array( 'type' => 'integer', 'minimum' => 1 ),
		);
		return array(
			array(
				'name' => self::PREFLIGHT,
				'label' => 'Real Cookie Banner prüfen',
				'description' => 'Finds published legal pages and checks whether a fresh banner can be configured.',
				'category' => 'kosmos-bridge',
				'input_schema' => array( 'type' => 'object', 'properties' => $selection, 'additionalProperties' => false ),
				'meta' => self::meta( true ),
			),
			array(
				'name' => self::APPLY,
				'label' => 'Real Cookie Banner einrichten',
				'description' => 'Imports the Hub preset on a fresh installation and verifies its legal links.',
				'category' => 'kosmos-bridge',
				'input_schema' => array(
					'type' => 'object',
					'properties' => $selection + array(
						'template' => array( 'type' => 'string', 'maxLength' => 262144 ),
						'resume' => array( 'type' => 'boolean' ),
						'deferActivation' => array( 'type' => 'boolean' ),
					),
					'required' => array( 'legalNotice', 'privacyPolicy', 'template' ),
					'additionalProperties' => false,
				),
				'meta' => self::meta( false ),
			),
			array(
				'name' => self::FINISH_PRIVACY,
				'label' => 'Borlabs-Wechsel mit Datenschutzseite abschließen',
				'description' => 'Replaces the verified privacy page with the approved Elementor template and switches the banner.',
				'category' => 'kosmos-bridge',
				'input_schema' => array(
					'type' => 'object',
					'properties' => $selection + array(
						'privacyTemplate' => array( 'type' => 'string', 'maxLength' => 262144 ),
						'privacyRevision' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
					'enablePrivacyContainers' => array( 'type' => 'boolean' ),
						'homeCheckTimeoutSeconds' => array( 'type' => 'integer', 'minimum' => 20, 'maximum' => 45 ),
						'runKey' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$' ),
					),
					'required' => array( 'legalNotice', 'privacyPolicy', 'privacyTemplate', 'privacyRevision', 'runKey' ),
					'additionalProperties' => false,
				),
				'meta' => self::meta( false ),
			),
			array(
				'name' => self::SWITCH,
				'label' => 'Real Cookie Banner einschalten',
				'description' => 'Activates the verified banner, optionally replacing active Borlabs after the site checks.',
				'category' => 'kosmos-bridge',
				'input_schema' => array(
					'type' => 'object',
					'properties' => $selection + array( 'replaceBorlabs' => array( 'type' => 'boolean' ) ),
					'required' => array( 'legalNotice', 'privacyPolicy', 'replaceBorlabs' ),
					'additionalProperties' => false,
				),
				'meta' => self::meta( false ),
			),
		);
	}

	private static function meta( $readonly ) {
		return array(
			'public' => true,
			'show_in_rest' => true,
			'annotations' => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => true ),
		);
	}

	public static function authorized() {
		return SiteAuth::is_authenticated();
	}

	public static function preflight( $input = array() ) {
		if ( ! self::authorized() ) {
			return self::error( 'rcb_forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		$pages = array();
		$matches = array_fill_keys( array_keys( self::TARGETS ), array() );
		$privacy_id = (int) get_option( 'wp_page_for_privacy_policy' );
		foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => false ) ) as $post ) {
			$id = (int) $post->ID;
			if ( '' !== $post->post_password ) {
				continue;
			}
			$pages[ $id ] = array( 'id' => $id, 'title' => $post->post_title, 'url' => get_permalink( $post ) );
			foreach ( self::TARGETS as $type => $slugs ) {
				if ( in_array( $post->post_name, $slugs, true ) || ( 'privacyPolicy' === $type && $id === $privacy_id ) ) {
					$matches[ $type ][] = $id;
				}
			}
		}
		$selected = array();
		foreach ( $matches as $type => $ids ) {
			$preferred = $input[ $type ] ?? ( count( $ids ) === 1 ? $ids[0] : 0 );
			$selected[ $type ] = isset( $pages[ $preferred ] ) ? $preferred : 0;
		}
		$state = get_option( self::STATE, '' );
		$status = 'ready';
		if ( 'complete' === $state ) {
			$status = 'complete';
			foreach ( self::existing_links() as $link ) {
				$type = get_post_meta( $link->ID, 'pageType', true );
				$id = (int) get_post_meta( $link->ID, 'pageId', true );
				if ( isset( self::TARGETS[ $type ], $pages[ $id ] ) && ! isset( $input[ $type ] ) ) {
					$selected[ $type ] = $id;
				}
			}
		} elseif ( 'started' === $state ) {
			$status = 'interrupted';
		} elseif ( class_exists( General::class ) && ! self::is_fresh() ) {
			$status = 'configured';
		}
		$privacy_target = $selected['privacyPolicy'];
		return array(
			'status' => $status,
			'pages' => array_values( $pages ),
			'selected' => $selected,
			'resume_supported' => true,
			'switch_supported' => true,
			'shared_legal_page_supported' => true,
			'banner_active' => class_exists( General::class ) && (bool) General::getInstance()->isBannerActive(),
			'activation_blocked' => self::borlabs_active(),
			'privacy_replacement_supported' => PrivacyElementorPage::supported(),
			'privacy_containers_supported' => PrivacyElementorPage::supports_containers(),
			'privacy_container_activation_supported' => true,
			'privacy_revision' => $privacy_target ? PrivacyElementorPage::revision( PrivacyElementorPage::snapshot( $privacy_target ) ) : null,
			'privacy_variants' => array( 'with_maps', 'without_maps' ),
			'configured_maps_variant' => 'complete' === $status ? self::configured_maps_variant() : null,
		);
	}

	private static function existing_links() {
		return get_posts( array(
			'post_type' => self::LINK_TYPE,
			'post_status' => 'any',
			'numberposts' => -1,
			'suppress_filters' => false,
		) );
	}

	private static function is_fresh() {
		if ( General::getInstance()->isBannerActive() ) {
			return false;
		}
		foreach ( get_posts( array( 'post_type' => array( 'rcb-cookie', 'rcb-blocker' ), 'post_status' => 'any', 'numberposts' => -1, 'suppress_filters' => false ) ) as $post ) {
			if ( 'rcb-cookie' !== $post->post_type || 'real-cookie-banner' !== $post->post_name ) {
				return false;
			}
		}
		$customize = \DevOwl\RealCookieBanner\Core::getInstance()->getBanner()->getCustomize();
		$ids = $customize->localizeIds()['customizeIdsBanner']['settings'];
		foreach ( $ids as $settings ) {
			foreach ( $settings as $option ) {
				$default = $customize->getSetting( $option, false );
				$value = get_option( $option, $default );
				if ( is_string( $value ) && is_string( $default ) ) {
					$value = preg_replace( '~<br\s*/?>~i', '<br>', $value );
					$default = preg_replace( '~<br\s*/?>~i', '<br>', $default );
				}
				if ( $value != $default ) {
					return false;
				}
			}
		}
		if ( class_exists( CookieGroup::class ) && method_exists( CookieGroup::class, 'hasNonDefault' ) &&
			CookieGroup::getInstance()->hasNonDefault() ) {
			return false;
		}
		$seen = array();
		foreach ( self::existing_links() as $link ) {
			$type = get_post_meta( $link->ID, 'pageType', true );
			$page_id = (int) get_post_meta( $link->ID, 'pageId', true );
			$default_id = 'privacyPolicy' === $type ? (int) General::getInstance()->getDefaultPrivacyPolicy() : 0;
			if ( ! isset( self::TARGETS[ $type ] ) || isset( $seen[ $type ] ) || $page_id !== $default_id ||
				get_post_meta( $link->ID, 'isExternalUrl', true ) || ! get_post_meta( $link->ID, 'hideCookieBanner', true ) ||
				(int) $link->menu_order !== ( 'privacyPolicy' === $type ? 0 : 1 ) ) {
				return false;
			}
			$seen[ $type ] = true;
		}
		return true;
	}

	public static function apply( $input ) {
		if ( ! self::authorized() ) {
			return self::error( 'rcb_forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		if ( ! add_option( self::LOCK, 'running', '', false ) ) {
			return self::error( 'rcb_busy', 'Auf dieser Website läuft bereits eine Banner-Einrichtung.', 409 );
		}
		try {
			return self::apply_locked( $input );
		} finally {
			delete_option( self::LOCK );
		}
	}

	private static function apply_locked( $input ) {
		if ( ! class_exists( Import::class ) || ! class_exists( General::class ) || ! post_type_exists( self::LINK_TYPE ) ) {
			return self::error( 'rcb_unavailable', 'Der Real-Cookie-Banner-Importer ist nicht verfügbar.', 409 );
		}
		$template_json = $input['template'] ?? null;
		$template = is_string( $template_json ) && strlen( $template_json ) <= 262144 ? json_decode( $template_json, true ) : null;
		$links = array();
		foreach ( is_array( $template['bannerLinks'] ?? null ) ? $template['bannerLinks'] : array() as $link ) {
			$type = $link['metas']['pageType'] ?? '';
			if ( ! is_string( $type ) || ! isset( self::TARGETS[ $type ] ) || isset( $links[ $type ] ) ) {
				return self::error( 'rcb_template_invalid', 'Die Vorlage muss genau ein Impressum und eine Datenschutzerklärung enthalten.', 400 );
			}
			$links[ $type ] = $link;
		}
		if ( count( $links ) !== 2 || ! is_array( $template['settings'] ?? null ) ||
			! is_array( $template['cookieGroups'] ?? null ) || ! is_array( $template['cookies'] ?? null ) ||
			! is_array( $template['blocker'] ?? null ) || ! is_array( $template['customizeBanner'] ?? null ) ) {
			return self::error( 'rcb_template_invalid', 'Die Real-Cookie-Banner-Vorlage ist unvollständig.', 400 );
		}
		$template['settings'] = self::settings_for_import( $template['settings'] );
		$targets = array();
		foreach ( self::TARGETS as $type => $slugs ) {
			$id = $input[ $type ] ?? 0;
			$post = is_int( $id ) && $id > 0 ? get_post( $id ) : null;
			if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return self::error( 'rcb_invalid_page', 'Beide Zielseiten müssen veröffentlicht und öffentlich erreichbar sein.', 409 );
			}
			$targets[ $type ] = $id;
		}
		if ( 'complete' === get_option( self::STATE ) && self::verify_links( $targets ) ) {
			return self::result( $targets );
		}
		$resume = true === ( $input['resume'] ?? false );
		if ( $resume && ( 'started' !== get_option( self::STATE ) || ! self::can_resume( $template, $targets ) ) ) {
			return self::error( 'rcb_resume_mismatch', 'Teilimport und Vorlage konnten nicht sicher abgeglichen werden.', 409 );
		}
		if ( ! $resume && ( get_option( self::STATE ) || ! self::is_fresh() ) ) {
			return self::error( 'rcb_already_configured', 'Vorhandene oder teilweise importierte Einstellungen wurden beibehalten.', 409 );
		}
		if ( $resume && ! empty( $input['deferActivation'] ) ) {
			$variant = in_array( 'google-maps', array_column( $template['cookies'], 'post_name' ), true ) ? 'with_maps' : 'without_maps';
			if ( $variant !== self::configured_maps_variant() ) {
				return self::error( 'rcb_privacy_variant_mismatch', 'Die Auswahl zu Google Maps passt nicht zum vorhandenen Teilimport.', 409 );
			}
		}
		$default_service = null;
		if ( ! self::find_content( 'rcb-cookie', 'real-cookie-banner' ) ) {
			// RCB skips its own service in JSON imports and normally adds it on
			// the first visit to its admin page. Use its standard service template here.
			if ( ! class_exists( TemplateConsumers::class ) || ! class_exists( CookieGroup::class ) ) {
				return self::error( 'rcb_service_unavailable', 'Die Standardvorlage für den Dienst Real Cookie Banner ist nicht verfügbar.', 409 );
			}
			$templates = TemplateConsumers::getCurrentServiceConsumer()->retrieveBy( 'identifier', 'real-cookie-banner', true );
			$default_service = $templates[0] ?? null;
			if ( ! $default_service ) {
				return self::error( 'rcb_service_unavailable', 'Die Standardvorlage für den Dienst Real Cookie Banner konnte nicht geladen werden.', 502 );
			}
		}
		if ( ! $resume && ( ! self::is_fresh() || ! add_option( self::STATE, 'started', '', false ) ) ) {
			return self::error( 'rcb_already_configured', 'Vorhandene oder teilweise importierte Einstellungen wurden beibehalten.', 409 );
		}

		if ( ! $resume && ! self::map_default_groups( $template ) ) {
			return self::error( 'rcb_groups_failed', 'Die Standard-Servicegruppen konnten nicht eindeutig zugeordnet werden.', 502 );
		}

		// The vendor importer deliberately clears source-site page IDs. Keep its legal links out
		// of the import and apply the validated target IDs through WordPress post meta instead.
		unset( $template['bannerLinks'] );
		$site_url = wp_parse_url( home_url() );
		if ( empty( $site_url['host'] ) || empty( $site_url['scheme'] ) ) {
			return self::error( 'rcb_invalid_site_url', 'Die WordPress-Website-Adresse ist ungültig.', 409 );
		}
		$host = $site_url['host'];
		$origin = $site_url['scheme'] . '://' . $host . ( isset( $site_url['port'] ) ? ':' . $site_url['port'] : '' );
		foreach ( $template['cookies'] as &$service ) {
			if ( ! isset( $service['metas']['technicalDefinitions'] ) || ! is_array( $service['metas']['technicalDefinitions'] ) ) {
				continue;
			}
			foreach ( $service['metas']['technicalDefinitions'] as &$definition ) {
				$definition['host'] = strtr( $definition['host'] ?? '', array(
					'__KOSMOS_SITE_HOST__' => $host,
					'__KOSMOS_SITE_ORIGIN__' => $origin,
				) );
			}
			unset( $definition );
		}
		unset( $service );
		$enable_banner = ! empty( $template['settings']['SETTING_BANNER_ACTIVE'] ) && ! self::borlabs_active() && empty( $input['deferActivation'] );
		if ( ! $resume ) {
			$template['settings']['SETTING_BANNER_ACTIVE'] = false;
			$expected_import = $template;
			self::skip_matching_texts( $template );
			$importer = Import::instance( $template );
			$importer->setCookieStatus( 'keep' );
			$importer->setCookieSkipExisting( true );
			$importer->setBlockerStatus( 'keep' );
			$importer->setBlockerSkipExisting( true );
			$importer->setTcfVendorConfigurationStatus( 'keep' );
			$importer->import();
			$errors = array_filter( $importer->getMessages(), static function ( $message ) {
				return 'error' === ( $message['severity'] ?? '' );
			} );
			if ( $errors && ( ! self::only_matching_option_errors( $errors, $expected_import, $importer->optionsMap( true ) ) ||
				! self::can_resume( $expected_import, $targets ) ) ) {
				return self::error( 'rcb_import_failed', 'Real Cookie Banner hat beim Import einen Fehler gemeldet. Bitte die teilweise Einrichtung prüfen.', 502 );
			}
		}

		if ( $default_service && ! self::find_content( 'rcb-cookie', 'real-cookie-banner' ) ) {
			$essential_id = CookieGroup::getInstance()->getEssentialGroupId();
			if ( ! $essential_id ) {
				return self::error( 'rcb_service_failed', 'Die essenzielle Servicegruppe konnte nicht gefunden werden.', 502 );
			}
			TemplateConsumers::getInstance()->createFromTemplate(
				$default_service, array( CookieGroup::TAXONOMY_NAME => $essential_id )
			);
		}
		foreach ( array( 'rcb-cookie' => 'cookies', 'rcb-blocker' => 'blocker' ) as $post_type => $key ) {
			foreach ( $template[ $key ] as $entry ) {
				if ( ! self::find_content( $post_type, $entry['post_name'] ?? '' ) ) {
					return self::error( 'rcb_content_failed', 'Mindestens ein Dienst oder Content Blocker ist nach dem Import nicht vorhanden.', 502 );
				}
			}
		}

		$existing = array();
		foreach ( self::existing_links() as $link ) {
			$existing[ get_post_meta( $link->ID, 'pageType', true ) ] = $link->ID;
		}
		foreach ( $targets as $type => $page_id ) {
			$link = $links[ $type ];
			$record = array(
				'post_type' => self::LINK_TYPE,
				'post_title' => sanitize_text_field( $link['post_title'] ?? $type ),
				'post_status' => 'publish',
				'meta_input' => array(
					'pageType' => $type,
					'pageId' => $page_id,
					'isExternalUrl' => false,
					'externalUrl' => '',
					'hideCookieBanner' => ! empty( $link['metas']['hideCookieBanner'] ),
					'isTargetBlank' => ! empty( $link['metas']['isTargetBlank'] ),
				),
			);
			if ( isset( $existing[ $type ] ) ) {
				$record['ID'] = $existing[ $type ];
			}
			if ( is_wp_error( wp_insert_post( wp_slash( $record ), true ) ) ) {
				return self::error( 'rcb_link_failed', 'Ein Bannerlink konnte nicht gespeichert werden.', 502 );
			}
		}
		if ( ! self::verify_links( $targets ) ) {
			return self::error( 'rcb_link_failed', 'Die gespeicherten Bannerlinks konnten nicht verifiziert werden.', 502 );
		}
		update_option( General::SETTING_BANNER_ACTIVE, $enable_banner );
		if ( (bool) General::getInstance()->isBannerActive() !== $enable_banner ) {
			return self::error( 'rcb_banner_failed', 'Der Status des Banners konnte nicht verifiziert werden.', 502 );
		}
		update_option( self::STATE, 'complete', false );
		return self::result( $targets );
	}

	public static function switch_banner( $input ) {
		if ( ! self::authorized() ) {
			return self::error( 'rcb_forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		if ( ! add_option( self::LOCK, 'running', '', false ) ) {
			return self::error( 'rcb_busy', 'Auf dieser Website läuft bereits eine Banner-Einrichtung.', 409 );
		}
		try {
			return self::switch_locked( $input );
		} finally {
			delete_option( self::LOCK );
		}
	}

	public static function finish_privacy( $input ) {
		if ( ! self::authorized() ) {
			return self::error( 'rcb_forbidden', 'Ein authentifizierter Kosmos Hub ist erforderlich.', 403 );
		}
		$targets = array_intersect_key( $input, self::TARGETS );
		if ( count( $targets ) !== 2 ||
			'complete' !== get_option( self::STATE ) || ! class_exists( General::class ) || ! self::verify_links( $targets ) ) {
			return self::error( 'rcb_switch_unverified', 'Die Bannerlinks müssen vor der Umschaltung verifiziert sein.', 409 );
		}
		foreach ( $targets as $id ) {
			$post = is_int( $id ) ? get_post( $id ) : null;
			if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return self::error( 'rcb_invalid_page', 'Beide Zielseiten müssen öffentlich erreichbar sein.', 409 );
			}
		}
		if ( ! is_string( $input['privacyRevision'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $input['privacyRevision'] ) ||
			! is_string( $input['runKey'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $input['runKey'] ) ) {
			return self::error( 'rcb_privacy_input', 'Die Datenschutz-Vorprüfung fehlt oder ist ungültig.', 400 );
		}
		$home_timeout = $input['homeCheckTimeoutSeconds'] ?? 20;
		if ( ! is_int( $home_timeout ) || $home_timeout < 20 || $home_timeout > 45 ) {
			return self::error( 'rcb_privacy_input', 'Die Wartezeit für die Startseiten-Prüfung ist ungültig.', 400 );
		}
		if ( ! add_option( self::LOCK, 'running', '', false ) ) {
			return self::error( 'rcb_busy', 'Auf dieser Website läuft bereits eine Banner-Einrichtung.', 409 );
		}
		try {
			$variant = PrivacyElementorPage::template_variant( $input['privacyTemplate'] ?? null );
			if ( null === $variant ) {
				return self::error( 'rcb_privacy_template', 'Die Datenschutzerklärungs-Vorlage entspricht keiner freigegebenen Variante.', 400 );
			}
			if ( $variant !== self::configured_maps_variant() ) {
				return self::error( 'rcb_privacy_variant_mismatch', 'Die Datenschutzerklärung und die Google-Maps-Einstellungen in Real Cookie Banner passen nicht zusammen.', 409 );
			}
			if ( $targets['legalNotice'] === $targets['privacyPolicy'] ) {
				$id = $targets['privacyPolicy'];
				$revision = $input['privacyRevision'];
				if ( ! hash_equals( $revision, PrivacyElementorPage::revision( PrivacyElementorPage::snapshot( $id ) ) ) ) {
					return self::error( 'rcb_privacy_conflict', 'Die gemeinsame Rechtstext-Seite wurde seit dem Start geändert. Bitte den Ablauf erneut prüfen.', 409 );
				}
				$result = self::switch_locked( $targets + array( 'replaceBorlabs' => true ), static function () use ( $id, $revision ) {
					$response = wp_remote_get( add_query_arg( 'kosmos_banner_check', wp_generate_uuid4(), get_permalink( $id ) ), array(
						'timeout' => 12,
						'redirection' => 2,
						'limit_response_size' => 524288,
						'headers' => array( 'Cache-Control' => 'no-cache' ),
					) );
					return 200 === (int) wp_remote_retrieve_response_code( $response ) &&
						hash_equals( $revision, PrivacyElementorPage::revision( PrivacyElementorPage::snapshot( $id ) ) );
				}, $home_timeout );
				return is_wp_error( $result ) ? $result : $result + array( 'privacy_page' => $id, 'privacy_replaced' => false );
			}
			if ( true === ( $input['enablePrivacyContainers'] ?? false ) ) {
				return self::enable_privacy_containers( $targets['privacyPolicy'], $input['privacyRevision'] );
			}
			return PrivacyElementorPage::replace(
				$targets['privacyPolicy'], $input['privacyTemplate'] ?? null, $input['privacyRevision'], $input['runKey'],
				static function ( $check ) use ( $targets, $home_timeout ) {
					return self::switch_locked( $targets + array( 'replaceBorlabs' => true ), $check, $home_timeout );
				}
			);
		} finally {
			delete_option( self::LOCK );
		}
	}

	private static function enable_privacy_containers( $page_id, $revision ) {
		if ( ! hash_equals( $revision, PrivacyElementorPage::revision( PrivacyElementorPage::snapshot( $page_id ) ) ) ) {
			return self::error( 'rcb_privacy_conflict', 'Die Datenschutzseite wurde seit dem Start geändert. Bitte den Ablauf erneut prüfen.', 409 );
		}
		if ( ! PrivacyElementorPage::supported() || ! class_exists( '\Elementor\Plugin' ) ) {
			return self::error( 'rcb_privacy_dependencies', 'Elementor ist für die Datenschutzvorlage nicht verfügbar.', 409 );
		}
		if ( PrivacyElementorPage::supports_containers() ) {
			return array( 'status' => 'containers_configured', 'privacy_page' => $page_id );
		}
		$manager = \Elementor\Plugin::$instance->experiments;
		if ( ! is_callable( array( $manager, 'set_feature_state' ) ) ) {
			return self::error( 'rcb_privacy_containers_unavailable', 'Diese Elementor-Version unterstützt die Aktivierung über die Bridge nicht.', 409 );
		}
		try {
			$manager->set_feature_state( 'container', 'active' );
		} catch ( \InvalidArgumentException $error ) {
			return self::error( 'rcb_privacy_containers_unavailable', 'Elementor konnte die Container-Funktion nicht aktivieren.', 409 );
		}

		// Elementor registers its element types at runtime. Start the page
		// replacement in a fresh request after checking support again.
		return array( 'status' => 'containers_configured', 'privacy_page' => $page_id );
	}

	private static function switch_locked( $input, $page_check = null, $home_timeout = 20 ) {
		$targets = array_intersect_key( $input, self::TARGETS );
		if ( 'complete' !== get_option( self::STATE ) || ! class_exists( General::class ) ||
			count( $targets ) !== 2 ||
			! self::verify_links( $targets ) ) {
			return self::error( 'rcb_switch_unverified', 'Die Bannerlinks müssen vor der Umschaltung verifiziert sein.', 409 );
		}
		foreach ( $targets as $id ) {
			$post = get_post( $id );
			if ( ! $post || 'page' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				return self::error( 'rcb_invalid_page', 'Beide Zielseiten müssen öffentlich erreichbar sein.', 409 );
			}
		}

		$borlabs_was_active = self::borlabs_active();
		if ( $borlabs_was_active && true !== ( $input['replaceBorlabs'] ?? false ) ) {
			return self::error( 'rcb_borlabs_active', 'Die Ablösung von Borlabs wurde nicht ausgewählt.', 409 );
		}
		if ( is_multisite() && is_plugin_active_for_network( self::BORLABS ) ) {
			return self::error( 'rcb_borlabs_network', 'Netzwerkweit aktives Borlabs kann nicht für eine einzelne Website deaktiviert werden.', 409 );
		}
		$rcb_was_active = (bool) General::getInstance()->isBannerActive();
		if ( $rcb_was_active && ! $borlabs_was_active ) {
			if ( $page_check && ( null !== self::switch_health_failure( $home_timeout ) || ! $page_check() ) ) {
				return self::error( 'rcb_privacy_unverified', 'Die öffentliche Rechtstext-Seite konnte nicht bestätigt werden.', 502 );
			}
			return self::result( $targets ) + array( 'borlabs_replaced' => false );
		}

		$failed_check = 'borlabs';
		try {
			if ( $borlabs_was_active ) {
				deactivate_plugins( self::BORLABS, false, false );
				if ( self::borlabs_active() ) {
					throw new \RuntimeException();
				}
			}
			$failed_check = 'banner';
			update_option( General::SETTING_BANNER_ACTIVE, true );
			if ( ! General::getInstance()->isBannerActive() ) {
				throw new \RuntimeException();
			}
			$failed_check = 'links';
			if ( ! self::verify_links( $targets ) ) {
				throw new \RuntimeException();
			}
			$failed_check = 'health';
			$health_failure = self::switch_health_failure( $home_timeout );
			if ( null !== $health_failure ) {
				$failed_check = $health_failure;
				throw new \RuntimeException();
			}
			$failed_check = 'privacy';
			if ( $page_check && ! $page_check() ) {
				throw new \RuntimeException();
			}
		} catch ( \Throwable $error ) {
			update_option( General::SETTING_BANNER_ACTIVE, $rcb_was_active );
			if ( $borlabs_was_active && ! self::borlabs_active() ) {
				activate_plugin( self::BORLABS, '', false, false );
			}
			if ( $borlabs_was_active !== self::borlabs_active() || $rcb_was_active !== (bool) General::getInstance()->isBannerActive() ) {
				return self::error( 'rcb_switch_rollback_failed', 'Die ursprünglichen Bannerzustände konnten nicht bestätigt werden. Bitte die Website prüfen.', 502 );
			}
			$messages = array(
				'borlabs' => 'Borlabs konnte nicht deaktiviert werden.',
				'banner' => 'Real Cookie Banner wurde nicht als aktiv bestätigt.',
				'links' => 'Die Seitenzuordnung im Banner konnte nicht bestätigt werden.',
				'health' => 'Die Website-Prüfung konnte nicht ausgeführt werden.',
				'home' => 'Der WordPress-interne Abruf der Startseite ist fehlgeschlagen.',
				'rest' => 'Der WordPress-interne Abruf der REST-Schnittstelle ist fehlgeschlagen.',
				'privacy' => 'Die öffentliche Rechtstext-Seite konnte nicht bestätigt werden.',
			);
			return self::error( 'rcb_switch_reverted_' . $failed_check, $messages[ $failed_check ], 502 );
		}
		return self::result( $targets ) + array( 'borlabs_replaced' => $borlabs_was_active );
	}

	private static function switch_health_failure( $home_timeout ) {
		$nonce = wp_generate_uuid4();
		foreach ( array( 'home' => home_url( '/' ), 'rest' => rest_url() ) as $check => $url ) {
			$response = wp_remote_get( add_query_arg( 'kosmos_banner_check', $nonce, $url ), array(
				'timeout' => 'home' === $check ? $home_timeout : 12,
				'redirection' => 2,
				'limit_response_size' => 524288,
				'headers' => array( 'Cache-Control' => 'no-cache' ),
			) );
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return $check;
			}
		}
		return null;
	}

	private static function result( $targets ) {
		return array(
			'status' => 'complete',
			'links' => $targets,
			'banner_active' => (bool) General::getInstance()->isBannerActive(),
			'activation_blocked' => self::borlabs_active(),
			'configured_maps_variant' => self::configured_maps_variant(),
		);
	}

	private static function borlabs_active() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( self::BORLABS );
	}

	private static function settings_for_import( $settings ) {
		// Empty operator contact fields in shared presets are placeholders.
		// Keep the site's existing contact details on import and on resume.
		foreach ( array( 'SETTING_OPERATOR_CONTACT_ADDRESS', 'SETTING_OPERATOR_CONTACT_EMAIL', 'SETTING_OPERATOR_CONTACT_PHONE' ) as $key ) {
			if ( '' === ( $settings[ $key ] ?? null ) ) {
				unset( $settings[ $key ] );
			}
		}
		return $settings;
	}

	private static function normalize_breaks( $value ) {
		return is_string( $value ) ? preg_replace( '~<br\s*/?>~i', '<br>', $value ) : $value;
	}

	private static function matches_imported_option( $option, $value ) {
		$current = self::normalize_breaks( get_option( $option ) );
		return $current === self::normalize_breaks( $value ) ||
			( is_scalar( $value ) && $current === self::normalize_breaks( sanitize_option( $option, $value ) ) );
	}

	private static function skip_matching_texts( &$template ) {
		$customize = \DevOwl\RealCookieBanner\Core::getInstance()->getBanner()->getCustomize();
		$ids = $customize->localizeIds()['customizeIdsBanner']['settings'];
		foreach ( $template['customizeBanner'] as $section => $settings ) {
			foreach ( $settings as $key => $value ) {
				$option = $ids[ $section ][ $key ] ?? null;
				if ( $option && self::matches_imported_option( $option, $value ) ) {
					unset( $template['customizeBanner'][ $section ][ $key ] );
				}
			}
		}
	}

	private static function only_matching_option_errors( $errors, $template, $settings_map ) {
		$options = array();
		foreach ( $template['settings'] as $key => $value ) {
			if ( isset( $settings_map[ $key ] ) ) {
				$options[ $settings_map[ $key ] ] = $value;
			}
		}
		$customize = \DevOwl\RealCookieBanner\Core::getInstance()->getBanner()->getCustomize();
		$ids = $customize->localizeIds()['customizeIdsBanner']['settings'];
		foreach ( $template['customizeBanner'] as $section => $settings ) {
			foreach ( $settings as $key => $value ) {
				if ( isset( $ids[ $section ][ $key ] ) ) {
					$options[ $ids[ $section ][ $key ] ] = $value;
				}
			}
		}

		// The importer reports update_option() returning false as an error,
		// even when WordPress has already persisted the exact sanitized value.
		$format = __( 'Setting/Option <code>%s</code> could not be updated. Skipped.', 'real-cookie-banner' );
		$messages = array();
		foreach ( $options as $option => $value ) {
			$messages[ sprintf( $format, $option ) ] = $option;
		}
		foreach ( $errors as $error ) {
			$option = $messages[ $error['message'] ?? '' ] ?? null;
			if ( null === $option || ! self::matches_imported_option( $option, $options[ $option ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function can_resume( $template, $targets ) {
		// In a legacy interrupted run only finish the exact preset already applied.
		// Do not rerun its settings, content, or design imports.
		if ( General::getInstance()->isBannerActive() ) {
			return false;
		}
		$stored = Export::instance()->appendSettings()->appendCustomizeBanner()->finish();
		foreach ( $template['settings'] as $key => $value ) {
			if ( 'SETTING_BANNER_ACTIVE' !== $key && ( ! array_key_exists( $key, $stored['settings'] ) || $stored['settings'][ $key ] != $value ) ) {
				return false;
			}
		}
		foreach ( $template['customizeBanner'] as $section => $settings ) {
			foreach ( $settings as $key => $value ) {
				if ( ! array_key_exists( $key, $stored['customizeBanner'][ $section ] ?? array() ) ||
					self::normalize_breaks( $stored['customizeBanner'][ $section ][ $key ] ) != self::normalize_breaks( $value ) ) {
					return false;
				}
			}
		}
		$seen = array();
		foreach ( self::existing_links() as $link ) {
			$type = get_post_meta( $link->ID, 'pageType', true );
			if ( ! isset( $targets[ $type ] ) || isset( $seen[ $type ] ) ||
				get_post_meta( $link->ID, 'isExternalUrl', true ) ||
				$targets[ $type ] !== (int) get_post_meta( $link->ID, 'pageId', true ) ) {
				return false;
			}
			$seen[ $type ] = true;
		}
		foreach ( array( 'rcb-cookie' => 'cookies', 'rcb-blocker' => 'blocker' ) as $post_type => $key ) {
			foreach ( $template[ $key ] as $entry ) {
				$slug = $entry['post_name'] ?? '';
				if ( 'real-cookie-banner' !== $slug && ! self::find_content( $post_type, $slug ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private static function map_default_groups( &$template ) {
		$groups = CookieGroup::getInstance();
		$groups->ensureEssentialGroupCreated();
		$by_order = array();
		$terms = get_terms( array( 'taxonomy' => CookieGroup::TAXONOMY_NAME, 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return false;
		}
		foreach ( $terms as $term ) {
			$order = (int) get_term_meta( $term->term_id, CookieGroup::META_NAME_ORDER, true );
			if ( isset( $by_order[ $order ] ) ) {
				return false;
			}
			$by_order[ $order ] = $term->slug;
		}
		$standard = array( 'essenziell', 'funktional', 'statistik', 'marketing' );
		if ( count( $by_order ) !== count( $standard ) || array_diff( array_keys( $standard ), array_keys( $by_order ) ) ) {
			return false;
		}
		$mapping = array_combine( $standard, array( $by_order[0], $by_order[1], $by_order[2], $by_order[3] ) );
		foreach ( $template['cookieGroups'] as &$group ) {
			$slug = $group['slug'] ?? '';
			$group['slug'] = $mapping[ $slug ] ?? $slug;
		}
		unset( $group );
		foreach ( $template['cookies'] as &$cookie ) {
			$slug = $cookie['group'] ?? '';
			$cookie['group'] = $mapping[ $slug ] ?? $slug;
		}
		unset( $cookie );
		return true;
	}

	private static function find_content( $post_type, $slug ) {
		if ( '' === $slug ) {
			return false;
		}
		foreach ( get_posts( array(
			'post_type' => $post_type,
			'post_status' => 'publish',
			'name' => $slug,
			'numberposts' => 1,
			'suppress_filters' => false,
		) ) as $post ) {
			return $post;
		}
		return false;
	}

	private static function configured_maps_variant() {
		$service = (bool) self::find_content( 'rcb-cookie', 'google-maps' );
		$blocker = (bool) self::find_content( 'rcb-blocker', 'google-maps' );
		return $service === $blocker ? ( $service ? 'with_maps' : 'without_maps' ) : 'inconsistent';
	}

	private static function verify_links( $targets ) {
		$actual = array();
		foreach ( self::existing_links() as $link ) {
			$type = get_post_meta( $link->ID, 'pageType', true );
			if ( isset( $targets[ $type ] ) && 'publish' === $link->post_status && ! get_post_meta( $link->ID, 'isExternalUrl', true ) ) {
				if ( isset( $actual[ $type ] ) ) {
					return false;
				}
				$actual[ $type ] = (int) get_post_meta( $link->ID, 'pageId', true );
			}
		}
		return $actual == $targets;
	}

	private static function error( $code, $message, $status ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
