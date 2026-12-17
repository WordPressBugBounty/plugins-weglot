<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use Morphism\Morphism;
use Weglot\Util\Regex;
use Weglot\Util\Regex\RegexEnum;
use WeglotWP\Helpers\Helper_Is_Admin;
use WeglotWP\Models\Schema_Option_V3;
use WeglotWP\Helpers\Helper_Flag_Type;
use WeglotWP\Helpers\Helper_API;
use WeglotWP\Third\Amp\Amp_Service_Weglot;


/**
 * Option services
 *
 * @since 2.0
 */
class Option_Service_Weglot {
	/**
	 * @var string|null|array<string, mixed>
	 */
	protected $options_cdn = null;
	/**
	 * @var null|mixed
	 */
	protected $slugs_cache = null;
	/**
	 * @var null|array<string, mixed>
	 */
	protected $options_from_api = null;
	/**
	 * @var null|array<string, mixed>
	 */
	protected $slugs_from_api = null;
	/**
	 * @var bool Re-entrancy guard: get_slugs_from_api_with_api_key() can call get_options(), which loads slugs again.
	 */
	protected $is_loading_slugs = false;

	const NO_OPTIONS = 'OPTIONS_NOT_FOUND';

	/**
	 * Option holding a fingerprint of the API key that filled the options cache, never the key.
	 */
	const OPTIONS_CACHE_KEY_OPTION = 'weglot_cache_cdn_key';

	/**
	 * @var Version_Service_Weglot
	 */
	private $version_service_weglot;

	/**
	 * @var array<string,mixed>
	 */
	protected $options_default = array(
		'api_key_private'         => '',
		'api_key'                 => '',
		'language_from'           => 'en',
		'languages'               => array(),
		'auto_switch'             => false,
		'auto_switch_fallback'    => null,
		'excluded_blocks'         => array(),
		'excluded_paths'          => array(),
		'custom_css'              => '',
		'switchers'               => array(),
		'custom_settings'         => array(
			'translate_email'  => false,
			'translate_amp'    => false,
			'translate_search' => false,
			'button_style'     => array(
				'full_name'   => true,
				'with_name'   => true,
				'is_dropdown' => true,
				'with_flags'  => true,
				'flag_type'   => Helper_Flag_Type::RECTANGLE_MAT,
				'custom_css'  => '',
			),
			'switchers'        => array(),
			'rtl_ltr_style'    => '',
			'active_wc_reload' => true,
			'flag_css'         => '',
		),
		'media_enabled'           => false,
		'external_enabled'        => false,
		'page_views_enabled'      => false,
		'allowed'                 => true,
		'has_first_settings'      => true,
		'show_box_first_settings' => false,
		'version'                 => 1,
	);

	/**
	 * @var array<string,mixed>
	 */
	protected $options_bdd_default = array(
		'has_first_settings'      => true,
		'show_box_first_settings' => false,
		'menu_switcher'           => array(),
		'custom_urls'             => array(),
		'flag_css'                => '',
		'active_wc_reload'        => true,
	);

	/**
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function __construct() {
		Morphism::setMapper( 'WeglotWP\Models\Schema_Option_V3', Schema_Option_V3::get_schema_options_v3_compatible() );
		$this->version_service_weglot = weglot_get_service( Version_Service_Weglot::class );
	}


	/**
	 * Get options default
	 *
	 * @return array<string,mixed>
	 * @since 2.0
	 */
	public function get_options_default() {
		return $this->options_default;
	}

	/**
	 * Forgets the options and slugs read earlier in this request, so the next read follows the
	 * API key saved since.
	 *
	 * @return void
	 * @since 6.5.3
	 */
	public function forget_memoized_options() {
		$this->options_cdn      = null;
		$this->slugs_cache      = null;
		$this->options_from_api = null;
	}

	/**
	 * Drops the options and slugs caches when they were filled for another API key.
	 *
	 * Neither transient is tied to the key it was built for: after switching key (database to
	 * WEGLOT_API_KEY_PRIVATE, rotation, a wrong key corrected) the old options were still served,
	 * and a CDN refusal cached as NO_OPTIONS never expires.
	 *
	 * hash() rather than wp_hash(): with Yoast SEO Premium the options are read while weglot.php is
	 * being included, before WordPress loads pluggable.php (src/third/yoast/redirect-premium.php).
	 *
	 * @param string $api_key
	 * @return void
	 * @since 6.4.1
	 */
	private function purge_options_cache_if_key_changed( $api_key ) {
		$fingerprint        = hash( 'sha256', $api_key );
		$stored_fingerprint = get_option( self::OPTIONS_CACHE_KEY_OPTION );

		if ( $stored_fingerprint === $fingerprint ) {
			return;
		}

		// No fingerprint yet: the cache predates this check. Adopt it instead of purging every
		// site on update, which would refetch the slugs of every language at once, unless it
		// holds a CDN refusal that would otherwise never expire.
		$is_first_check = false === $stored_fingerprint;
		if ( ! $is_first_check || self::NO_OPTIONS === get_transient( 'weglot_cache_cdn' ) ) {
			delete_transient( 'weglot_cache_cdn' );
			delete_transient( 'weglot_slugs_cache' );
		}

		update_option( self::OPTIONS_CACHE_KEY_OPTION, $fingerprint, true );
	}

	/**
	 * @param string $api_key
	 *
	 * @return array<string,mixed>
	 * @since 3.0.0
	 */
	protected function get_options_from_cdn_with_api_key( $api_key ) {
		if ( $this->options_cdn === self::NO_OPTIONS ) {
			return array( 'success' => false );
		}
		if ( $this->options_cdn ) {
			return array(
				'success' => true,
				'result'  => $this->options_cdn,
			);
		}

		$cache_transient = apply_filters( 'weglot_get_options_from_cdn_cache', true );

		if ( $cache_transient ) {
			$this->purge_options_cache_if_key_changed( $api_key );
			$options = get_transient( 'weglot_cache_cdn' );
			if ( $options ) {
				$this->options_cdn = $options;
				if ( $this->options_cdn === self::NO_OPTIONS ) {
					return array( 'success' => false );
				}

				return array(
					'success' => true,
					'result'  => $this->options_cdn,
				);
			}
		}

		$key = str_replace( 'wg_', '', $api_key );
		$url = sprintf( '%s%s.json', Helper_API::get_cdn_url(), $key );

		$response = wp_remote_get( // phpcs:ignore
			$url,
			array(
				'timeout' => 3,
			)
		);

		try {
			if ( is_wp_error( $response ) ) {
				if($this->version_service_weglot->get_version_from_api_key_private( $this->get_api_key_private() ) === 2){
					$response = $this->get_options_from_api_with_api_key( $this->get_api_key_private(), true );
				}else{
					$response = $this->get_options_from_api_with_api_key( $this->get_api_key_private() );
				}

				$body     = $response['result'];
			} elseif ( wp_remote_retrieve_response_code( $response ) === 403 ) {
				set_transient( 'weglot_cache_cdn', self::NO_OPTIONS, 0 );
				$this->options_cdn = self::NO_OPTIONS;

				return array( 'success' => false );
			} else {
				$body = json_decode( $response['body'], true );
				set_transient( 'weglot_cache_cdn', $body, apply_filters( 'weglot_get_options_from_cdn_cache_duration', 300 ) );
			}

			$this->options_cdn = $body;

			return array(
				'success' => true,
				'result'  => $body,
			);
		} catch ( Exception $th ) {
			return array(
				'success' => false,
			);
		}
	}

	/**
	 * @param string $api_key
	 * @param array<int|string,mixed> $destinations_languages
	 *
	 * @return array<int|string, mixed>
	 * @since 3.0.0
	 */
	protected function get_slugs_from_cache_with_api_key( $api_key, $destinations_languages ) {
		if ( $this->slugs_cache ) {
			return $this->slugs_cache;
		}

		$cache_transient = apply_filters( 'weglot_get_slugs_from_cache', true );

		if ( $cache_transient ) {
			$slugs = get_transient( 'weglot_slugs_cache' );
			if ( false !== $slugs ) {
				$this->slugs_cache = $slugs;

				return $this->slugs_cache;
			}
		}

		try {
			$body              = $this->get_slugs_from_api_with_api_key( $api_key, $destinations_languages );
			$this->slugs_cache = $body;

			return $body;
		} catch ( Exception $th ) {
			return array();
		}
	}

	/**
	 * @param string $api_key
	 * @param bool $merged_endpoint
	 *
	 * @return array<string,mixed>
	 * @since 3.0.0
	 */
	public function get_options_from_api_with_api_key( $api_key, $merged_endpoint = false, bool $force_refresh = false ) {
		if ( !$force_refresh && $this->options_from_api ) {
			return array(
				'success' => true,
				'result'  => $this->options_from_api,
			);
		}

		if ( $merged_endpoint ) {
			$url = sprintf( '%s/project-settings?api_key=%s', Helper_API::get_api_url(), $api_key );
		} else {
			$url = sprintf( '%s/projects/settings?api_key=%s', Helper_API::get_api_url(), $api_key );
		}

		//todo check when we have an error and return a success even
		$response = wp_remote_get( // phpcs:ignore
			$url,
			array(
				'timeout' => 3,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'result'  => $this->get_options_default(),
			);
		}

		try {
			$body = json_decode( $response['body'], true );
			if ( null === $body || ! is_array( $body ) ) {
				return array(
					'success' => false,
					'result'  => $this->get_options_default(),
				);
			}

			$options                    = apply_filters( 'weglot_get_options', array_merge( $this->get_options_bdd_v3(), $body ) );
			$options['api_key_private'] = $this->get_api_key_private();
			if ( empty( $options['custom_settings']['menu_switcher'] ) ) {
				/** @var Menu_Options_Service_Weglot $menu_options_services */
				$menu_options_services                       = weglot_get_service( Menu_Options_Service_Weglot::class );
				$options['custom_settings']['menu_switcher'] = $menu_options_services->get_options_default();
			}
			$this->options_from_api = $options;
			set_transient( 'weglot_cache_cdn', $options, apply_filters( 'weglot_get_options_from_cdn_cache_duration', 300 ) );

			return array(
				'success' => true,
				'result'  => $options,
			);
		} catch ( Exception $e ) {
			return array(
				'success' => false,
			);
		}
	}

	/**
	 * @param string $api_key
	 * @param array<int|string,mixed> $destinations_languages
	 *
	 * @return array<int|string,mixed>
	 * @since 3.0.0
	 */
	public function get_slugs_from_api_with_api_key( $api_key, $destinations_languages ) {
		if ( $this->version_service_weglot->get_version_from_api_key_private( $api_key ) === 2 ) {
			return array();
		}

		$active_slugs = apply_filters( 'weglot_active_slugs', true );
		if ( $this->slugs_from_api || ! $active_slugs ) {
			return $this->slugs_from_api ?? array();
		}

		// Prevent infinite recursion: get_options() below can call back into slug loading.
		if ( $this->is_loading_slugs ) {
			return array();
		}
		$this->is_loading_slugs = true;

		try {
			$custom_timeout = apply_filters( 'custom_http_request_timeout', 3 );
			$slugs          = array();
			$settings       = get_transient( 'weglot_cache_cdn' );
			if ( empty( $settings ) ) {
				$settings = $this->get_options();
			}
			$slug_translation_version = $settings['versions']['slugTranslation'] ?? null;
			foreach ( $destinations_languages as $destinations_language ) {

				if ( $slug_translation_version != null ) {
					$url = sprintf(
						'%s/translations/slugs?api_key=%s&language_to=%s&v=%s',
						Helper_API::get_api_url(),
						$api_key,
						$destinations_language,
						$slug_translation_version
					);
				} else {
					$url = sprintf(
						'%s/translations/slugs?api_key=%s&language_to=%s',
						Helper_API::get_api_url(),
						$api_key,
						$destinations_language
					);
				}

				$response = wp_remote_get( $url, array( 'timeout' => $custom_timeout ) ); // phpcs:ignore

				if ( is_wp_error( $response ) ) {
					continue;
				}
				try {
					$body = json_decode( $response['body'], true );

					if ( is_array( $body ) ) {
						foreach ( $body as $key => $slug ) {
							if ( $key === $slug || empty( $slug ) ) {
								unset( $body[ $key ] );
							}
						}
						$slugs[ $destinations_language ] = array_flip( $body );

					}
				} catch ( Exception $e ) {
					continue;
				}
			}

			set_transient( 'weglot_slugs_cache', $slugs, apply_filters( 'weglot_get_slugs_cache_duration', 0 ) );
			$this->slugs_from_api = $slugs;

			return $slugs;
		} finally {
			$this->is_loading_slugs = false;
		}
	}

	/**
	 * @return array<string,mixed>
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_options_from_v2() {
		$options_v2 = get_option( WEGLOT_SLUG );

		if ( $options_v2 ) {

			if ( array_key_exists( 'api_key', $options_v2 ) ) {
				$options_v2['api_key_private'] = $options_v2['api_key'];
			}
			if ( ! array_key_exists( 'custom_urls', $options_v2 ) || ! $options_v2['custom_urls'] ) {
				$options_v2['custom_urls'] = array();
			}

			return $options_v2;
		}

		return (array) Morphism::map( 'WeglotWP\Models\Schema_Option_V3', $this->get_options_default() );
	}

	/**
	 * @param bool $compatibility
	 *
	 * @return string
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_api_key( $compatibility = false ) {
		if ( $this->has_api_key_constant() ) {
			return apply_filters( 'weglot_get_api_key', trim( (string) constant( 'WEGLOT_API_KEY' ) ) );
		}

		$api_key = get_option( sprintf( '%s-%s', WEGLOT_SLUG, 'api_key' ), false );

		if ( ! $compatibility || $api_key ) {
			return apply_filters( 'weglot_get_api_key', $api_key );
		}

		$options = $this->get_options_from_v2();

		return apply_filters( 'weglot_get_api_key', $options['api_key'] );
	}

	/**
	 *
	 * @return string
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_version() {
		$options = $this->get_options();
		// Weglot 2 project settings name the field in the plural, the Weglot 1 CDN in the singular.
		$field = 2 === $this->version_service_weglot->get_version_from_api_key_private( $this->get_api_key_private() )
			? 'translations'
			: 'translation';

		if ( ! isset( $options['versions'][ $field ] ) ) {
			return apply_filters( 'weglot_get_version', 1 );
		}

		return apply_filters( 'weglot_get_version', $options['versions'][ $field ] );
	}

	/**
	 * @param bool $compatibility
	 *
	 * @return bool
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_has_first_settings( $compatibility = false ) {
		$options = $this->get_options();

		if ( ! $compatibility || array_key_exists( 'has_first_settings', $options ) ) {
			return $options['has_first_settings'];
		}

		$options = $this->get_options_from_v2();

		return $options['has_first_settings'];
	}

	/**
	 * @return array<int|string,mixed>
	 * @throws Exception
	 * @since 2.0
	 * @version 3.0.0
	 */
	public function get_options() {
		$api_key         = $this->get_api_key();
		$api_key_private = $this->get_api_key_private();

		$page_param = '';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( isset( $_GET['page'] ) ) {
			$raw_page   = wp_unslash( $_GET['page'] );
			$page       = is_array( $raw_page ) ? reset( $raw_page ) : $raw_page;
			$page_param = is_scalar( $page ) ? sanitize_text_field( (string) $page ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$is_weglot_settings_page = ( $page_param !== '' && strpos( $page_param, 'weglot-settings' ) !== false );
		if ( Helper_Is_Admin::is_wp_admin() && $api_key_private && $is_weglot_settings_page ) {
			if ( $this->version_service_weglot->get_version_from_api_key_private( $api_key_private ) === 2 ) {
				$response = $this->get_options_from_api_with_api_key( $api_key_private, true );
			} else {
				$response = $this->get_options_from_api_with_api_key( $api_key_private );
			}
		} else {
			if ( (( ! Helper_Is_Admin::is_wp_admin() && $api_key ) || ( Helper_Is_Admin::is_wp_admin() && ! $is_weglot_settings_page && $api_key ) )) {
				$response = $this->get_options_from_cdn_with_api_key( $api_key );
			} else {
				if ( $this->version_service_weglot->get_version_from_api_key_private( $api_key_private ) === 2 ) {
					$response = $this->get_options_from_cdn_with_api_key( $api_key_private );
					if(
						! $response['success'] ||
						isset( $response['result']['error'] ) ||
						( isset( $response['result']['status'] ) && 200 !== (int) $response['result']['status'] )
					){
						return $this->get_options_from_v2();
					}
				}else{
					return $this->get_options_from_v2();
				}
			}
		}

		if ( ! array_key_exists( 'result', $response ) ) {
			return $this->get_options_from_v2();
		}

		$options = $response['result'];

		if (
			is_array( $options )
			&& isset( $options['error'] )
			&& is_string( $options['error'] )
			&& $options['error'] === 'Project settings not found'
		) {
			return $this->get_options_from_v2();
		}

		if ( $api_key_private ) {
			$options['api_key_private'] = $api_key_private;
		}

		$is_v2 = $this->version_service_weglot->get_version_from_api_key_private( $api_key_private ) === 2;
		if ( ! $is_v2 && ! isset( $options['api_key'] ) ) {
			return $options;
		}

		if ( $is_v2 ) {
			if ( isset( $options['customSettings'] ) && is_string( $options['customSettings'] ) ) {
				$decoded = json_decode( $options['customSettings'], true );
				if ( is_array( $decoded ) ) {
					$options['custom_settings'] = $decoded;
				}
				unset( $options['customSettings'] );
			}

			if ( ! isset( $options['language_from'] ) && isset( $options['original_language'] ) && is_string( $options['original_language'] ) && '' !== $options['original_language'] ) {
				$options['language_from'] = $options['original_language'];
			}

			$options = apply_filters( 'weglot_get_options', array_merge( $this->options_bdd_default, $this->get_options_bdd_v3(), $options ) );
			$options = (array) Morphism::map( 'WeglotWP\Models\Schema_Option_V3', $options );
		} else {
			$options = apply_filters( 'weglot_get_options', array_merge( $this->options_bdd_default, $this->get_options_bdd_v3(), $options ) );
			$options = (array) Morphism::map( 'WeglotWP\Models\Schema_Option_V3', $options );
		}

		if ( ! isset( $options['languages'] ) && isset( $options['destination_language'] ) ) {
			$options['languages'] = $options['destination_language'];
		}

		if ( ( ! isset( $options['language_from'] ) || '' === $options['language_from'] ) && isset( $options['original_language'] ) && is_string( $options['original_language'] ) ) {
			$options['language_from'] = $options['original_language'];
		}

		$destinations_languages = array_column( $options['destination_language'], 'language_to' );

		if ( $is_v2 ) {
			// Exclusive: a site moved from Weglot 1 keeps its public key and a weglot_slugs_cache
			// that never expires, whose slugs must not be mixed with the Weglot 2 ones.
			$slug_translation_v2 = weglot_get_service( Slug_Translation_V2_Service_Weglot::class );
			if ( $slug_translation_v2 instanceof Slug_Translation_V2_Service_Weglot ) {
				$slugs = $slug_translation_v2->get_slugs( $options, $api_key_private, array_map( 'strval', $destinations_languages ) );
			}
		} elseif ( Helper_Is_Admin::is_wp_admin() && $api_key_private && $is_weglot_settings_page ) {
			$slugs = $this->get_slugs_from_api_with_api_key( $api_key_private, $destinations_languages );
		} else {
			if ( ( ! Helper_Is_Admin::is_wp_admin() && $api_key ) || ( Helper_Is_Admin::is_wp_admin() && ! $is_weglot_settings_page ) ) {
				$slugs = $this->get_slugs_from_cache_with_api_key( $api_key_private, $destinations_languages );
			}
		}
		if ( isset( $slugs ) && is_array( $slugs ) ) {
			$options['custom_urls'] = $this->array_merge_recursive_ex( $options['custom_urls'], $slugs );
		}

		return $options;
	}

	/**
	 * @param array<int|string,mixed> $array1
	 * @param array<int|string,mixed> $array2
	 *
	 * @return array<int|string,mixed>
	 * @throws Exception
	 * @since 2.0
	 * @version 3.0.0
	 */
	public function array_merge_recursive_ex( array $array1, array $array2 ) {
		$merged = $array1;

		foreach ( $array2 as $key => & $value ) {
			if ( is_array( $value ) && isset( $merged[ $key ] ) && is_array( $merged[ $key ] ) ) {
				$merged[ $key ] = $this->array_merge_recursive_ex( $merged[ $key ], $value );
			} elseif ( is_numeric( $key ) ) {
				if ( ! in_array( $value, $merged ) ) {
					$merged[] = $value;
				}
			} else {
				$merged[ $key ] = $value;
			}
		}

		return $merged;
	}

	/**
	 * Whether the v1 API key is supplied by the WEGLOT_API_KEY constant rather than the database.
	 *
	 * On a v1 project this is the key the translation client authenticates with, so a host that
	 * keeps secrets out of the database needs it alongside WEGLOT_API_KEY_PRIVATE.
	 *
	 * @return bool
	 * @since 6.3
	 */
	public function has_api_key_constant() {
		return defined( 'WEGLOT_API_KEY' ) && '' !== trim( (string) constant( 'WEGLOT_API_KEY' ) );
	}

	/**
	 * Persists the v1 API key, unless it is supplied by the WEGLOT_API_KEY constant.
	 *
	 * @param string $api_key
	 * @return void
	 * @since 6.3
	 */
	public function set_api_key( $api_key ) {
		if ( $this->has_api_key_constant() ) {
			return;
		}

		update_option( sprintf( '%s-%s', WEGLOT_SLUG, 'api_key' ), $api_key );
	}

	/**
	 * Whether the API key is supplied by the WEGLOT_API_KEY_PRIVATE constant rather than the database.
	 *
	 * Hosts that keep secrets outside the database (WordPress VIP environment variables, Docker
	 * secrets, .env files) define the constant in their configuration. When they do, the key is
	 * read-only: the settings screen shows it disabled and never writes it back.
	 *
	 * @return bool
	 * @since 6.3
	 */
	public function has_api_key_private_constant() {
		// constant() rather than the bare name: the constant is defined by the host, so PHPStan
		// cannot discover it and reports it as unknown.
		return defined( 'WEGLOT_API_KEY_PRIVATE' ) && '' !== trim( (string) constant( 'WEGLOT_API_KEY_PRIVATE' ) );
	}

	/**
	 * @return string
	 * @since 3.0.0
	 */
	public function get_api_key_private() {
		if ( $this->has_api_key_private_constant() ) {
			return trim( (string) constant( 'WEGLOT_API_KEY_PRIVATE' ) );
		}

		return get_option( sprintf( '%s-%s', WEGLOT_SLUG, 'api_key_private' ) );
	}

	/**
	 * Masks an API key down to its last 4 characters, keeping the "wg_" version prefix.
	 *
	 * The mask has the same length as the key: the v2 onboarding script rejects shorter values
	 * before asking the server to validate them.
	 *
	 * @param string $api_key
	 * @return string
	 * @since 6.5
	 */
	public function mask_api_key( $api_key ) {
		$prefix = 0 === strpos( $api_key, 'wg_' ) ? 'wg_' : '';
		$secret = (string) substr( $api_key, strlen( $prefix ) );

		if ( strlen( $secret ) <= 4 ) {
			return $prefix . str_repeat( '•', strlen( $secret ) );
		}

		return $prefix . str_repeat( '•', strlen( $secret ) - 4 ) . substr( $secret, -4 );
	}

	/**
	 * The API key as the settings screens display it: masked when it comes from the constant.
	 *
	 * @return string
	 * @since 6.5
	 */
	public function get_displayed_api_key_private() {
		$api_key_private = (string) $this->get_api_key_private();

		return $this->has_api_key_private_constant() ? $this->mask_api_key( $api_key_private ) : $api_key_private;
	}

	/**
	 * The API key a settings form submitted, or the constant when one is defined.
	 *
	 * The screens only display a masked copy of the constant, so whatever the browser sends back
	 * must never be used in its place.
	 *
	 * @param string $submitted_api_key
	 * @return string
	 * @since 6.5
	 */
	public function resolve_submitted_api_key_private( $submitted_api_key ) {
		return $this->has_api_key_private_constant() ? $this->get_api_key_private() : $submitted_api_key;
	}

	/**
	 * Persists the API key, unless it is supplied by the WEGLOT_API_KEY_PRIVATE constant.
	 *
	 * @param string $api_key_private
	 * @return void
	 * @since 6.3
	 */
	public function set_api_key_private( $api_key_private ) {
		if ( $this->has_api_key_private_constant() ) {
			return;
		}

		update_option( sprintf( '%s-%s', WEGLOT_SLUG, 'api_key_private' ), $api_key_private );
	}


	/**
	 * @param array<int|string,mixed> $options
	 *
	 * @return array<string,mixed>
	 * @since 3.0.0
	 */
	public function save_options_to_weglot_v2( $options ) {
		$api_key_private = isset( $options['api_key_private'] ) && is_string( $options['api_key_private'] ) && '' !== $options['api_key_private']
			? $options['api_key_private']
			: $this->get_api_key_private();

		return $this->patch_project_settings(
			array(
				'customSettings' => wp_json_encode( $options['custom_settings'] ),
			),
			$api_key_private
		);
	}

	/**
	 * Sends the given project settings fields (camelCase, as PATCH /projects/settings takes them).
	 *
	 * @param array<string,mixed> $fields
	 * @param string              $api_key_private
	 *
	 * @return array<string,mixed> success, plus code and the decoded error body (body) on a refusal.
	 * @since 6.5.3
	 */
	public function patch_project_settings( array $fields, $api_key_private ) {
		$body = wp_json_encode( $fields );
		if ( false === $body ) {
			return array(
				'success' => false,
				'code'    => 'json_encode_fail',
				'message' => 'Failed to encode data to JSON'
			);
		}

		$response = wp_remote_request(
			Helper_API::get_api_domain($api_key_private) . '/projects/settings',
			array(
				'method'  => 'PATCH',
				'timeout' => 45, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- PATCH write to external API requires more time than the 3s default
				'headers' => array(
					'Authorization' => 'Key ' . $api_key_private,
					'Content-Type'  => 'application/merge-patch+json',
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'success' => false );
		}

		// The API answers a rejected write (401, 403, 5xx) with a response, not a WP_Error.
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			$error_body = json_decode( wp_remote_retrieve_body( $response ), true );
			return array(
				'success' => false,
				'code'    => $code,
				'body'    => is_array( $error_body ) ? $error_body : array(),
			);
		}

		return array(
			'success' => true,
			'result'  => json_decode( wp_remote_retrieve_body( $response ), true ),
		);
	}

	/**
	 * The project settings exactly as the API returns them, for a read-modify-write: no merge
	 * with the local options, no filter, no cache, and objects kept as objects, so an empty
	 * object sent back stays {} and not [].
	 *
	 * @param string $api_key_private
	 *
	 * @return object|null Null on a network error, a non-2xx answer or an error body.
	 * @since 6.5.3
	 */
	public function get_project_settings( $api_key_private ) {
		$response = Helper_API::vip_safe_wp_remote_get(
			Helper_API::get_api_domain( $api_key_private ) . '/projects/settings',
			array(
				'timeout' => 3,
				'headers' => array(
					'Authorization' => 'Key ' . $api_key_private,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}

		$settings = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $settings ) || isset( $settings->error ) ) {
			return null;
		}

		return $settings;
	}

	/**
	 * @param array<int|string,mixed> $options
	 *
	 * @return array<string,mixed>
	 * @since 3.0.0
	 */
	public function save_options_to_weglot( $options ) {
		$json_body = wp_json_encode( $options );
		if ( false === $json_body ) {
			return [
				'success' => false,
				'code'    => 'json_encode_fail',
			];
		}

		$response = wp_remote_post( // phpcs:ignore
			sprintf( '%s/projects/settings?api_key=%s', Helper_API::get_api_url(), $options['api_key_private'] ),
			array(
				'body'    => $json_body, // phpcs:ignore.
				'timeout' => 60, // phpcs:ignore
				'headers' => array(
					'technology'   => 'wordpress',
					'Content-Type' => 'application/json; charset=utf-8',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
			);
		}

		return array(
			'success' => true,
			'result'  => json_decode( $response['body'], true ),
		);
	}

	/**
	 * @param string $key
	 *
	 * @return string|null
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_option_custom_settings( $key ) {
		$options = $this->get_options();

		if ( ! array_key_exists( 'custom_settings', $options ) || ! is_array( $options['custom_settings'] ) ) {
			return $this->get_option( $key );
		}

		if ( ! array_key_exists( $key, $options['custom_settings'] ) ) {
			return null;
		}

		return $options['custom_settings'][ $key ];
	}

	/**
	 * @param string $key
	 *
	 * @return mixed
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_option( $key ) {
		$options = $this->get_options();
		if ( ! array_key_exists( $key, $options ) ) {
			return null;
		}

		return apply_filters( 'weglot_get_option', $options[ $key ], $key, $options );
	}

	/**
	 * @param string $key
	 *
	 * @return mixed
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_option_button( $key ) {
		$options = $this->get_options();

		if (
			array_key_exists( 'custom_settings', $options ) &&
			is_array( $options['custom_settings'] ) &&
			! array_key_exists( 'button_style', $options['custom_settings'] ) &&
			$this->version_service_weglot->get_version_from_api_key_private( $this->get_api_key_private() ) === 2
		) {
			$options['custom_settings']['button_style'] = array(
				'is_dropdown' => true,
				'with_flags'  => true,
				'is_fullname'   => true,
				'with_name'   => true,
				'custom_css'  => '',
				'flag_type'   => 'rectangle_mat',
			);
		}

		if (
			array_key_exists( 'custom_settings', $options ) &&
			is_array( $options['custom_settings'] ) &&
			array_key_exists( 'button_style', $options['custom_settings'] ) &&
			is_array( $options['custom_settings']['button_style'] ) &&
			array_key_exists( $key, $options['custom_settings']['button_style'] )
		) {
			return $options['custom_settings']['button_style'][ $key ];
		}

		// Retrocompatibility v2
		if ( ! array_key_exists( $key, $options ) ) {
			return null;
		}

		return $options[ $key ];
	}

	/**
	 *
	 * Returns the array "button_style" and validate it to avoid empty option button
	 *
	 * @return void
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function validate_button_option() {
		$options = $this->get_options();
		if (
			array_key_exists( 'custom_settings', $options ) &&
			is_array( $options['custom_settings'] ) &&
			! empty( $options['custom_settings']['button_style'] )
		) {
			add_filter( 'weglot_get_options_from_cdn_cache', '__return_false' );
			$button_options = $options['custom_settings']['button_style'];
			if (
				$button_options['is_dropdown'] === false &&
				$button_options['with_flags'] === false &&
				$button_options['with_name'] === false &&
				$button_options['full_name'] === false
			) {
				$options['custom_settings']['button_style']['is_dropdown'] = true;
				$options['custom_settings']['button_style']['with_name']   = true;
				$options['custom_settings']['button_style']['full_name']   = true;
				$options['custom_settings']['button_style']['with_flags']  = true;

				$response = $this->save_options_to_weglot( $options );
				if ( $response['success'] && is_array( $response['result'] ) ) {

					$options_bdd                                                   = $this->get_options_bdd_v3();
					$options_bdd['custom_settings']['button_style']['is_dropdown'] = true;
					$options_bdd['custom_settings']['button_style']['with_name']   = true;
					$options_bdd['custom_settings']['button_style']['full_name']   = true;
					$options_bdd['custom_settings']['button_style']['with_flags']  = true;
					$this->set_options( $options_bdd );
					delete_transient( 'weglot_cache_cdn' );
				}
			}
		}
	}

	/**
	 *
	 * Returns the array "switchers" from the custom_settings or an empty array
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 3.0.0
	 */
	public function get_switchers_editor_button() {
		$options = $this->get_options();

		if ( ! empty( $options['switchers'] ) && is_array( $options['switchers'] ) ) {
			return $options['switchers'];
		}

		if (
			array_key_exists( 'custom_settings', $options ) &&
			is_array( $options['custom_settings'] ) &&
			! empty( $options['custom_settings']['switchers'] ) &&
			is_array( $options['custom_settings']['switchers'] )
		) {
			$options['switchers'] = $options['custom_settings']['switchers'];

			return $options['switchers'];
		}

		return [];
	}

	/**
	 * @param string $key
	 * @param array<string,mixed> $switcher
	 *
	 * @return mixed
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_switcher_editor_option( $key, $switcher ) {

		if ( ! empty( $switcher ) ) {
			if (
				array_key_exists( $key, $switcher )
			) {
				return $switcher[ $key ];
			}
		}

		return null;
	}

	/**
	 * @return array<int,string>
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_translate_inside_exclusions_blocks() {

		$inside_exclusions_blocks = $this->get_option( 'translate_inside_exclusions' );
		$transformed_array        = [];
		if ( empty( $inside_exclusions_blocks ) ) {
			return [];
		}
		if ( count( $inside_exclusions_blocks ) > 0 ) {
			$transformed_array = array_map( function ( $item ) {
				return $item['value'];
			}, $inside_exclusions_blocks );
		}

		return apply_filters( 'weglot_inside_exclusions_block', $transformed_array );
	}

	/**
	 * @return array<int,string>
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_exclude_blocks() {
		$exclude_blocks = $this->get_option( 'exclude_blocks' );

		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$exclude_blocks[] = 'lastmod';

		// WordPress.
		$exclude_blocks[] = '#wpadminbar';

		// Weglot Switcher.
		$exclude_blocks[] = '.menu-item-weglot a';

		// Material Icons.
		$exclude_blocks[] = '.material-icons';

		// Font Awesome.
		$exclude_blocks[] = '.fas';
		$exclude_blocks[] = '.far';
		$exclude_blocks[] = '.fad';

		// Plugin Query Monitor.
		if ( is_plugin_active( 'query-monitor/query-monitor.php' ) ) {
			$exclude_blocks[] = '#query-monitor';
			$exclude_blocks[] = '#query-monitor-main';
		}

		// Plugin Woocommerce.
		if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
			$exclude_blocks[] = '.mini-cart-counter';
			$exclude_blocks[] = '.amount'; // Added to prevent prices to pass.
			$exclude_blocks[] = 'address';
		}

		// Plugin SecuPress.
		if ( is_plugin_active( 'secupress/secupress.php' ) ) {
			$exclude_blocks[] = '#secupress-donttranslate';
		}

		// Plugin Gamipress.
		if ( is_plugin_active( 'gamipress/gamipress.php' ) ) {
			$exclude_blocks[] = '.gamipress-share-button';
		}

		return apply_filters( 'weglot_exclude_blocks', $exclude_blocks );
	}

	/**
	 * @return array<string,mixed>
	 * @throws Exception
	 * @version 3.0.0
	 * @since 3.2.1
	 */

	public function get_destination_languages() {
		$destination_languages = $this->get_option( 'destination_language' );
		if ( null === $destination_languages ) {
			$destination_languages = $this->get_option( 'languages' );
		}

		if ( is_array( $destination_languages ) ) {
			foreach ( $destination_languages as $i => $lang ) {
				if ( ! is_array( $lang ) ) {
					continue;
				}

				if ( ! array_key_exists( 'public', $lang ) && array_key_exists( 'enabled', $lang ) ) {
					$destination_languages[ $i ]['public'] = (bool) $lang['enabled'];
				}
			}
		}

		return apply_filters( 'weglot_destination_languages_full', $destination_languages );
	}

	/**
	 * @return array<string,mixed> An array of unpublications if available, or an empty array otherwise.
	 */
	public function get_page_unpublications() {
		if ( $this->version_service_weglot->get_onboarding_version() !== 2 ) {
			return array();
		}
		$unpublications = $this->get_option( 'page_unpublications' );
		return is_array( $unpublications ) ? $unpublications : array();
	}

	/**
	 * @return array<int,mixed>
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_exclude_urls() {
		$list_exclude_urls = $this->get_option( 'exclude_urls' );
		if ( null === $list_exclude_urls ) {
			$list_exclude_urls = $this->get_option( 'excluded_paths' );
		}
		if ( ! is_array( $list_exclude_urls ) ) {
			$list_exclude_urls = array();
		}

		/** @var Request_Url_Service_Weglot $request_url_services */
		$request_url_services = weglot_get_service( Request_Url_Service_Weglot::class );
		$exclude_urls         = array();

		if ( ! empty( $list_exclude_urls ) ) {
			foreach ( $list_exclude_urls as $item ) {
				if ( is_array( $item ) ) {
					$excluded_languages = null;

					$raw_excluded_languages = array();
					if ( ! empty( $item['excluded_languages'] ) && is_array( $item['excluded_languages'] ) ) {
						$raw_excluded_languages = $item['excluded_languages'];
					} elseif ( ! empty( $item['languages'] ) && is_array( $item['languages'] ) ) {
						$raw_excluded_languages = $item['languages'];
					}

					if ( ! empty( $raw_excluded_languages ) ) {
						foreach ( $raw_excluded_languages as $excluded_language ) {
							/** @var Language_Service_Weglot $language_service */
							$language_service     = weglot_get_service( Language_Service_Weglot::class );
							$excluded_languages[] = $language_service->get_language_from_internal( $excluded_language );
						}
					}

					$regex_type  = isset( $item['type'] ) ? $item['type'] : RegexEnum::CONTAIN;
					$regex_value = isset( $item['value'] ) ? $item['value'] : '';

					$regex          = new Regex( $regex_type, $request_url_services->url_to_relative( $regex_value ) );
					$exclude_urls[] = array(
						$regex,
						$excluded_languages,
						isset( $item['exclusion_behavior'] ) ? $item['exclusion_behavior'] : 'NOT_TRANSLATED',
						isset( $item['language_button_displayed'] ) ? $item['language_button_displayed'] : null,
					);
				}
			}
		}

		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/wp-login.php' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/sitemaps_xsl.xsl' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/sitemaps.xml' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/wp-cron.php' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/wp-comments-post.php' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/ct_template' ), null );
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/main-sitemap.xsl' ), null );
		// Only the permalink form is matchable: exclusions run against getPath(),
		// which strips the query string, so a "?wc-api=" pattern could never match.
		$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, '/wc-api' ), null );

		if ( ! weglot_get_translate_amp_translation() ) {
			$amp_regex      = weglot_get_service( Amp_Service_Weglot::class )->get_regex();
			$exclude_urls[] = array( new Regex( RegexEnum::CONTAIN, $amp_regex ), null );
		}

		return apply_filters( 'weglot_exclude_urls', $exclude_urls );
	}

	/**
	 * @return string
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_css_custom_inline() {
		return apply_filters( 'weglot_css_custom_inline', $this->get_option( 'override_css' ) );
	}

	/**
	 * @return string
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_flag_css() {
		return apply_filters( 'weglot_flag_css', $this->get_option( 'flag_css' ) );
	}

	/**
	 * @return int
	 * @throws Exception
	 * @since 3.0.0
	 */
	public function get_translation_engine() {
		return apply_filters( 'weglot_get_translation_engine', $this->get_option( 'translation_engine' ) );
	}


	/**
	 * @param array<string,mixed> $options
	 *
	 * @return Option_Service_Weglot
	 * @since 2.0
	 */
	public function set_options( $options ) {

		$key = sprintf( '%s-%s', WEGLOT_SLUG, 'v3' );

		update_option( $key, $options );

		wp_cache_delete( $key );

		return $this;
	}

	/**
	 * @return array<string,mixed>
	 * @since 3.0.0
	 */
	public function get_options_bdd_v3() {
		return get_option( sprintf( '%s-%s', WEGLOT_SLUG, 'v3' ), $this->options_bdd_default );
	}

	/**
	 *
	 * @param string $key
	 * @param mixed $value
	 *
	 * @return Option_Service_Weglot
	 */
	public function set_option_by_key( $key, $value ) {

		$options = $this->get_options_bdd_v3();

		$options[ $key ] = $value;

		$this->set_options( $options );

		return $this;
	}

	/**
	 * @param array<string,mixed> $response
	 * @return bool
	 * @since 3.0.0
	 */
	public function update_workspace_info_from_response( array $response ) {
		$options = $this->get_options_bdd_v3();
		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$new = array(
			'workspace_uuid'             => isset( $response['uuid'] ) ? (string) $response['uuid'] : '',
			'workspace_slug'             => isset( $response['slug'] ) ? (string) $response['slug'] : '',
			'workspace_name'             => isset( $response['name'] ) ? (string) $response['name'] : '',
			'workspace_usage_word_count' => isset( $response['usage']['wordCount'] ) ? (int) $response['usage']['wordCount'] : 0,
		);

		$changed = false;

		foreach ( $new as $k => $v ) {
			$old = array_key_exists( $k, $options ) ? $options[ $k ] : null;

			if ( 'workspace_usage_word_count' === $k ) {
				$old = is_null( $old ) ? null : (int) $old;
				$db_is_empty = is_null( $old );
			} else {
				$old = is_null( $old ) ? '' : (string) $old;
				$db_is_empty = ( '' === trim( $old ) );
			}

			if ( $db_is_empty || $old !== $v ) {
				$options[ $k ] = $v;
				$changed = true;
			}
		}

		if ( ! $changed ) {
			return false;
		}

		$this->set_options( $options );

		return true;
	}

	/**
	 * @param string $key
	 *
	 * @return mixed
	 */
	public function get_option_by_key_v3( $key ) {
		$options = $this->get_options_bdd_v3();

		if ( ! array_key_exists( $key, $options ) ) {
			return null;
		}

		return $options[ $key ];
	}

	/**
	 * @return string
	 * @throws Exception
	 * @since 2.0
	 */
	public function get_switcher_editor_css() {
		$switcher_editor_css = '';
		$switchers           = $this->get_switchers_editor_button();

		if ( is_array( $switchers ) && ! empty( $switchers ) ) {
			foreach ( $switchers as $switcher ) {
				if ( ! empty( $switcher['style']['custom_css'] ) ) {
					$switcher_editor_css .= $switcher['style']['custom_css'];
				}
			}
		}

		return $switcher_editor_css;
	}
}
