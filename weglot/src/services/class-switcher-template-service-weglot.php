<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;

/**
 * The language switcher templates published on the Weglot CDN (versions.json).
 *
 * @since 6.5.3
 */
class Switcher_Template_Service_Weglot {

	/**
	 * Transient value remembering that versions.json could not provide a template.
	 */
	const TEMPLATE_HASH_NOT_FOUND = 'not_found';

	/**
	 * Retrieves the hash information for a given template name.
	 * The method fetches template version data from a remote JSON file,
	 * and caches the retrieved data in a transient for a week.
	 *
	 * Failures are cached too, for a few minutes: this runs on every page view, and an
	 * unreachable versions.json would otherwise block each one on the HTTP timeout.
	 *
	 * @param string $template_name The name of the template to fetch the hash for.
	 *
	 * @return array<string,mixed>|null An array containing the template data if found, or null if the template is not found or if an error occurs.
	 * @since 6.5.3
	 */
	public function get_template_hash( $template_name ) {
		$transient_key = 'template_hash_' . sanitize_key( $template_name );

		$template_data = get_transient( $transient_key );
		if ( self::TEMPLATE_HASH_NOT_FOUND === $template_data ) {
			return null;
		}
		if ( false !== $template_data ) {
			return is_array( $template_data ) ? $template_data : null;
		}

		$template = $this->find_template( $this->fetch_templates(), $template_name );
		if ( null === $template ) {
			set_transient( $transient_key, self::TEMPLATE_HASH_NOT_FOUND, 5 * MINUTE_IN_SECONDS );
			return null;
		}

		set_transient( $transient_key, $template, WEEK_IN_SECONDS );
		return $template;
	}

	/**
	 * Every template of versions.json, uncached: the admin path wants the current hash.
	 *
	 * @return array<int,array<string,mixed>>|null The templates, or null on any failure.
	 * @since 6.5.3
	 */
	public function fetch_templates() {
		$url = esc_url( Helper_API::get_tpl_switchers_url() . 'versions.json' );

		$response = Helper_API::vip_safe_wp_remote_get( $url, array( 'timeout' => 3 ) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['templates'] ) || ! is_array( $data['templates'] ) ) {
			return null;
		}

		return array_values( array_filter( $data['templates'], 'is_array' ) );
	}

	/**
	 * @param array<int,array<string,mixed>>|null $templates
	 * @param string                              $template_name
	 * @return array<string,mixed>|null
	 * @since 6.5.3
	 */
	public function find_template( $templates, $template_name ) {
		if ( null === $templates ) {
			return null;
		}

		foreach ( $templates as $template ) {
			if ( isset( $template['name'] ) && $template['name'] === $template_name ) {
				return $template;
			}
		}

		return null;
	}
}
