<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;
use WP_Error;

/**
 * Invites the owner of a partner-provisioned Weglot workspace (POST /projects/claim).
 *
 * @since 6.5.3
 */
class Project_Invitation_Service_Weglot {

	/**
	 * The API answers 422 with one of these details when the workspace already has an owner or
	 * an owner invitation: the invitation is done, not failed.
	 */
	const ALREADY_INVITED_DETAILS = array(
		'This role cannot be assigned through an invitation.',
		'This email is already invited in the workspace.',
	);

	/**
	 * @var Option_Service_Weglot
	 */
	private $option_services;

	/**
	 * @var Version_Service_Weglot
	 */
	private $version_services;

	/**
	 * @since 6.5.3
	 */
	public function __construct() {
		$this->option_services  = weglot_get_service( Option_Service_Weglot::class );
		$this->version_services = weglot_get_service( Version_Service_Weglot::class );
	}

	/**
	 * Invites this email address to become Owner of the workspace of the connected project,
	 * authenticated with the stored private key. A workspace takes a single owner invitation.
	 *
	 * @param string $email
	 * @return array{status: string}|WP_Error Status "invited", or "already_invited" when the workspace has an owner or a pending invitation.
	 * @since 6.5.3
	 */
	public function invite_user( $email ) {
		$api_key = $this->option_services->get_api_key_private();
		if ( ! is_string( $api_key ) || '' === $api_key || $this->version_services->get_version_from_api_key_private( $api_key ) !== 2 ) {
			return new WP_Error( 'weglot_not_connected', 'Weglot is not connected to a Weglot 2 project.', array( 'status' => 409 ) );
		}

		if ( ! is_string( $email ) || ! is_email( $email ) ) {
			return new WP_Error( 'weglot_invalid_email', 'The email address is invalid.', array( 'status' => 400 ) );
		}

		$body = wp_json_encode( array( 'email' => $email ) );
		if ( false === $body ) {
			return new WP_Error( 'weglot_invalid_email', 'The email address is invalid.', array( 'status' => 400 ) );
		}

		// The claim must reach the region that holds the project: the API host stored at connection.
		$response = wp_remote_post( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_post_wp_remote_post
			Helper_API::get_api_domain( $api_key, 'api_base_url' ) . '/projects/claim',
			array(
				'timeout' => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- the invitation is sent during this request
				'headers' => array(
					'Authorization' => 'Key ' . $api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'weglot_invite_failed', 'The Weglot API could not be reached.', array( 'status' => 502 ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return array( 'status' => 'invited' );
		}

		$error  = json_decode( wp_remote_retrieve_body( $response ), true );
		$detail = is_array( $error ) && isset( $error['detail'] ) && is_string( $error['detail'] ) ? $error['detail'] : '';

		// Only validation errors carry violations: an unmatched 422 must not send the agent after
		// another email for a workspace that cannot take one.
		if ( 422 === $code && is_array( $error ) && isset( $error['violations'] ) ) {
			return new WP_Error(
				'weglot_invalid_email',
				'The email address was refused by Weglot.',
				array(
					'status' => 400,
					'detail' => $detail,
				)
			);
		}

		if ( 422 === $code && in_array( $detail, self::ALREADY_INVITED_DETAILS, true ) ) {
			return array( 'status' => 'already_invited' );
		}

		return new WP_Error(
			'weglot_invite_failed',
			'The Weglot API refused the invitation.',
			array(
				// A 5xx or no answer may pass on retry; a 4xx is the same refusal next time.
				'status'    => $code >= 400 && $code < 500 ? ( 422 === $code ? 422 : 409 ) : 502,
				'http_code' => $code,
				'detail'    => $detail,
			)
		);
	}
}
