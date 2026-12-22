<?php
/**
 * Runtime localization regression matrix for Vacuum Image Optimizer.
 *
 * Run with WP-CLI against an isolated QA install:
 * wp eval-file tests/internationalization.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'Run this check inside WP-CLI against an isolated QA installation.' );
}

$domain = 'vacuum-image-optimizer';
$scan_id = hex2bin( '5363616e6e696e67206c696272617279e280a6' );
$singular = '%d image added to queue.';
$plural = '%d images added to queue.';
$expected = [
	'de_DE' => [ 'scan' => hex2bin('4d656469617468656b20776972642064757263687375636874e280a6') ],
	'es_ES' => [ 'scan' => hex2bin('416e616c697a616e646f206c61206269626c696f74656361e280a6') ],
	'fr_FR' => [ 'scan' => hex2bin('416e616c797365206465206c61206dc3a96469617468c3a8717565e280a6') ],
	'it_IT' => [ 'scan' => hex2bin('5363616e73696f6e652064656c6c61206c69627265726961e280a6') ],
	'nl_NL' => [ 'scan' => hex2bin('4d656469616269626c696f746865656b207363616e6e656ee280a6') ],
	'pl_PL' => [ 'scan' => hex2bin('536b616e6f77616e6965206269626c696f74656b69e280a6') ],
	'pt_PT' => [ 'scan' => hex2bin('4120616e616c697361722061206269626c696f74656361e280a6') ],
	'ru_RU' => [ 'scan' => hex2bin('d0a1d0bad0b0d0bdd0b8d180d0bed0b2d0b0d0bdd0b8d0b520d0b1d0b8d0b1d0bbd0b8d0bed182d0b5d0bad0b8e280a6') ],
	'tr_TR' => [ 'scan' => hex2bin('4bc3bc74c3bc7068616e6520746172616ec4b1796f72e280a6') ],
];
$plural_forms = [
	'de_DE' => [ hex2bin( '25642042696c64207775726465206465722057617274657363686c616e67652068696e7a75676566c3bc67742e' ), hex2bin( '25642042696c6465722077757264656e206465722057617274657363686c616e67652068696e7a75676566c3bc67742e' ) ],
	'es_ES' => [ hex2bin( '53652061c3b1616469c3b320256420696d6167656e2061206c6120636f6c612e' ), hex2bin( '53652061c3b161646965726f6e20256420696dc3a167656e65732061206c6120636f6c612e' ) ],
	'fr_FR' => [ hex2bin( '256420696d61676520616a6f7574c3a96520c3a0206c612066696c652064e28099617474656e74652e' ), hex2bin( '256420696d6167657320616a6f7574c3a9657320c3a0206c612066696c652064e28099617474656e74652e' ) ],
	'it_IT' => [ hex2bin( '41676769756e746120256420696d6d6167696e6520616c6c6120636f64612e' ), hex2bin( '41676769756e746520256420696d6d6167696e6920616c6c6120636f64612e' ) ],
	'nl_NL' => [ hex2bin( '25642061666265656c64696e6720746f656765766f6567642061616e20646520776163687472696a2e' ), hex2bin( '25642061666265656c64696e67656e20746f656765766f6567642061616e20646520776163687472696a2e' ) ],
	'pl_PL' => [ hex2bin( '446f64616e6f20646f206b6f6c656a6b69202564206f6272617a2e' ), hex2bin( '446f64616e6f20646f206b6f6c656a6b69202564206f6272617a792e' ), hex2bin( '446f64616e6f20646f206b6f6c656a6b69202564206f6272617ac3b3772e' ) ],
	'pt_PT' => [ hex2bin( '466f692061646963696f6e61646120256420696d6167656d20c3a02066696c612e' ), hex2bin( '466f72616d2061646963696f6e6164617320256420696d6167656e7320c3a02066696c612e' ) ],
	'ru_RU' => [ hex2bin( 'd09220d0bed187d0b5d180d0b5d0b4d18c20d0b4d0bed0b1d0b0d0b2d0bbd0b5d0bdd0be20256420d0b8d0b7d0bed0b1d180d0b0d0b6d0b5d0bdd0b8d0b52e' ), hex2bin( 'd09220d0bed187d0b5d180d0b5d0b4d18c20d0b4d0bed0b1d0b0d0b2d0bbd0b5d0bdd0be20256420d0b8d0b7d0bed0b1d180d0b0d0b6d0b5d0bdd0b8d18f2e' ), hex2bin( 'd09220d0bed187d0b5d180d0b5d0b4d18c20d0b4d0bed0b1d0b0d0b2d0bbd0b5d0bdd0be20256420d0b8d0b7d0bed0b1d180d0b0d0b6d0b5d0bdd0b8d0b92e' ) ],
	'tr_TR' => [ hex2bin( '4b75797275c49f612025642067c3b67273656c20656b6c656e64692e' ), hex2bin( '4b75797275c49f612025642067c3b67273656c20656b6c656e64692e' ) ],
];
$ui_labels = [
	'de_DE' => [
		'Run Readiness Scan' => 'Bereitschaftsscan ausführen',
		'Saved' => 'Gespeichert',
	],
	'tr_TR' => [
		'days'       => 'gün',
		'Generation' => 'Oluşturma',
		'Off'         => 'Kapalı',
		'Ready'       => 'Hazır',
		'Image'       => 'Görsel',
		'Format'      => 'Biçim',
		'Saved'       => 'Kaydedildi',
		'Supported'   => 'Destekleniyor',
		'OK'          => 'Tamam',
		'Warning'     => 'Uyarı',
		'Optimize'    => 'Optimize et',
		'Restore'     => 'Geri yükle',
	],
];
$plural_cases = [
	'de_DE' => [ 1 => 0, 2 => 1, 5 => 1 ],
	'es_ES' => [ 1 => 0, 2 => 1, 5 => 1 ],
	'fr_FR' => [ 0 => 0, 1 => 0, 2 => 1, 5 => 1 ],
	'it_IT' => [ 1 => 0, 2 => 1, 5 => 1 ],
	'nl_NL' => [ 1 => 0, 2 => 1, 5 => 1 ],
	'pl_PL' => [ 1 => 0, 2 => 1, 5 => 2, 11 => 2, 21 => 2, 22 => 1, 25 => 2 ],
	'pt_PT' => [ 1 => 0, 2 => 1, 5 => 1 ],
	'ru_RU' => [ 1 => 0, 2 => 1, 5 => 2, 11 => 2, 21 => 0, 22 => 1, 25 => 2 ],
	'tr_TR' => [ 1 => 0, 2 => 1, 5 => 1 ],
];

$queue_plural_messages = [
	[
		'singular' => '%d failed queue job requeued.',
		'plural' => '%d failed queue jobs requeued.',
		'forms' => [
			'de_DE' => [ hex2bin( '2564206665686c67657363686c6167656e65722057617274657363686c616e67656e617566747261672077757264652065726e6575742065696e676572656968742e' ), hex2bin( '2564206665686c67657363686c6167656e652057617274657363686c616e67656e6175667472c3a467652077757264656e2065726e6575742065696e676572656968742e' ) ],
			'es_ES' => [ hex2bin( '536520766f6c7669c3b3206120706f6e657220656e20636f6c612025642074617265612066616c6c6964612e' ), hex2bin( '536520766f6c766965726f6e206120706f6e657220656e20636f6c61202564207461726561732066616c6c696461732e' ) ],
			'fr_FR' => [ hex2bin( '25642074c3a263686520656e20c3a963686563206120c3a974c3a92072656d69736520656e2066696c652064e28099617474656e74652e' ), hex2bin( '25642074c3a26368657320656e20c3a963686563206f6e7420c3a974c3a92072656d6973657320656e2066696c652064e28099617474656e74652e' ) ],
			'it_IT' => [ hex2bin( 'c3882073746174612072696d6573736120696e20636f64612025642061747469766974c3a0206e6f6e2072697573636974612e' ), hex2bin( '536f6e6f2073746174652072696d6573736520696e20636f64612025642061747469766974c3a0206e6f6e2072697573636974652e' ) ],
			'nl_NL' => [ hex2bin( '2564206d69736c756b746520776163687472696a7461616b206973206f706e6965757720696e20646520776163687472696a206765706c61617473742e' ), hex2bin( '2564206d69736c756b746520776163687472696a74616b656e207a696a6e206f706e6965757720696e20646520776163687472696a206765706c61617473742e' ) ],
			'pl_PL' => [ hex2bin( '506f6e6f776e696520756d6965737a637a6f6e6f2077206b6f6c656a6365202564206e69657564616e65207a6164616e69652e' ), hex2bin( '506f6e6f776e696520756d6965737a637a6f6e6f2077206b6f6c656a6365202564206e69657564616e65207a6164616e69612e' ), hex2bin( '506f6e6f776e696520756d6965737a637a6f6e6f2077206b6f6c656a6365202564206e69657564616e796368207a616461c5842e' ) ],
			'pt_PT' => [ hex2bin( '2564207461726566612066616c6861646120666f69206e6f76616d656e746520636f6c6f63616461206e612066696c612e' ), hex2bin( '256420746172656661732066616c686164617320666f72616d206e6f76616d656e746520636f6c6f6361646173206e612066696c612e' ) ],
			'ru_RU' => [ hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd183d18e20d0b7d0b0d0b4d0b0d187d18320d0bfd0bed0b2d182d0bed180d0bdd0be20d0b4d0bed0b1d0b0d0b2d0b8d0bbd0b820d0b220d0bed187d0b5d180d0b5d0b4d18c2e' ), hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd18bd0b520d0b7d0b0d0b4d0b0d187d0b820d0bfd0bed0b2d182d0bed180d0bdd0be20d0b4d0bed0b1d0b0d0b2d0b8d0bbd0b820d0b220d0bed187d0b5d180d0b5d0b4d18c2e' ), hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd18bd18520d0b7d0b0d0b4d0b0d18720d0bfd0bed0b2d182d0bed180d0bdd0be20d0b4d0bed0b1d0b0d0b2d0b8d0bbd0b820d0b220d0bed187d0b5d180d0b5d0b4d18c2e' ) ],
			'tr_TR' => [ hex2bin( '2564206261c59f6172c4b173c4b17a206b757972756b2069c59f692079656e6964656e206b75797275c49f6120616cc4b16e64c4b12e' ), hex2bin( '2564206261c59f6172c4b173c4b17a206b757972756b2069c59f692079656e6964656e206b75797275c49f6120616cc4b16e64c4b12e' ) ],
		],
	],
	[
		'singular' => '%d failed queue job cleared.',
		'plural' => '%d failed queue jobs cleared.',
		'forms' => [
			'de_DE' => [ hex2bin( '2564206665686c67657363686c6167656e65722057617274657363686c616e67656e617566747261672077757264652067656cc3b6736368742e' ), hex2bin( '2564206665686c67657363686c6167656e652057617274657363686c616e67656e6175667472c3a467652077757264656e2067656cc3b6736368742e' ) ],
			'es_ES' => [ hex2bin( '536520656c696d696ec3b32025642074617265612066616c6c696461206465206c6120636f6c612e' ), hex2bin( '536520656c696d696e61726f6e202564207461726561732066616c6c69646173206465206c6120636f6c612e' ) ],
			'fr_FR' => [ hex2bin( '25642074c3a263686520656e20c3a963686563206120c3a974c3a9207375707072696dc3a965206465206c612066696c652e' ), hex2bin( '25642074c3a26368657320656e20c3a963686563206f6e7420c3a974c3a9207375707072696dc3a96573206465206c612066696c652e' ) ],
			'it_IT' => [ hex2bin( 'c3882073746174612072696d6f7373612064616c6c6120636f64612025642061747469766974c3a0206e6f6e2072697573636974612e' ), hex2bin( '536f6e6f2073746174652072696d6f7373652064616c6c6120636f64612025642061747469766974c3a0206e6f6e2072697573636974652e' ) ],
			'nl_NL' => [ hex2bin( '2564206d69736c756b746520776163687472696a7461616b2069732076657277696a646572642e' ), hex2bin( '2564206d69736c756b746520776163687472696a74616b656e207a696a6e2076657277696a646572642e' ) ],
			'pl_PL' => [ hex2bin( '5573756e69c499746f202564206e69657564616e65207a6164616e6965207a206b6f6c656a6b692e' ), hex2bin( '5573756e69c499746f202564206e69657564616e65207a6164616e6961207a206b6f6c656a6b692e' ), hex2bin( '5573756e69c499746f202564206e69657564616e796368207a616461c584207a206b6f6c656a6b692e' ) ],
			'pt_PT' => [ hex2bin( '2564207461726566612066616c6861646120666f692072656d6f766964612064612066696c612e' ), hex2bin( '256420746172656661732066616c686164617320666f72616d2072656d6f76696461732064612066696c612e' ) ],
			'ru_RU' => [ hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd183d18e20d0b7d0b0d0b4d0b0d187d18320d183d0b4d0b0d0bbd0b8d0bbd0b820d0b8d0b720d0bed187d0b5d180d0b5d0b4d0b82e' ), hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd18bd0b520d0b7d0b0d0b4d0b0d187d0b820d183d0b4d0b0d0bbd0b8d0bbd0b820d0b8d0b720d0bed187d0b5d180d0b5d0b4d0b82e' ), hex2bin( '256420d0bdd0b5d183d0b4d0b0d187d0bdd18bd18520d0b7d0b0d0b4d0b0d18720d183d0b4d0b0d0bbd0b8d0bbd0b820d0b8d0b720d0bed187d0b5d180d0b5d0b4d0b82e' ) ],
			'tr_TR' => [ hex2bin( '2564206261c59f6172c4b173c4b17a206b757972756b2069c59f692074656d697a6c656e64692e' ), hex2bin( '2564206261c59f6172c4b173c4b17a206b757972756b2069c59f692074656d697a6c656e64692e' ) ],
		],
	],
	[
		'singular' => '%d pending queue job cancelled.',
		'plural' => '%d pending queue jobs cancelled.',
		'forms' => [
			'de_DE' => [ hex2bin( '25642061757373746568656e6465722057617274657363686c616e67656e61756674726167207775726465206162676562726f6368656e2e' ), hex2bin( '25642061757373746568656e64652057617274657363686c616e67656e6175667472c3a467652077757264656e206162676562726f6368656e2e' ) ],
			'es_ES' => [ hex2bin( '53652063616e63656cc3b32025642074617265612070656e6469656e7465206465206c6120636f6c612e' ), hex2bin( '53652063616e63656c61726f6e202564207461726561732070656e6469656e746573206465206c6120636f6c612e' ) ],
			'fr_FR' => [ hex2bin( '25642074c3a263686520656e20617474656e7465206120c3a974c3a920616e6e756cc3a9652e' ), hex2bin( '25642074c3a26368657320656e20617474656e7465206f6e7420c3a974c3a920616e6e756cc3a965732e' ) ],
			'it_IT' => [ hex2bin( 'c38820737461746120616e6e756c6c6174612025642061747469766974c3a020696e206174746573612e' ), hex2bin( '536f6e6f20737461746520616e6e756c6c6174652025642061747469766974c3a020696e206174746573612e' ) ],
			'nl_NL' => [ hex2bin( '2564207761636874656e646520776163687472696a7461616b206973206765616e6e756c656572642e' ), hex2bin( '2564207761636874656e646520776163687472696a74616b656e207a696a6e206765616e6e756c656572642e' ) ],
			'pl_PL' => [ hex2bin( '416e756c6f77616e6f202564206f637a656b756ac4856365207a6164616e69652077206b6f6c656a63652e' ), hex2bin( '416e756c6f77616e6f202564206f637a656b756ac4856365207a6164616e69612077206b6f6c656a63652e' ), hex2bin( '416e756c6f77616e6f202564206f637a656b756ac48563796368207a616461c5842077206b6f6c656a63652e' ) ],
			'pt_PT' => [ hex2bin( '2564207461726566612070656e64656e746520666f692063616e63656c6164612e' ), hex2bin( '256420746172656661732070656e64656e74657320666f72616d2063616e63656c616461732e' ) ],
			'ru_RU' => [ hex2bin( '256420d0bed0b6d0b8d0b4d0b0d18ed189d183d18e20d0b7d0b0d0b4d0b0d187d18320d0bed182d0bcd0b5d0bdd0b8d0bbd0b82e' ), hex2bin( '256420d0bed0b6d0b8d0b4d0b0d18ed189d0b8d0b520d0b7d0b0d0b4d0b0d187d0b820d0bed182d0bcd0b5d0bdd0b8d0bbd0b82e' ), hex2bin( '256420d0bed0b6d0b8d0b4d0b0d18ed189d0b8d18520d0b7d0b0d0b4d0b0d18720d0bed182d0bcd0b5d0bdd0b8d0bbd0b82e' ) ],
			'tr_TR' => [ hex2bin( '25642062656b6c6579656e206b757972756b2069c59f6920697074616c206564696c64692e' ), hex2bin( '25642062656b6c6579656e206b757972756b2069c59f6920697074616c206564696c64692e' ) ],
		],
	],
];
$settings = get_option( 'vacimg_settings', [] );
if ( ! is_array( $settings ) ) {
	throw new RuntimeException( 'The plugin settings option is not an array.' );
}
$plugin = \VacuumImageOptimizer\Plugin::instance();
$core_locale = determine_locale();
$forced_locale = null;

try {
	foreach ( $expected as $test_locale => $messages ) {
		$test_settings = array_merge( $settings, [ 'interface_language' => $test_locale ] );
		update_option( 'vacimg_settings', $test_settings );
		$plugin->load_interface_textdomain();

		// Inspect the same localized data object that the admin JavaScript receives.
		wp_dequeue_script( 'vacimg-admin' );
		wp_deregister_script( 'vacimg-admin' );
		( new \VacuumImageOptimizer\Admin\Assets() )->enqueue( 'media_page_vacuum-image-optimizer' );
		$script_data = wp_scripts()->registered['vacimg-admin']->extra['data'] ?? '';
		if ( ! preg_match( '/var vacimgQueue = (\\{.*\\});/s', $script_data, $localized_match ) ) {
			throw new RuntimeException( 'The admin queue localization payload was not registered.' );
		}
		$localized_data = json_decode( $localized_match[1], true );
		$expected_js = [
			'scanning'       => __( hex2bin( '5363616e6e696e67206c696272617279e280a6' ), $domain ),
			'processing'     => __( hex2bin( '50726f63657373696e67207175657565e280a6' ), $domain ),
			'error'          => __( 'The queue request could not be completed.', $domain ),
			'migrationError' => __( 'The migration request could not be completed.', $domain ),
		];
		if ( ! is_array( $localized_data ) || $expected_js !== ( $localized_data['i18n'] ?? null ) ) {
			throw new RuntimeException( 'The localized JavaScript queue payload does not match the selected catalog.' );
		}

		foreach ( $ui_labels[ $test_locale ] ?? [] as $source_label => $expected_label ) {
			if ( $expected_label !== __( $source_label, $domain ) ) {
				throw new RuntimeException( 'A reviewed ' . $test_locale . ' user-facing label failed: ' . $source_label . '.' );
			}
		}

		$actual_scan = __( $scan_id, $domain );
		if ( $messages['scan'] !== $actual_scan ) {
			throw new RuntimeException( 'The ' . $test_locale . ' catalog failed to load at runtime.' );
		}

		foreach ( $plural_cases[ $test_locale ] as $test_count => $plural_form_index ) {
			$actual_plural   = sprintf( _n( $singular, $plural, $test_count, $domain ), $test_count );
			$expected_plural = sprintf( $plural_forms[ $test_locale ][ $plural_form_index ], $test_count );
			if ( $expected_plural !== $actual_plural ) {
				throw new RuntimeException( 'The ' . $test_locale . ' plural form or placeholder failed at count ' . $test_count . '.' );
			}
			foreach ( $queue_plural_messages as $queue_plural_message ) {
				$actual_queue_plural = sprintf( _n( $queue_plural_message['singular'], $queue_plural_message['plural'], $test_count, $domain ), $test_count );
				$expected_queue_plural = sprintf( $queue_plural_message['forms'][ $test_locale ][ $plural_form_index ], $test_count );
				if ( $expected_queue_plural !== $actual_queue_plural ) {
					throw new RuntimeException( 'A ' . $test_locale . ' queue plural form or placeholder failed at count ' . $test_count . '.' );
				}
			}
		}

		if ( $core_locale !== determine_locale() ) {
			throw new RuntimeException( 'The plugin language override changed the WordPress request locale.' );
		}
	}

	$other_domain_locale = apply_filters( 'plugin_locale', 'en_US', 'unrelated-test-domain' );
	if ( 'en_US' !== $other_domain_locale ) {
		throw new RuntimeException( 'The plugin locale override leaked into an unrelated text domain.' );
	}

	$forced_locale = static function ( $locale ) {
		return 'de_DE';
	};
	add_filter( 'determine_locale', $forced_locale, 999, 1 );

	update_option( 'vacimg_settings', array_merge( $settings, [ 'interface_language' => 'en_US' ] ) );
	$plugin->load_interface_textdomain();
	if ( $scan_id !== __( $scan_id, $domain ) ) {
		throw new RuntimeException( 'The explicit English source-language override did not fall back to English.' );
	}

	update_option( 'vacimg_settings', array_merge( $settings, [ 'interface_language' => 'wordpress' ] ) );
	$plugin->load_interface_textdomain();
	if ( $expected['de_DE']['scan'] !== __( $scan_id, $domain ) ) {
		throw new RuntimeException( 'The WordPress locale fallback did not use the current site locale.' );
	}

	remove_filter( 'determine_locale', $forced_locale, 999 );
	$forced_locale = null;
	$available_languages_property = new ReflectionProperty( WP_Locale_Switcher::class, 'available_languages' );
	$available_languages_property->setAccessible( true );
	$available_languages = $available_languages_property->getValue( $GLOBALS['wp_locale_switcher'] );
	$available_languages[] = 'de_DE';
	$available_languages_property->setValue( $GLOBALS['wp_locale_switcher'], array_values( array_unique( $available_languages ) ) );
	$locale_before_switch = determine_locale();
	update_option( 'vacimg_settings', array_merge( $settings, [ 'interface_language' => 'tr_TR' ] ) );
	if ( ! switch_to_locale( 'de_DE' ) ) {
		throw new RuntimeException( 'WordPress could not switch to the synthetic de_DE locale.' );
	}
	if ( 'de_DE' !== determine_locale() || $expected['tr_TR']['scan'] !== __( $scan_id, $domain ) ) {
		throw new RuntimeException( 'The plugin override or WordPress site locale was not retained during an actual locale switch.' );
	}
	restore_previous_locale();
	if ( $locale_before_switch !== determine_locale() || $expected['tr_TR']['scan'] !== __( $scan_id, $domain ) ) {
		throw new RuntimeException( 'WordPress locale restoration or the plugin language override failed.' );
	}
} finally {
	if ( null !== $forced_locale ) {
		remove_filter( 'determine_locale', $forced_locale, 999 );
	}
	update_option( 'vacimg_settings', $settings );
	$plugin->load_interface_textdomain();
}

echo 'PASS: all nine bundled locales, plural placeholders, explicit English, WordPress fallback, and domain-scoped locale switching.' . PHP_EOL;
