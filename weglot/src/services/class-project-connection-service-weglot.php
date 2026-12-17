<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;
use WP_Error;

/**
 * Connects the site to a Weglot project, as the Weglot 2 onboarding does.
 *
 * Shared by the onboarding AJAX handlers and the abilities, so that the admin button and an
 * agent connecting the site go through the same steps in the same order.
 *
 * @since 6.5.3
 */
class Project_Connection_Service_Weglot {

	/**
	 * Seconds the first translation's home page load may take: the page is translated during it.
	 *
	 * @since 6.5.3
	 */
	const FIRST_TRANSLATION_TIMEOUT = 15;

	/**
	 * @var Option_Service_Weglot
	 */
	private $option_services;

	/**
	 * @var Version_Service_Weglot
	 */
	private $version_services;

	/**
	 * @var Webhook_Service_Weglot
	 */
	private $webhook_services;

	/**
	 * @since 6.5.3
	 */
	public function __construct() {
		$this->option_services  = weglot_get_service( Option_Service_Weglot::class );
		$this->version_services = weglot_get_service( Version_Service_Weglot::class );
		$this->webhook_services = weglot_get_service( Webhook_Service_Weglot::class );
	}

	/**
	 * Checks the key against the API and, when it is valid, saves it with the project's webhook
	 * (Weglot 2) and API domains — what the onboarding does while the key is typed.
	 *
	 * @param string $api_key
	 * @return array<string,mixed>|WP_Error The API response, without the private key. The error's data holds the response.
	 * @since 6.5.3
	 */
	public function check_and_save_api_key( $api_key ) {
		$api_key = $this->option_services->resolve_submitted_api_key_private( $api_key );
		$is_v2   = $this->version_services->get_version_from_api_key_private( $api_key ) === 2;

		if ( $is_v2 ) {
			$response = $this->option_services->get_options_from_api_with_api_key( $api_key, true, true );
		} else {
			$response = $this->option_services->get_options_from_api_with_api_key( $api_key );
		}

		$success   = isset( $response['success'] ) && $response['success'] === true;
		$has_error = isset( $response['result'] ) && is_array( $response['result'] ) && isset( $response['result']['error'] );

		// get_options_from_api_with_api_key() adds the private key to the result; no caller
		// needs it back, and it must not reach the browser or an agent.
		if ( isset( $response['result'] ) && is_array( $response['result'] ) ) {
			unset( $response['result']['api_key_private'] );
		}

		if ( ! $success || $has_error ) {
			// The forced refresh cached the refused answer as the site's options; the next read
			// must fetch them again for the key still saved.
			delete_transient( 'weglot_cache_cdn' );
			$this->option_services->forget_memoized_options();
			return new WP_Error( 'weglot_invalid_api_key', 'Failed to retrieve project settings', array( 'response' => $response ) );
		}

		// Before the key is saved: the old webhook is deleted with the stored (old) key.
		if ( $is_v2 ) {
			$this->webhook_services->replace_webhook( $api_key );
		}

		$this->option_services->set_api_key_private( $api_key );

		// Stored trimmed like Helper_API::get_api_domain() does: the reader returns the option
		// as-is and concatenates it into request URLs.
		foreach ( array( 'api_domain', 'api_base_url' ) as $field ) {
			if ( isset( $response['result'][ $field ] ) && is_string( $response['result'][ $field ] ) && '' !== trim( $response['result'][ $field ] ) ) {
				update_option( sprintf( '%s-%s', WEGLOT_SLUG, $field ), trim( $response['result'][ $field ] ) );
			}
		}

		return $response;
	}

	/**
	 * Saves the onboarding settings to the Weglot project and locally — what the Weglot 2
	 * settings form does on submit.
	 *
	 * @param string            $api_key
	 * @param array<string,bool> $custom_settings translate_search, translate_amp and translate_email.
	 * @return true|WP_Error
	 * @since 6.5.3
	 */
	public function save_settings( $api_key, array $custom_settings ) {
		$api_key = $this->option_services->resolve_submitted_api_key_private( $api_key );

		if ( '' === $api_key || strlen( $api_key ) < 10 ) {
			return new WP_Error( 'weglot_invalid_api_key', 'Invalid API key.' );
		}

		$validation = $this->option_services->get_options_from_api_with_api_key( $api_key, true );
		if ( ! is_array( $validation ) || ! isset( $validation['success'] ) || true !== $validation['success'] ) {
			return new WP_Error( 'weglot_invalid_api_key', 'Invalid API key.' );
		}

		$this->option_services->set_api_key_private( $api_key );

		$options = $this->option_services->get_options();

		foreach ( array( 'translate_search', 'translate_amp', 'translate_email' ) as $setting ) {
			$options['custom_settings'][ $setting ] = isset( $custom_settings[ $setting ] ) && true === $custom_settings[ $setting ];
		}

		$backup             = false;
		$has_first_settings = $this->option_services->get_has_first_settings();
		if ( $has_first_settings ) {
			$backup = get_option( 'weglot_settings_backup' );
			if ( $backup && is_array( $backup ) && isset( $backup['custom_settings'] ) && is_array( $backup['custom_settings'] ) ) {
				$options['custom_settings'] = array_merge(
					isset( $options['custom_settings'] ) ? $options['custom_settings'] : array(),
					$backup['custom_settings']
				);
			}
		}

		$api_response = $this->option_services->save_options_to_weglot_v2( $options );

		if ( ! $api_response['success'] ) {
			return new WP_Error( 'weglot_settings_not_saved', 'Error while saving to Weglot API', array( 'http_code' => isset( $api_response['code'] ) && is_int( $api_response['code'] ) ? $api_response['code'] : 0 ) );
		}

		$options_bdd = $this->option_services->get_options_bdd_v3();
		foreach ( array( 'translate_search', 'translate_amp', 'translate_email' ) as $setting ) {
			$options_bdd['custom_settings'][ $setting ] = isset( $custom_settings[ $setting ] ) && true === $custom_settings[ $setting ];
		}

		if ( $backup && is_array( $backup ) ) {
			foreach ( array( 'custom_urls', 'menu_switcher', 'flag_css', 'active_wc_reload' ) as $key ) {
				if ( isset( $backup[ $key ] ) ) {
					$options_bdd[ $key ] = $backup[ $key ];
				}
			}
			if ( isset( $backup['custom_settings'] ) && is_array( $backup['custom_settings'] ) ) {
				$options_bdd['custom_settings'] = array_merge(
					isset( $options_bdd['custom_settings'] ) ? $options_bdd['custom_settings'] : array(),
					$backup['custom_settings']
				);
			}
			delete_option( 'weglot_settings_backup' );
		}

		$this->option_services->set_options( $options_bdd );

		// Delete the transient so the next request re-fetches raw API data.
		// Storing post-Morphism options here would corrupt the transient and
		// cause double-mapping issues on the next get_options() call.
		delete_transient( 'weglot_cache_cdn' );

		return true;
	}

	/**
	 * Requests the home page in the first destination language, so the page is translated and
	 * its words reach the Weglot project — what the hidden iframe of the admin dashboard does
	 * after the connection, from the server.
	 *
	 * The languages come from the options loaded for this request: call it in a request that
	 * follows the connection, not in the one that made it.
	 *
	 * @return array{language: string, url: string, status: string, http_code: int}|WP_Error Status "loaded": the page answered 2xx without a Weglot error marker.
	 * @since 6.5.3
	 */
	public function request_first_translation() {
		$api_key = $this->option_services->get_api_key_private();
		if ( ! is_string( $api_key ) || '' === $api_key ) {
			return new WP_Error( 'weglot_not_connected', 'Weglot is not connected to a project.' );
		}

		/** @var Language_Service_Weglot $language_services */
		$language_services = weglot_get_service( Language_Service_Weglot::class );
		// Private languages included: the request below carries the Weglot-Private header.
		$languages = $language_services->get_destination_languages( true );
		if ( ! isset( $languages[0] ) ) {
			// Right after weglot/add-language, the settings cached for 5 minutes can still list no
			// language (the API lists a new pair after a few seconds): read them again once.
			delete_transient( 'weglot_cache_cdn' );
			$this->option_services->forget_memoized_options();
			$languages = $language_services->get_destination_languages( true );
		}
		if ( ! isset( $languages[0] ) ) {
			return new WP_Error( 'weglot_no_destination_language', 'The Weglot project has no destination language.' );
		}

		/** @var Request_Url_Service_Weglot $request_url_services */
		$request_url_services = weglot_get_service( Request_Url_Service_Weglot::class );
		$url                  = $request_url_services->create_url_object( home_url( '/' ) )->getForLanguage( $languages[0] );
		if ( ! is_string( $url ) || '' === $url ) {
			return new WP_Error( 'weglot_no_translated_url', 'The translated home page URL could not be built.' );
		}

		$response = Helper_API::vip_safe_wp_remote_get(
			$url,
			array(
				'timeout'   => self::FIRST_TRANSLATION_TIMEOUT, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- the page is translated during this request
				'headers'   => array( 'Weglot-Private' => '1' ),
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);

		$http_code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		// A failed translation still answers 200, with the untranslated page and this marker.
		$loaded = $http_code >= 200 && $http_code < 300 && false === strpos( wp_remote_retrieve_body( $response ), '<!--Weglot error' );

		return array(
			'language'  => $languages[0]->getExternalCode(),
			'url'       => $url,
			'status'    => $loaded ? 'loaded' : 'error',
			'http_code' => $http_code,
		);
	}
}
