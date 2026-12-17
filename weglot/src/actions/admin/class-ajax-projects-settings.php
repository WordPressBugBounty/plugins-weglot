<?php


namespace WeglotWP\Actions\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Models\Hooks_Interface_Weglot;
use WeglotWP\Services\Project_Connection_Service_Weglot;

/**
 * Ajax_Projects_Settings
 *
 * @since 3.0.0
 */
class Ajax_Projects_Settings implements Hooks_Interface_Weglot {

	/**
	 * @return void
	 * @since 3.0.0
	 * @see Hooks_Interface_Weglot
	 *
	 */
	public function hooks() {
		// Registered unconditionally on purpose. The previous is_wp_admin() guard required the
		// referer to contain "wp-admin", which a site sending Referrer-Policy: origin (or
		// same-origin, strict-origin, no-referrer) truncates to the bare origin: the action was
		// then never registered and admin-ajax answered "0" with a 400. A wp_ajax_ hook is only
		// reachable through admin-ajax.php by a logged-in user, and the callback already checks
		// manage_options and the nonce, so the guard added no protection.
		add_action( 'wp_ajax_get_project_settings', array( $this, 'get_project_settings' ) );
	}

	/**
	 * Get project settings from CDN using API key
	 *
	 * @return void
	 * @since 3.0.0
	 */
	public function get_project_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}

		check_ajax_referer( 'weglot_get_project_settings', 'security' );

		if ( ! isset( $_POST['api_key'] ) ) { //phpcs:ignore
			wp_send_json_error( array( 'message' => 'API key is required' ) );
		}

		$api_key  = sanitize_text_field( wp_unslash( $_POST['api_key'] ) ); //phpcs:ignore
		$response = weglot_get_service( Project_Connection_Service_Weglot::class )->check_and_save_api_key( $api_key );

		if ( is_wp_error( $response ) ) {
			$error_data = $response->get_error_data();
			wp_send_json_error( array(
				'message'  => $response->get_error_message(),
				'response' => is_array( $error_data ) && isset( $error_data['response'] ) ? $error_data['response'] : null,
			) );
		}

		if ( isset( $response['result']['languages'] ) && is_array( $response['result']['languages'] ) && ! empty( $response['result']['languages'] ) ) {
			$first_target_lang = $response['result']['languages'][0];
			if ( isset( $first_target_lang['language_to'] ) ) {
				$iframe_url = home_url( '/' . $first_target_lang['language_to'] . '/' );
				$response['iframe_url'] = $iframe_url;
			}
		}

		wp_send_json_success( $response );
	}
}
