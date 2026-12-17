<?php

namespace WeglotWP\Actions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;
use WeglotWP\Models\Hooks_Interface_Weglot;
use WeglotWP\Services\Language_Service_Weglot;
use WeglotWP\Services\Option_Service_Weglot;
use WeglotWP\Services\Project_Connection_Service_Weglot;
use WeglotWP\Services\Project_Invitation_Service_Weglot;
use WeglotWP\Services\Project_Rules_Service_Weglot;
use WeglotWP\Services\Request_Url_Service_Weglot;
use WeglotWP\Services\Switcher_Template_Service_Weglot;
use WeglotWP\Services\User_Api_Service_Weglot;
use WeglotWP\Services\Version_Service_Weglot;
use stdClass;
use WP_Error;

/**
 * Abilities (WordPress Abilities API, WP 6.9+) that connect the site to a Weglot 2 project
 * without the admin screens, for site builders that drive WordPress through an agent.
 *
 * Only the key-taking abilities receive the private key; it never appears in an output or an
 * error. Abilities taking the key must stay on POST through REST: the run controller sends the
 * input of a readonly ability (GET) or of a destructive and idempotent one (DELETE) in the URL.
 *
 * Registered only on sites that opt in (weglot_abilities_enabled): one integrator needs them, not
 * every install. Each call is checked against an optional IP allowlist, then rate limited per user
 * and per ability, to stop an agent stuck in a retry loop from spending the word quota.
 *
 * @since 6.5.3
 */
class Abilities_Weglot implements Hooks_Interface_Weglot {

	const CATEGORY = 'weglot';

	const RATE_LIMIT_TRANSIENT_PREFIX = 'weglot_ability_calls_';

	const RATE_LIMIT_WINDOW = 60;

	/**
	 * Seconds weglot/add-language polls at most for Weglot to list the language it added to a
	 * project that had none. It bounds the polling only: the home page load that follows can take
	 * Project_Connection_Service_Weglot::FIRST_TRANSLATION_TIMEOUT more, and the agent calling the
	 * ability never reads the result if its HTTP timeout is shorter than the whole call.
	 */
	const FIRST_TRANSLATION_DEADLINE = 15;

	/**
	 * Weglot listed a new language about 6 seconds after creating it on staging (2026-12-08).
	 */
	const FIRST_TRANSLATION_POLL_INTERVAL = 3;

	/**
	 * Replaced by the tests, which must not sleep.
	 *
	 * @var callable(int): void|null
	 */
	private static $sleeper = null;

	/**
	 * Replaced by the tests, with the sleeper.
	 *
	 * @var callable(): float|null
	 */
	private static $clock = null;

	/**
	 * @return void
	 * @since 6.5.3
	 */
	public function hooks() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * @return void
	 * @since 6.5.3
	 */
	public function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) || ! $this->is_enabled() ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Weglot', 'weglot' ),
				'description' => __( 'Connect the site to a Weglot project and translate it.', 'weglot' ),
			)
		);
	}

	/**
	 * @return void
	 * @since 6.5.3
	 */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) || ! $this->is_enabled() ) {
			return;
		}

		$meta = array(
			'public'       => true,
			'show_in_rest' => true,
		);

		wp_register_ability(
			'weglot/setup',
			array(
				'label'               => __( 'Set up Weglot', 'weglot' ),
				'description'         => __( 'Connects the site to the Weglot project of a private API key (sk_…) and completes the Weglot onboarding: checks the key against the Weglot API, saves it on the site and replaces the current Weglot connection (key, webhook, API domains), then saves the settings to the project and on the site. The admin then shows the Weglot dashboard, without the first-translation popup. The result\'s "languages" lists the project\'s destination languages and can be empty: a project can be created without one. Refuses to replace a different key already saved unless "replace" is true. Error "weglot_invalid_api_key" means nothing was saved; error "weglot_api_unavailable" means nothing was saved and the call can be retried later; error "weglot_settings_not_saved" means the key was saved but not the settings: call again with the same key to retry, unless its "http_code" is 401 or 403. Next, if "languages" is not empty, run "weglot/request-first-translation"; if it is empty, add a language with "weglot/add-language", which then requests the first translation itself.', 'weglot' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'api_key'          => array(
							'type'        => 'string',
							'description' => __( 'Weglot private API key of a Weglot 2 project.', 'weglot' ),
							'pattern'     => '^sk_',
							'minLength'   => 35,
						),
						'replace'          => array(
							'type'        => 'boolean',
							'description' => __( 'Replace a different key already saved on the site.', 'weglot' ),
							'default'     => false,
						),
						'translate_search' => array(
							'type'        => 'boolean',
							'description' => __( 'Enable multilingual search.', 'weglot' ),
						),
						'translate_amp'    => array(
							'type'        => 'boolean',
							'description' => __( 'Translate AMP pages.', 'weglot' ),
						),
						'translate_email'  => array(
							'type'        => 'boolean',
							'description' => __( 'Translate the emails sent by the site.', 'weglot' ),
						),
					),
					'required'             => array( 'api_key' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $this->project_output_schema(),
				'execute_callback'    => array( $this, 'setup' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						// Not readonly, never destructive + idempotent: both would move the key into the URL.
						'annotations' => array(
							'readonly'    => false,
							'destructive' => true,
							'idempotent'  => false,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/request-first-translation',
			array(
				'label'               => __( 'Request the first translation', 'weglot' ),
				'description'         => __( 'Loads the home page in the first destination language of the connected Weglot project, so it is translated. Status "loaded" means the page answered without a Weglot error, not that the words were confirmed in the project. Uses words from the project quota: run it right after weglot/setup when its "languages" is not empty. weglot/add-language already requests it when it adds the project\'s first language: after weglot/add-language, run it only when its "first_translation" status is "pending", or when the weglot/add-language call did not answer. Error "weglot_no_destination_language" (409) means the project has no destination language yet; Weglot lists a new language a few seconds after it is added: retry once after about 30 seconds.', 'weglot' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'language'  => array( 'type' => 'string' ),
						'url'       => array( 'type' => 'string' ),
						'status'    => array(
							'type' => 'string',
							'enum' => array( 'loaded', 'error' ),
						),
						'http_code' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'language', 'url', 'status', 'http_code' ),
				),
				'execute_callback'    => array( $this, 'request_first_translation' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/invite-owner',
			array(
				'label'               => __( 'Invite the Weglot project owner', 'weglot' ),
				'description'         => __( 'Sends an invitation to this email address to become Owner of the Weglot workspace of the connected project, so the site owner can manage it in the Weglot dashboard. A workspace takes a single owner invitation: send it once, with the right address. Status "already_invited" means the workspace already has an owner or a pending invitation, possibly for another address: this ability cannot change or resend it.', 'weglot' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'email' => array(
							'type'        => 'string',
							'format'      => 'email',
							'description' => __( 'Email address of the site owner.', 'weglot' ),
						),
					),
					'required'             => array( 'email' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => array(
							'type' => 'string',
							'enum' => array( 'invited', 'already_invited' ),
						),
					),
					'required'   => array( 'status' ),
				),
				'execute_callback'    => array( $this, 'invite_owner' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		$settings_errors = __( 'Error "weglot_settings_rejected" means Weglot refused the settings: nothing was changed and the same call will be refused again. Error "weglot_settings_not_saved" or "weglot_settings_unavailable" means nothing was changed: retry later.', 'weglot' );

		wp_register_ability(
			'weglot/set-auto-switch',
			array(
				'label'               => __( 'Set the automatic language redirection', 'weglot' ),
				/* translators: %s: description of the settings errors. */
				'description'         => sprintf( __( 'Turns on or off the redirection of first-time visitors to the version of the site in their browser language, and sets the language used when the browser language is not translated ("fallback", the source or a destination language of the project; null removes it, omitted keeps it). %s', 'weglot' ), $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'enabled'  => array(
							'type'        => 'boolean',
							'description' => __( 'Redirect visitors to their browser language.', 'weglot' ),
						),
						'fallback' => array(
							'type'        => array( 'string', 'null' ),
							'description' => __( 'Language code used when the browser language is not translated, e.g. en.', 'weglot' ),
						),
					),
					'required'             => array( 'enabled' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'auto_switch'          => array( 'type' => 'boolean' ),
						'auto_switch_fallback' => array( 'type' => array( 'string', 'null' ) ),
					),
					'required'   => array( 'auto_switch', 'auto_switch_fallback' ),
				),
				'execute_callback'    => array( $this, 'set_auto_switch' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/add-custom-css',
			array(
				'label'               => __( 'Add custom CSS', 'weglot' ),
				/* translators: %s: description of the settings errors. */
				'description'         => sprintf( __( 'Adds CSS rules after the custom CSS of the Weglot project, for example to style the language switcher. The CSS already there, including what was added from the Weglot dashboard, is kept. Status "unchanged" means these rules were already there. The CSS cannot contain "<". Backslashes are removed the next time the Weglot settings are saved from the WordPress admin. %s', 'weglot' ), $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'css' => array(
							'type'        => 'string',
							'description' => __( 'CSS rules to add.', 'weglot' ),
							'minLength'   => 1,
							'maxLength'   => 10000,
						),
					),
					'required'             => array( 'css' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => array(
							'type' => 'string',
							'enum' => array( 'added', 'unchanged' ),
						),
					),
					'required'   => array( 'status' ),
				),
				'execute_callback'    => array( $this, 'add_custom_css' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		$css_fields = __( '"css" is the CSS of the Weglot dashboard, "front_css" the CSS the site prints; they are normally the same. When "css" is empty, start the edit from "front_css": it is the CSS the site shows. CSS set on a single language switcher is not part of it.', 'weglot' );

		wp_register_ability(
			'weglot/get-custom-css',
			array(
				'label'               => __( 'Get the custom CSS', 'weglot' ),
				/* translators: %s: description of the two CSS fields. */
				'description'         => sprintf( __( 'Returns the custom CSS of the Weglot project, to edit it and send it back whole with "weglot/set-custom-css" and the "version" returned here. %s', 'weglot' ), $css_fields ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'css'       => array( 'type' => 'string' ),
						'front_css' => array( 'type' => 'string' ),
						'version'   => array( 'type' => 'string' ),
					),
					'required'   => array( 'css', 'front_css', 'version' ),
				),
				'execute_callback'    => array( $this, 'get_custom_css' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/set-custom-css',
			array(
				'label'               => __( 'Replace the custom CSS', 'weglot' ),
				/* translators: %s: description of the settings errors. */
				'description'         => sprintf( __( 'Replaces the whole custom CSS of the Weglot project with "css", both in the Weglot dashboard and in the CSS the site prints. Read it first with "weglot/get-custom-css" and pass the "version" it returned: error "weglot_css_changed" means the CSS changed since that read and nothing was written; read it again, redo the edit and send it again. Status "unchanged" means the CSS was already this. When the "css" read is empty, start the edit from "front_css": it is the CSS the site shows. CSS longer than 10000 characters cannot be sent: edit it from the Weglot dashboard. To remove all of it, use "weglot/clear-custom-css". CSS set on a single language switcher is kept. The CSS cannot contain "<". Backslashes are removed the next time the Weglot settings are saved from the WordPress admin. %s', 'weglot' ), $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'css'     => array(
							'type'        => 'string',
							'description' => __( 'The whole new custom CSS.', 'weglot' ),
							'minLength'   => 1,
							'maxLength'   => 10000,
						),
						'version' => array(
							'type'        => 'string',
							'description' => __( 'The version returned by weglot/get-custom-css.', 'weglot' ),
							'pattern'     => '^[0-9a-f]{32}$',
						),
					),
					'required'             => array( 'css', 'version' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'  => array(
							'type' => 'string',
							'enum' => array( 'updated', 'unchanged' ),
						),
						'version' => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'version' ),
				),
				'execute_callback'    => array( $this, 'set_custom_css' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						// Never destructive + idempotent: the CSS would move into the URL (DELETE).
						'annotations' => array(
							'readonly'    => false,
							'destructive' => true,
							'idempotent'  => false,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/clear-custom-css',
			array(
				'label'               => __( 'Remove the custom CSS', 'weglot' ),
				/* translators: %s: description of the settings errors. */
				'description'         => sprintf( __( 'Removes the custom CSS of the Weglot project, both in the Weglot dashboard and in the CSS the site prints, including CSS added from the dashboard. CSS set on a single language switcher is kept. "previous_css" (dashboard) and "previous_front_css" (site) return what was removed, so it can be put back with "weglot/add-custom-css" (10000 characters at most, without "<"). Status "unchanged" means there was no CSS. %s', 'weglot' ), $settings_errors ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'             => array(
							'type' => 'string',
							'enum' => array( 'cleared', 'unchanged' ),
						),
						'previous_css'       => array( 'type' => 'string' ),
						'previous_front_css' => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'previous_css', 'previous_front_css' ),
				),
				'execute_callback'    => array( $this, 'clear_custom_css' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => true,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		$boolean = array( 'type' => 'boolean' );
		$color   = array(
			'type'    => 'string',
			'pattern' => '^(#([0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})|transparent)$',
		);
		$location = array(
			'type'                 => 'object',
			'properties'           => array(
				'target'  => array(
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 500,
					// A blank target would silently mean the bottom of the page.
					'pattern'   => '\\S',
				),
				'sibling' => array(
					'type'      => 'string',
					'maxLength' => 500,
				),
			),
			'required'             => array( 'target' ),
			'additionalProperties' => false,
		);

		wp_register_ability(
			'weglot/add-switcher',
			array(
				'label'               => __( 'Add a language switcher', 'weglot' ),
				/* translators: %s: description of the settings errors. */
				'description'         => sprintf( __( 'Adds a language switcher to the site, after the switchers already set. "template" is the name of a switcher design, such as default, default_dropdown, toggle, bubble, skewed, horizontal_expand, vertical_expand, underline_edge or underline_full: error "weglot_unknown_template" lists the available names. "location" places it in the page: "target" is the CSS selector of the element it goes into, "sibling" the CSS selector of the child it goes before; without location it is placed at the bottom of the page. Each call adds one switcher. %s', 'weglot' ), $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'template' => array(
							'type'        => 'string',
							'description' => __( 'Name of the switcher design.', 'weglot' ),
							'minLength'   => 1,
							'maxLength'   => 100,
						),
						'name'     => array(
							'type'        => 'string',
							'description' => __( 'Name of the switcher in the Weglot dashboard.', 'weglot' ),
							'maxLength'   => 100,
						),
						'location' => $location,
						'opts'     => array(
							'type'                 => 'object',
							'properties'           => array(
								'is_responsive'          => $boolean,
								'display_device'         => array(
									'type' => 'string',
									'enum' => array( 'mobile', 'desktop' ),
								),
								'pixel_cutoff'           => array( 'type' => 'integer' ),
								'open_hover'             => $boolean,
								'close_outside_click'    => $boolean,
								'hide_selected_language' => $boolean,
							),
							'additionalProperties' => false,
						),
						'style'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'is_dropdown'  => $boolean,
								'with_flags'   => $boolean,
								'flag_type'    => array(
									'type' => 'string',
									'enum' => array( 'rectangle_mat', 'shiny', 'square', 'circle' ),
								),
								'with_name'    => $boolean,
								'full_name'    => $boolean,
								'invert_flags' => $boolean,
								'size_scale'   => array( 'type' => 'number' ),
							),
							'additionalProperties' => false,
						),
						'colors'   => array(
							'type'                 => 'object',
							'properties'           => array(
								'bg_active'     => $color,
								'bg_inactive'   => $color,
								'bg_hover'      => $color,
								'text_active'   => $color,
								'text_inactive' => $color,
								'text_hover'    => $color,
							),
							'additionalProperties' => false,
						),
					),
					'required'             => array( 'template' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'switchers' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'switchers' ),
				),
				'execute_callback'    => array( $this, 'add_switcher' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => false,
						),
					)
				),
			)
		);

		$switcher_item = array(
			'type'       => 'object',
			'properties' => array(
				'index'    => array( 'type' => 'integer' ),
				'name'     => array( 'type' => 'string' ),
				'template' => array( 'type' => 'string' ),
				'location' => array( 'type' => 'object' ),
				'opts'     => array( 'type' => 'object' ),
				'style'    => array( 'type' => 'object' ),
				'colors'   => array( 'type' => 'object' ),
			),
			'required'   => array( 'index', 'template' ),
		);
		$switcher_list = array(
			'type'  => 'array',
			'items' => $switcher_item,
		);
		$list_version  = array(
			'index'   => array(
				'type'        => 'integer',
				'description' => __( 'The "index" of the switcher, as weglot/get-switchers returned it.', 'weglot' ),
				'minimum'     => 0,
			),
			'version' => array(
				'type'        => 'string',
				'description' => __( 'The version returned by weglot/get-switchers, or by the last weglot/move-switcher or weglot/remove-switcher call.', 'weglot' ),
				'pattern'     => '^[0-9a-f]{32}$',
			),
		);
		$list_changed  = __( 'Error "weglot_switchers_changed" means the switchers changed since that read and nothing was written: it returns the current "switchers" and "version"; pick the switcher again from them. It can also come right after a write, if Weglot stored the list differently: pick again from the list it returns. Error "weglot_unknown_switcher" means no switcher has this index.', 'weglot' );

		wp_register_ability(
			'weglot/get-switchers',
			array(
				'label'               => __( 'List the language switchers', 'weglot' ),
				'description'         => __( 'Returns the language switchers of the Weglot project, in order, each with the "index" that weglot/remove-switcher and weglot/move-switcher take, and the "version" of the list they need. "template" is the name of the switcher design. A switcher without "location", or with an empty "target", is at the bottom of the page. With no switcher, the site shows the default switcher at the bottom of the page.', 'weglot' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'switchers' => $switcher_list,
						'version'   => array( 'type' => 'string' ),
					),
					'required'   => array( 'switchers', 'version' ),
				),
				'execute_callback'    => array( $this, 'get_switchers' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/remove-switcher',
			array(
				'label'               => __( 'Remove a language switcher', 'weglot' ),
				/* translators: 1: description of the list errors, 2: description of the settings errors. */
				'description'         => sprintf( __( 'Removes one language switcher from the site. Read the list first with weglot/get-switchers and pass the "index" of the switcher and the "version" of the list. Returns the switcher removed, for information, and the new list with its "version": the indexes after the removed one go down by one. When no switcher is left, the site shows the default switcher at the bottom of the page ("default_switcher_shown"). %1$s %2$s', 'weglot' ), $list_changed, $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $list_version,
					'required'             => array( 'index', 'version' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'removed'                => $switcher_item,
						'switchers'              => $switcher_list,
						'version'                => array( 'type' => 'string' ),
						'default_switcher_shown' => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'removed', 'switchers', 'version', 'default_switcher_shown' ),
				),
				'execute_callback'    => array( $this, 'remove_switcher' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						// Never destructive + idempotent: the input would move into the URL (DELETE).
						'annotations' => array(
							'readonly'    => false,
							'destructive' => true,
							'idempotent'  => false,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/move-switcher',
			array(
				'label'               => __( 'Move a language switcher', 'weglot' ),
				/* translators: 1: description of the list errors, 2: description of the settings errors. */
				'description'         => sprintf( __( 'Moves one language switcher to another place in the page; its design, options and colors are kept. Read the list first with weglot/get-switchers and pass the "index" of the switcher and the "version" of the list. "location" is the new place: "target" is the CSS selector of the element it goes into, "sibling" the CSS selector of the child it goes before; without location it goes to the bottom of the page. Status "unchanged" means it was already there. The "version" it returns can be passed to the next call without reading the list again. %1$s %2$s', 'weglot' ), $list_changed, $settings_errors ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $list_version + array( 'location' => $location ),
					'required'             => array( 'index', 'version' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'  => array(
							'type' => 'string',
							'enum' => array( 'moved', 'unchanged' ),
						),
						'version' => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'version' ),
				),
				'execute_callback'    => array( $this, 'move_switcher' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => false,
						),
					)
				),
			)
		);

		$this->register_rule_abilities( $meta );
	}

	/**
	 * Languages and exclusions: one read for all of them, then add, update and remove per rule.
	 *
	 * @param array<string,mixed> $meta
	 * @return void
	 */
	private function register_rule_abilities( array $meta ) {
		$key_rights  = __( 'Error "weglot_rule_not_allowed" means the project key of this site cannot make this change: ask the site owner to do it from the Weglot dashboard or to contact Weglot support. Error "weglot_rule_rejected" means Weglot refused it and the same call will be refused again. Visitors may see a change only after up to five minutes.', 'weglot' );
		/* translators: %s: description of the errors every rule ability shares. */
		$create_only = sprintf( __( 'Status "already_present" means the rule was already there and was kept as it is; when "matches_request" is false its settings differ from the request: change it with the matching update ability. Error "weglot_settings_unavailable" means nothing was created, and "weglot_rule_not_saved" that the rule may not have been saved: retry later; a rule that was saved comes back as "already_present". %s', 'weglot' ), $key_rights );
		/* translators: %s: description of the errors every rule ability shares. */
		$change      = sprintf( __( 'Only the fields given are changed. Error "weglot_rule_not_found" means the project has no such rule: read them again with weglot/get-translation-rules. Error "weglot_rule_not_saved" means the change may not have been saved: retry later. %s', 'weglot' ), $key_rights );
		/* translators: %s: description of the errors every rule ability shares. */
		$removal     = sprintf( __( 'Status "already_absent" means the project had no such rule: it was already removed, or never existed. Error "weglot_rule_not_saved" means the rule may not have been removed: retry later. %s', 'weglot' ), $key_rights );
		$rule_id     = array(
			'type'        => 'string',
			'description' => __( 'Id of the rule, from weglot/get-translation-rules or the add ability.', 'weglot' ),
			'pattern'     => Project_Rules_Service_Weglot::ID_PATTERN,
		);
		$nullable_id = array( 'type' => array( 'string', 'null' ) );
		$created     = array(
			'type' => 'string',
			'enum' => array( 'created', 'already_present' ),
		);
		$annotations = array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => true,
		);
		$language    = array(
			'type'       => 'object',
			'properties' => array(
				'id'        => $nullable_id,
				'language'  => array( 'type' => 'string' ),
				'published' => array( 'type' => 'boolean' ),
			),
			'required'   => array( 'id', 'language', 'published' ),
		);
		$block       = array(
			'type'       => 'object',
			'properties' => array(
				'id'          => $nullable_id,
				'selector'    => array( 'type' => 'string' ),
				'description' => array( 'type' => array( 'string', 'null' ) ),
			),
			'required'   => array( 'id', 'selector', 'description' ),
		);
		$path        = array(
			'type'       => 'object',
			'properties' => array(
				'id'                        => $nullable_id,
				'value'                     => array( 'type' => 'string' ),
				'type'                      => array( 'type' => 'string' ),
				'languages'                 => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'exclusion_behavior'        => array( 'type' => 'string' ),
				'language_button_displayed' => array( 'type' => 'boolean' ),
			),
			'required'   => array( 'id', 'value', 'type', 'languages', 'exclusion_behavior', 'language_button_displayed' ),
		);

		$path_input  = array(
			'value'                     => array(
				'type'        => 'string',
				'description' => __( 'Path or part of a path, e.g. /checkout; a regular expression with MATCH_REGEX.', 'weglot' ),
				'minLength'   => 1,
				'maxLength'   => 1023,
				'pattern'     => '\\S',
			),
			'type'                      => array(
				'type'        => 'string',
				'description' => __( 'How the path is compared with value. The NOT_ types exclude every page that does not match.', 'weglot' ),
				'enum'        => Project_Rules_Service_Weglot::PATH_TYPES,
			),
			'languages'                 => array(
				'type'        => 'array',
				'description' => __( 'Target language codes the exclusion applies to; empty, or omitted when adding: every language.', 'weglot' ),
				'items'       => array( 'type' => 'string' ),
				'uniqueItems' => true,
			),
			'exclusion_behavior'        => array(
				'type' => 'string',
				'enum' => Project_Rules_Service_Weglot::EXCLUSION_BEHAVIORS,
			),
			'language_button_displayed' => array( 'type' => 'boolean' ),
		);

		wp_register_ability(
			'weglot/get-translation-rules',
			array(
				'label'               => __( 'Get the languages and exclusions', 'weglot' ),
				'description'         => __( 'Returns the source language, the target languages (a language that is not published is translated but hidden from visitors), the excluded blocks and the excluded paths of the Weglot project, each with the "id" the update and remove abilities take. Read it before adding, changing or removing a rule. Error "weglot_settings_unavailable" means the project could not be read: retry later.', 'weglot' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'language_from'   => array( 'type' => 'string' ),
						'languages'       => array(
							'type'  => 'array',
							'items' => $language,
						),
						'excluded_blocks' => array(
							'type'  => 'array',
							'items' => $block,
						),
						'excluded_paths'  => array(
							'type'  => 'array',
							'items' => $path,
						),
					),
					'required'   => array( 'language_from', 'languages', 'excluded_blocks', 'excluded_paths' ),
				),
				'execute_callback'    => array( $this, 'get_translation_rules' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/get-dashboard-links',
			array(
				'label'               => __( 'Get links to the Weglot dashboard', 'weglot' ),
				'description'         => __( 'Returns links to the Weglot dashboard of the connected project, to open in a browser where the user is logged in to Weglot (they carry no credentials): "dashboard" is the list of languages; for each target language (from weglot/get-translation-rules, hidden ones included), "translations" lists its translations and "visual_editor" opens the visual editor on a page translated into it. "url" chooses that page: a page of this site in its source language, as a path (e.g. /about/) or a full URL on this site; the home page by default. "visual_editor" is null when the site cannot build the translated page: the language was added a few seconds ago (retry in about 30 seconds), the page is excluded from translation or unpublished in this language, or the language is hidden and the caller is not an administrator. Error "weglot_dashboard_unavailable" means Weglot did not return the project or workspace name: retry in a few minutes.', 'weglot' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'url' => array(
							'type'        => 'string',
							'description' => __( 'Page of this site, in its source language, to open in the visual editor: a path or a full URL. Default: the home page.', 'weglot' ),
							'default'     => '/',
						),
					),
					'additionalProperties' => false,
					// Called with no input (and over REST without any): core applies this default.
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'dashboard' => array( 'type' => 'string' ),
						'languages' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'language'      => array( 'type' => 'string' ),
									'published'     => array( 'type' => 'boolean' ),
									'translations'  => array( 'type' => 'string' ),
									'visual_editor' => array( 'type' => array( 'string', 'null' ) ),
								),
								'required'   => array( 'language', 'published', 'translations', 'visual_editor' ),
							),
						),
					),
					'required'   => array( 'dashboard', 'languages' ),
				),
				'execute_callback'    => array( $this, 'get_dashboard_links' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge(
					$meta,
					array(
						'annotations' => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					)
				),
			)
		);

		wp_register_ability(
			'weglot/add-language',
			array(
				'label'               => __( 'Add a target language', 'weglot' ),
				/* translators: 1: description of the create-only rules and their errors, 2: seconds spent waiting for the new language, 3: seconds the home page load can take. */
				'description'         => sprintf( __( 'Adds a language the site is translated into. "language" is a Weglot language code, e.g. es or pt-br. A published language (the default) shows in the language switcher and is indexed right away, and its pages start using the word quota; "published": false adds it hidden from visitors. Error "weglot_plan_limit" means the Weglot plan allows no more languages. Error "weglot_unknown_language" means Weglot does not know this language code. When the project had no language, the ability also requests the first translation: it waits up to %2$d seconds for Weglot to list the language, then loads the translated home page, which can take up to %3$d more seconds. "first_translation" gives its status: "loaded"; "error" (the language exists: retry with "weglot/request-first-translation"); or "pending" when Weglot did not list the language in time: run "weglot/request-first-translation" about 30 seconds later. If the call did not answer, check the language with "weglot/get-translation-rules", then run "weglot/request-first-translation". %1$s', 'weglot' ), $create_only, self::FIRST_TRANSLATION_DEADLINE, Project_Connection_Service_Weglot::FIRST_TRANSLATION_TIMEOUT ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'language'  => array(
							'type'        => 'string',
							'description' => __( 'Weglot language code, e.g. es.', 'weglot' ),
							'pattern'     => '^[a-zA-Z]{2,3}(-[a-zA-Z0-9]+)?$',
						),
						'published' => array(
							'type'        => 'boolean',
							'description' => __( 'Show the language to visitors. Default true.', 'weglot' ),
						),
					),
					'required'             => array( 'language' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'            => $created,
						'matches_request'   => array( 'type' => 'boolean' ),
						'language'          => $language,
						'first_translation' => array(
							'type'       => 'object',
							'properties' => array(
								'status'    => array(
									'type' => 'string',
									'enum' => array( 'loaded', 'error', 'pending' ),
								),
								'http_code'  => array( 'type' => 'integer' ),
								'error_code' => array( 'type' => 'string' ),
							),
							'required'   => array( 'status' ),
						),
					),
					'required'   => array( 'status', 'matches_request', 'language' ),
				),
				'execute_callback'    => array( $this, 'add_language' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/add-excluded-block',
			array(
				'label'               => __( 'Exclude a block from translation', 'weglot' ),
				/* translators: %s: description of the create-only rules and their errors. */
				'description'         => sprintf( __( 'Leaves the elements matching a CSS selector untranslated on every page, e.g. .no-translate or #brand-name. "description" is an optional plain-text note shown in the Weglot dashboard. A rule already there is matched on its selector. %s', 'weglot' ), $create_only ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'selector'    => array(
							'type'        => 'string',
							'description' => __( 'CSS selector of the elements to leave untranslated.', 'weglot' ),
							'minLength'   => 1,
							'maxLength'   => 255,
							'pattern'     => '\\S',
						),
						'description' => array(
							'type'        => 'string',
							'description' => __( 'Plain-text note shown in the Weglot dashboard.', 'weglot' ),
							'maxLength'   => 255,
						),
					),
					'required'             => array( 'selector' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'          => $created,
						'matches_request' => array( 'type' => 'boolean' ),
						'block'           => $block,
					),
					'required'   => array( 'status', 'matches_request', 'block' ),
				),
				'execute_callback'    => array( $this, 'add_excluded_block' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/add-excluded-path',
			array(
				'label'               => __( 'Exclude pages from translation', 'weglot' ),
				/* translators: %s: description of the create-only rules and their errors. */
				'description'         => sprintf( __( 'Leaves untranslated the pages whose path (e.g. /checkout) matches "value" according to "type". Prefer IS_EXACTLY or START_WITH: the NOT_ types exclude every page whose path does not match, usually most of the site. "languages" limits the exclusion to these target languages, every language when omitted. "exclusion_behavior" is what a visitor gets on a translated URL of such a page: REDIRECT (default) to the original page, NOT_TRANSLATED the page untranslated, NOT_FOUND a 404. "language_button_displayed" keeps the language switcher on these pages (default false). A rule already there is matched on type and value. %s', 'weglot' ), $create_only ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $path_input,
					'required'             => array( 'value', 'type' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'          => $created,
						'matches_request' => array( 'type' => 'boolean' ),
						'path'            => $path,
					),
					'required'   => array( 'status', 'matches_request', 'path' ),
				),
				'execute_callback'    => array( $this, 'add_excluded_path' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $annotations ) ),
			)
		);

		$change_annotations = array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => true,
		);
		// Not idempotent although a second call is harmless: kept on POST like every other write, so a
		// client sends the input of every Weglot ability the same way, in the JSON body.
		$remove_annotations = array(
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => false,
		);
		$updated            = array(
			'type' => 'string',
			'enum' => array( 'updated' ),
		);
		$removed            = array(
			'type' => 'string',
			'enum' => array( 'removed', 'already_absent' ),
		);
		$language_code      = array(
			'type'        => 'string',
			'description' => __( 'Weglot language code of a target language, e.g. es.', 'weglot' ),
			'pattern'     => '^[a-zA-Z]{2,3}(-[a-zA-Z0-9]+)?$',
		);

		wp_register_ability(
			'weglot/update-language',
			array(
				'label'               => __( 'Show or hide a target language', 'weglot' ),
				/* translators: %s: description of the update errors. */
				'description'         => sprintf( __( 'Publishes a target language ("published": true: it shows in the language switcher and is indexed) or hides it from visitors ("published": false: still translated, can be previewed). Error "weglot_language_is_fallback" means visitors are redirected to this language: choose another fallback with weglot/set-auto-switch first. %s', 'weglot' ), $change ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'language'  => $language_code,
						'published' => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'language', 'published' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => $updated,
						'language' => $language,
					),
					'required'   => array( 'status', 'language' ),
				),
				'execute_callback'    => array( $this, 'update_language' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $change_annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/remove-language',
			array(
				'label'               => __( 'Remove a target language', 'weglot' ),
				/* translators: %s: description of the removal errors. */
				'description'         => sprintf( __( 'Removes a target language: the site is no longer translated into it and its translated URLs stop working. Its translations are kept by Weglot, and the site owner can enable it again from the Weglot dashboard. To only hide it from visitors, use weglot/update-language with "published": false. Error "weglot_language_is_fallback" means visitors are redirected to this language: choose another fallback with weglot/set-auto-switch first. %s', 'weglot' ), $removal ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'language' => $language_code ),
					'required'             => array( 'language' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => $removed,
						'language' => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'language' ),
				),
				'execute_callback'    => array( $this, 'remove_language' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $remove_annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/update-excluded-block',
			array(
				'label'               => __( 'Change an excluded block', 'weglot' ),
				/* translators: %s: description of the update errors. */
				'description'         => sprintf( __( 'Changes the CSS selector or the note of an excluded block. "description": null or "" removes the note. %s', 'weglot' ), $change ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'          => $rule_id,
						'selector'    => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 255,
							'pattern'   => '\\S',
						),
						'description' => array(
							'type'      => array( 'string', 'null' ),
							'maxLength' => 255,
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => $updated,
						'block'  => $block,
					),
					'required'   => array( 'status', 'block' ),
				),
				'execute_callback'    => array( $this, 'update_excluded_block' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $change_annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/remove-excluded-block',
			array(
				'label'               => __( 'Remove an excluded block', 'weglot' ),
				/* translators: %s: description of the removal errors. */
				'description'         => sprintf( __( 'Removes an excluded block: its elements are translated again. %s', 'weglot' ), $removal ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => $rule_id ),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => $removed,
						'id'     => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'id' ),
				),
				'execute_callback'    => array( $this, 'remove_excluded_block' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $remove_annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/update-excluded-path',
			array(
				'label'               => __( 'Change an excluded path', 'weglot' ),
				/* translators: %s: description of the update errors. */
				'description'         => sprintf( __( 'Changes an excluded path; the fields mean the same as in weglot/add-excluded-path. Careful: "languages": [] extends the exclusion to every language, and a NOT_ type excludes every page whose path does not match, usually most of the site. %s', 'weglot' ), $change ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => $rule_id ) + $path_input,
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => $updated,
						'path'   => $path,
					),
					'required'   => array( 'status', 'path' ),
				),
				'execute_callback'    => array( $this, 'update_excluded_path' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $change_annotations ) ),
			)
		);

		wp_register_ability(
			'weglot/remove-excluded-path',
			array(
				'label'               => __( 'Remove an excluded path', 'weglot' ),
				/* translators: %s: description of the removal errors. */
				'description'         => sprintf( __( 'Removes an excluded path: its pages are translated again. %s', 'weglot' ), $removal ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'id' => $rule_id ),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'status' => $removed,
						'id'     => array( 'type' => 'string' ),
					),
					'required'   => array( 'status', 'id' ),
				),
				'execute_callback'    => array( $this, 'remove_excluded_path' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'meta'                => array_merge( $meta, array( 'annotations' => $remove_annotations ) ),
			)
		);
	}

	/**
	 * @return bool
	 */
	private function is_enabled() {
		/**
		 * Registers the Weglot abilities. Off by default.
		 *
		 * @param bool $enabled
		 * @since 6.5.3
		 */
		return true === apply_filters( 'weglot_abilities_enabled', false );
	}

	/**
	 * Core runs the callbacks under strict_types: the input is untyped and checked here.
	 *
	 * @param mixed $input
	 * @return bool
	 * @since 6.5.3
	 */
	public function can_manage( $input = null ) {
		unset( $input );

		return current_user_can( 'manage_options' );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function setup( $input = null ) {
		$allowed = $this->guard( 'weglot/setup' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->save_api_key( $input );
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		// The settings step reads the options, which may be memoized for the previous project
		// earlier in this request: the two steps used to run in separate requests. The settings
		// step then checks the key against the API again, as it did in its own request.
		weglot_get_service( Option_Service_Weglot::class )->forget_memoized_options();

		$saved = $this->save_settings( $input, $api_key['api_key'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$this->complete_onboarding();

		return $api_key['summary'];
	}

	/**
	 * Leaves the admin onboarding screen, as the "Connect Weglot" button does. Unlike the button,
	 * the "Congrats" box stays off, even on a site already onboarded: its hidden iframe loads the
	 * first translated page, which weglot/request-first-translation already does, and would spend
	 * words a second time.
	 *
	 * @return void
	 */
	private function complete_onboarding() {
		/** @var Option_Service_Weglot $option_services */
		$option_services = weglot_get_service( Option_Service_Weglot::class );

		$options                            = $option_services->get_options_bdd_v3();
		$options['has_first_settings']      = false;
		$options['show_box_first_settings'] = false;
		$option_services->set_options( $options );

		// The options read during the settings step still hold the onboarding flags.
		$option_services->forget_memoized_options();
	}

	/**
	 * @param mixed $input
	 * @return array{api_key: string, summary: array{language_from: string, languages: string[]}}|WP_Error
	 */
	private function save_api_key( $input ) {
		$api_key = is_array( $input ) && isset( $input['api_key'] ) && is_string( $input['api_key'] ) ? trim( $input['api_key'] ) : '';
		$replace = is_array( $input ) && isset( $input['replace'] ) && true === $input['replace'];

		/** @var Option_Service_Weglot $option_services */
		$option_services = weglot_get_service( Option_Service_Weglot::class );

		// The service would silently use the constant in place of the key the agent sent.
		if ( $option_services->has_api_key_private_constant() && $option_services->get_api_key_private() !== $api_key ) {
			return new WP_Error( 'weglot_api_key_constant', __( 'The Weglot API key is set by the WEGLOT_API_KEY_PRIVATE constant and cannot be changed.', 'weglot' ), array( 'status' => 403 ) );
		}

		$stored_api_key = $option_services->get_api_key_private();
		$has_stored_key = is_string( $stored_api_key ) && '' !== $stored_api_key;

		// These abilities are the Weglot 2 onboarding; moving a site off Weglot 1 is not theirs to do.
		if ( $has_stored_key && 2 !== weglot_get_service( Version_Service_Weglot::class )->get_version_from_api_key_private( $stored_api_key ) ) {
			return new WP_Error( 'weglot_v1_project', __( 'The site is connected to a Weglot 1 project; change it from the Weglot settings screen.', 'weglot' ), array( 'status' => 409 ) );
		}

		if ( ! $replace && $has_stored_key && $stored_api_key !== $api_key ) {
			return new WP_Error( 'weglot_already_connected', __( 'The site is already connected to another Weglot project. Pass "replace": true to replace its key.', 'weglot' ), array( 'status' => 409 ) );
		}

		// Helper_API::get_api_url() follows the saved onboarding version, which only the admin
		// screens write: pin it to Weglot 2 for the key check, and put it back if the key is refused.
		$previous_version = get_option( Version_Service_Weglot::API_VERSION_OPTION_NAME );
		update_option( Version_Service_Weglot::API_VERSION_OPTION_NAME, 2 );

		$response = weglot_get_service( Project_Connection_Service_Weglot::class )->check_and_save_api_key( $api_key );
		if ( is_wp_error( $response ) ) {
			if ( false === $previous_version ) {
				delete_option( Version_Service_Weglot::API_VERSION_OPTION_NAME );
			} else {
				update_option( Version_Service_Weglot::API_VERSION_OPTION_NAME, $previous_version );
			}
			// The service reports an unreachable API as a refused key: telling them apart keeps an
			// outage from reading as "your key is wrong, do not retry".
			$error_data = $response->get_error_data();
			$answered   = is_array( $error_data ) && isset( $error_data['response']['success'] ) && true === $error_data['response']['success'];
			if ( ! $answered ) {
				return new WP_Error( 'weglot_api_unavailable', __( 'The Weglot API could not be reached to check the key: nothing was saved. Retry later.', 'weglot' ), array( 'status' => 502 ) );
			}
			return new WP_Error( 'weglot_invalid_api_key', __( 'The Weglot API key is invalid.', 'weglot' ), array( 'status' => 400 ) );
		}

		return array(
			'api_key' => $api_key,
			'summary' => $this->project_summary( isset( $response['result'] ) && is_array( $response['result'] ) ? $response['result'] : array() ),
		);
	}

	/**
	 * @param mixed  $input
	 * @param string $api_key
	 * @return true|WP_Error
	 */
	private function save_settings( $input, $api_key ) {
		/** @var Option_Service_Weglot $option_services */
		$option_services = weglot_get_service( Option_Service_Weglot::class );

		$custom_settings = array();
		foreach ( array( 'translate_search', 'translate_amp', 'translate_email' ) as $setting ) {
			// An omitted setting keeps its current value, as the onboarding form pre-checks it.
			$custom_settings[ $setting ] = is_array( $input ) && isset( $input[ $setting ] )
				? true === $input[ $setting ]
				: (bool) $option_services->get_option_custom_settings( $setting );
		}

		// One code for this step: "weglot_invalid_api_key" must keep meaning that nothing was saved.
		$saved = weglot_get_service( Project_Connection_Service_Weglot::class )->save_settings( $api_key, $custom_settings );
		if ( is_wp_error( $saved ) ) {
			$data = $saved->get_error_data();
			$data = is_array( $data ) ? $data : array();
			return new WP_Error(
				'weglot_settings_not_saved',
				__( 'The API key was saved but the settings could not be saved to the Weglot project. Run this ability again with the same key.', 'weglot' ),
				array( 'status' => $this->upstream_status( isset( $data['http_code'] ) && is_int( $data['http_code'] ) ? $data['http_code'] : 0 ) ) + $data
			);
		}

		return true;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function request_first_translation( $input = null ) {
		unset( $input );

		$allowed = $this->guard( 'weglot/request-first-translation' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$result = weglot_get_service( Project_Connection_Service_Weglot::class )->request_first_translation();
		// The service is shared with the admin, which sets no REST status. Not connected, or no
		// destination language listed yet: the site's state, not an upstream failure.
		if ( is_wp_error( $result ) && 'weglot_no_destination_language' === $result->get_error_code() ) {
			// An agent may read only the message: right after weglot/add-language, the API lists
			// the new language after a few seconds.
			return new WP_Error( 'weglot_no_destination_language', __( 'The Weglot project has no destination language yet. Weglot lists a new language a few seconds after it is added: retry once after about 30 seconds.', 'weglot' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $result ) && 'weglot_not_connected' === $result->get_error_code() ) {
			$result->add_data( array( 'status' => 409 ) );
		}

		return $result;
	}

	/**
	 * @param mixed $input
	 * @return array{status: string}|WP_Error
	 * @since 6.5.3
	 */
	public function invite_owner( $input = null ) {
		$allowed = $this->guard( 'weglot/invite-owner' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$email = is_array( $input ) && isset( $input['email'] ) && is_string( $input['email'] ) ? sanitize_email( $input['email'] ) : '';

		return weglot_get_service( Project_Invitation_Service_Weglot::class )->invite_user( $email );
	}

	/**
	 * @param mixed $input
	 * @return array{auto_switch: bool, auto_switch_fallback: string|null}|WP_Error
	 * @since 6.5.3
	 */
	public function set_auto_switch( $input = null ) {
		$allowed = $this->guard( 'weglot/set-auto-switch' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$enabled  = is_array( $input ) && isset( $input['enabled'] ) && true === $input['enabled'];
		$fields   = array( 'autoSwitch' => $enabled );
		$fallback = isset( $settings->auto_switch_fallback ) && is_string( $settings->auto_switch_fallback ) ? $settings->auto_switch_fallback : null;

		// Omitted keeps the current fallback, null removes it.
		if ( is_array( $input ) && array_key_exists( 'fallback', $input ) ) {
			$fallback  = is_string( $input['fallback'] ) ? $input['fallback'] : null;
			$languages = $this->project_languages( $settings );
			if ( null !== $fallback && ! in_array( $fallback, $languages, true ) ) {
				return new WP_Error(
					'weglot_invalid_language',
					__( 'The fallback language must be the source language or a published destination language of the Weglot project.', 'weglot' ),
					array(
						'status'    => 400,
						'languages' => $languages,
					)
				);
			}
			$fields['autoSwitchFallback'] = null === $fallback ? null : '/languages/' . $fallback;
		}

		$saved = $this->patch_settings( $fields, $api_key );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'auto_switch'          => $enabled,
			'auto_switch_fallback' => $fallback,
		);
	}

	/**
	 * The CSS goes in both fields the settings form keeps equal: the project's custom CSS, which
	 * the dashboard edits and the form copies over the other on save, and the switcher style's
	 * custom CSS, which the front prints.
	 *
	 * @param mixed $input
	 * @return array{status: string}|WP_Error
	 * @since 6.5.3
	 */
	public function add_custom_css( $input = null ) {
		$allowed = $this->guard( 'weglot/add-custom-css' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$css = $this->css_input( $input );
		if ( is_wp_error( $css ) ) {
			return $css;
		}

		$project_css     = isset( $settings->custom_css ) && is_string( $settings->custom_css ) ? $settings->custom_css : '';
		$custom_settings = $this->custom_settings_with_button_style( $settings );
		$button_css      = isset( $custom_settings->button_style->custom_css ) && is_string( $custom_settings->button_style->custom_css ) ? $custom_settings->button_style->custom_css : '';

		$new_project_css = $this->append_css( $project_css, $css );
		$new_button_css  = $this->append_css( $button_css, $css );
		if ( $new_project_css === $project_css && $new_button_css === $button_css ) {
			return array( 'status' => 'unchanged' );
		}

		$custom_settings->button_style->custom_css = $new_button_css;

		$saved = $this->patch_settings(
			array(
				'customCss'      => $new_project_css,
				'customSettings' => wp_json_encode( $custom_settings ),
			),
			$api_key
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array( 'status' => 'added' );
	}

	/**
	 * @param mixed $input
	 * @return array{css: string, front_css: string, version: string}|WP_Error
	 * @since 6.5.3
	 */
	public function get_custom_css( $input = null ) {
		$allowed = $this->guard( 'weglot/get-custom-css' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		list( $css, $front_css ) = $this->read_custom_css( $settings );

		return array(
			'css'       => $css,
			'front_css' => $front_css,
			'version'   => $this->css_version( $css, $front_css ),
		);
	}

	/**
	 * Read-modify-replace, unlike add-custom-css: the version stops a dashboard edit made since the
	 * agent's read from being erased.
	 *
	 * @param mixed $input
	 * @return array{status: string, version: string}|WP_Error
	 * @since 6.5.3
	 */
	public function set_custom_css( $input = null ) {
		$allowed = $this->guard( 'weglot/set-custom-css' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		list( $project_css, $front_css ) = $this->read_custom_css( $settings );
		$version                         = $this->css_version( $project_css, $front_css );
		// Checked before the "unchanged" case, so an agent cannot skip the read.
		$expected = is_array( $input ) && isset( $input['version'] ) && is_string( $input['version'] ) ? $input['version'] : '';
		if ( $expected !== $version ) {
			return new WP_Error(
				'weglot_css_changed',
				__( 'The custom CSS changed since it was read: nothing was written. Read it again with weglot/get-custom-css, redo the edit and send it again.', 'weglot' ),
				array(
					'status'    => 409,
					'css'       => $project_css,
					'front_css' => $front_css,
					'version'   => $version,
				)
			);
		}

		$css = $this->css_input( $input );
		if ( is_wp_error( $css ) ) {
			return $css;
		}

		if ( $css === $project_css && $css === $front_css ) {
			return array(
				'status'  => 'unchanged',
				'version' => $version,
			);
		}

		$saved = $this->write_custom_css( $settings, $css, $api_key );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'status'  => 'updated',
			'version' => $this->css_version( $css, $css ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array{status: string, previous_css: string, previous_front_css: string}|WP_Error
	 * @since 6.5.3
	 */
	public function clear_custom_css( $input = null ) {
		$allowed = $this->guard( 'weglot/clear-custom-css' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		list( $project_css, $front_css ) = $this->read_custom_css( $settings );
		$previous                        = array(
			'previous_css'       => $project_css,
			'previous_front_css' => $front_css,
		);
		if ( '' === trim( $project_css ) && '' === trim( $front_css ) ) {
			return array( 'status' => 'unchanged' ) + $previous;
		}

		$saved = $this->write_custom_css( $settings, '', $api_key );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array( 'status' => 'cleared' ) + $previous;
	}

	/**
	 * The switcher goes in both lists the plugin reads: the project's switchers, and the copy the
	 * settings form keeps in the custom settings, which the front reads first to load the
	 * switcher scripts.
	 *
	 * @param mixed $input
	 * @return array{switchers: int}|WP_Error
	 * @since 6.5.3
	 */
	public function add_switcher( $input = null ) {
		$allowed = $this->guard( 'weglot/add-switcher' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		/** @var Switcher_Template_Service_Weglot $template_services */
		$template_services = weglot_get_service( Switcher_Template_Service_Weglot::class );
		$templates         = $template_services->fetch_templates();
		if ( null === $templates ) {
			return new WP_Error( 'weglot_templates_unavailable', __( 'The list of switcher designs could not be read: nothing was changed. Retry later.', 'weglot' ), array( 'status' => 502 ) );
		}

		$template_name = is_array( $input ) && isset( $input['template'] ) && is_string( $input['template'] ) ? $input['template'] : '';
		$template      = $template_services->find_template( $templates, $template_name );
		if ( null === $template ) {
			return new WP_Error(
				'weglot_unknown_template',
				__( 'This switcher design does not exist.', 'weglot' ),
				array(
					'status'    => 400,
					'templates' => array_values( array_filter( wp_list_pluck( $templates, 'name' ), 'is_string' ) ),
				)
			);
		}

		$switcher = $this->build_switcher( $input, $template );

		$switchers   = $this->effective_switchers( $settings );
		$switchers[] = $switcher;
		$fields      = array( 'switchers' => wp_json_encode( $switchers ) );

		if ( isset( $settings->custom_settings->switchers ) && is_array( $settings->custom_settings->switchers ) && array() !== $settings->custom_settings->switchers ) {
			$custom_settings              = $this->custom_settings_with_button_style( $settings );
			$custom_settings->switchers[] = $switcher;
			$fields['customSettings']     = wp_json_encode( $custom_settings );
		}

		$saved = $this->patch_settings( $fields, $api_key );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array( 'switchers' => count( $switchers ) );
	}

	/**
	 * @param mixed $input
	 * @return array{switchers: array<int,array<string,mixed>>, version: string}|WP_Error
	 * @since 6.5.3
	 */
	public function get_switchers( $input = null ) {
		$allowed = $this->guard( 'weglot/get-switchers' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		list( $project_switchers, $custom_switchers ) = $this->read_switchers( $settings );

		return array(
			'switchers' => $this->describe_switchers( $this->effective_switchers( $settings ) ),
			'version'   => $this->switchers_version( $project_switchers, $custom_switchers ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array{removed: array<string,mixed>, switchers: array<int,array<string,mixed>>, version: string, default_switcher_shown: bool}|WP_Error
	 * @since 6.5.3
	 */
	public function remove_switcher( $input = null ) {
		$allowed = $this->guard( 'weglot/remove-switcher' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$picked = $this->picked_switcher( $input, $settings );
		if ( is_wp_error( $picked ) ) {
			return $picked;
		}

		$switchers = $this->effective_switchers( $settings );
		$removed   = $this->describe_switcher( $picked['switcher'], $picked['index'] );
		array_splice( $switchers, $picked['index'], 1 );

		$version = $this->write_switchers( $settings, $switchers, $api_key );
		if ( is_wp_error( $version ) ) {
			return $version;
		}

		return array(
			'removed'                => $removed,
			'switchers'              => $this->describe_switchers( $switchers ),
			'version'                => $version,
			// generate_switcher_from_dom() renders the default switcher when the list is empty.
			'default_switcher_shown' => array() === $switchers,
		);
	}

	/**
	 * Changes the location only, so the design keeps its hash and integrity.
	 *
	 * @param mixed $input
	 * @return array{status: string, version: string}|WP_Error
	 * @since 6.5.3
	 */
	public function move_switcher( $input = null ) {
		$allowed = $this->guard( 'weglot/move-switcher' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$picked = $this->picked_switcher( $input, $settings );
		if ( is_wp_error( $picked ) ) {
			return $picked;
		}

		$switcher = $picked['switcher'];
		$location = $this->normalized_location( is_array( $input ) && isset( $input['location'] ) ? $input['location'] : null );
		if ( $location === $this->normalized_location( isset( $switcher->location ) ? $switcher->location : null ) ) {
			list( $project_switchers, $custom_switchers ) = $this->read_switchers( $settings );
			return array(
				'status'  => 'unchanged',
				'version' => $this->switchers_version( $project_switchers, $custom_switchers ),
			);
		}

		$moved = clone $switcher;
		// The shape the Weglot dashboard writes, an empty target for the bottom of the page.
		$moved->location = (object) $location;

		$switchers                     = $this->effective_switchers( $settings );
		$switchers[ $picked['index'] ] = $moved;

		$version = $this->write_switchers( $settings, $switchers, $api_key );
		if ( is_wp_error( $version ) ) {
			return $version;
		}

		return array(
			'status'  => 'moved',
			'version' => $version,
		);
	}

	/**
	 * The agent names the design only: the hash builds the script URL, the integrity its SRI.
	 *
	 * @param mixed               $input
	 * @param array<string,mixed> $template
	 * @return stdClass
	 */
	private function build_switcher( $input, array $template ) {
		$switcher = new stdClass();
		if ( is_array( $input ) && isset( $input['name'] ) && is_string( $input['name'] ) && '' !== $input['name'] ) {
			$switcher->name = $input['name'];
		}

		$switcher->template = new stdClass();
		foreach ( array( 'name', 'hash', 'integrity' ) as $key ) {
			if ( isset( $template[ $key ] ) && is_string( $template[ $key ] ) ) {
				$switcher->template->$key = $template[ $key ];
			}
		}

		// Same shape as move-switcher writes.
		if ( is_array( $input ) && isset( $input['location'] ) && is_array( $input['location'] ) ) {
			$switcher->location = (object) $this->normalized_location( $input['location'] );
		}
		foreach ( array( 'opts', 'style', 'colors' ) as $part ) {
			if ( is_array( $input ) && isset( $input[ $part ] ) && is_array( $input[ $part ] ) ) {
				$switcher->$part = (object) $input[ $part ];
			}
		}

		return $switcher;
	}

	/**
	 * @param object $settings
	 * @return array{0: array<int,mixed>, 1: array<int,mixed>} The project's switchers, then the copy kept in the custom settings.
	 */
	private function read_switchers( $settings ) {
		$project_switchers = isset( $settings->switchers ) && is_array( $settings->switchers ) ? array_values( $settings->switchers ) : array();
		$custom_switchers  = array();
		if ( isset( $settings->custom_settings->switchers ) && $settings->custom_settings instanceof stdClass && is_array( $settings->custom_settings->switchers ) ) {
			$custom_switchers = array_values( $settings->custom_settings->switchers );
		}

		return array( $project_switchers, $custom_switchers );
	}

	/**
	 * Same fallback as get_switchers_editor_button(), which places the switchers on the page and
	 * whose list the next settings save copies over the custom one. Only the script loading reads
	 * the custom copy first.
	 *
	 * @param object $settings
	 * @return array<int,mixed>
	 */
	private function effective_switchers( $settings ) {
		list( $project_switchers, $custom_switchers ) = $this->read_switchers( $settings );

		return array() !== $project_switchers ? $project_switchers : $custom_switchers;
	}

	/**
	 * @param array<int,mixed> $project_switchers
	 * @param array<int,mixed> $custom_switchers
	 * @return string
	 */
	private function switchers_version( array $project_switchers, array $custom_switchers ) {
		return md5( (string) wp_json_encode( array( $project_switchers, $custom_switchers ) ) );
	}

	/**
	 * The version is checked before the index: a stale index may point at another switcher.
	 *
	 * @param mixed  $input
	 * @param object $settings
	 * @return array{index: int, switcher: stdClass}|WP_Error
	 */
	private function picked_switcher( $input, $settings ) {
		list( $project_switchers, $custom_switchers ) = $this->read_switchers( $settings );
		$switchers                                    = $this->effective_switchers( $settings );

		$version  = $this->switchers_version( $project_switchers, $custom_switchers );
		$expected = is_array( $input ) && isset( $input['version'] ) && is_string( $input['version'] ) ? $input['version'] : '';
		if ( $expected !== $version ) {
			return new WP_Error(
				'weglot_switchers_changed',
				__( 'The language switchers changed since they were read: nothing was written. Pick the switcher again from the current list.', 'weglot' ),
				array(
					'status'    => 409,
					'switchers' => $this->describe_switchers( $switchers ),
					'version'   => $version,
				)
			);
		}

		// The schema lets "1" through as an integer when the input is not sent as JSON.
		$index = is_array( $input ) && isset( $input['index'] ) && is_numeric( $input['index'] ) ? (int) $input['index'] : -1;
		if ( ! isset( $switchers[ $index ] ) || ! $switchers[ $index ] instanceof stdClass ) {
			return new WP_Error(
				'weglot_unknown_switcher',
				__( 'No language switcher has this index.', 'weglot' ),
				array(
					'status'    => 404,
					'switchers' => count( $switchers ),
				)
			);
		}

		return array(
			'index'    => $index,
			'switcher' => $switchers[ $index ],
		);
	}

	/**
	 * @param array<int,mixed> $switchers
	 * @return array<int,array<string,mixed>>
	 */
	private function describe_switchers( array $switchers ) {
		$described = array();
		foreach ( array_values( $switchers ) as $index => $switcher ) {
			$described[] = $this->describe_switcher( $switcher, $index );
		}

		return $described;
	}

	/**
	 * The template is reduced to its name: the hash and integrity are not the agent's to change.
	 *
	 * @param mixed $switcher
	 * @param int   $index
	 * @return array<string,mixed>
	 */
	private function describe_switcher( $switcher, $index ) {
		$described = array( 'index' => $index );
		if ( ! $switcher instanceof stdClass ) {
			return $described + array( 'template' => '' );
		}

		if ( isset( $switcher->name ) && is_string( $switcher->name ) ) {
			$described['name'] = $switcher->name;
		}
		$described['template'] = isset( $switcher->template->name ) && is_string( $switcher->template->name ) ? $switcher->template->name : '';
		foreach ( array( 'location', 'opts', 'style', 'colors' ) as $part ) {
			if ( isset( $switcher->$part ) && $switcher->$part instanceof stdClass ) {
				$described[ $part ] = json_decode( (string) wp_json_encode( $switcher->$part ), true );
			}
		}

		return $described;
	}

	/**
	 * The dashboard stores the bottom of the page as an empty target and sibling; an older or
	 * hand-written switcher may have no location at all. Both compare equal.
	 *
	 * @param mixed $location
	 * @return array{target: string, sibling: string}
	 */
	private function normalized_location( $location ) {
		$location = $location instanceof stdClass ? get_object_vars( $location ) : $location;
		$target   = is_array( $location ) && isset( $location['target'] ) && is_string( $location['target'] ) ? trim( $location['target'] ) : '';
		$sibling  = '' !== $target && isset( $location['sibling'] ) && is_string( $location['sibling'] ) ? trim( $location['sibling'] ) : '';

		return array(
			'target'  => $target,
			'sibling' => $sibling,
		);
	}

	/**
	 * Writes the list to both copies, as the settings form does on save. The custom copy is left
	 * alone when it is empty, as add_switcher() does.
	 *
	 * @param object           $settings
	 * @param array<int,mixed> $switchers
	 * @param string           $api_key
	 * @return string|WP_Error The version of the list written.
	 */
	private function write_switchers( $settings, array $switchers, $api_key ) {
		list( , $custom_switchers ) = $this->read_switchers( $settings );

		$fields = array( 'switchers' => wp_json_encode( $switchers ) );
		if ( array() !== $custom_switchers ) {
			$custom_settings            = $this->custom_settings_with_button_style( $settings );
			$custom_settings->switchers = $switchers;
			$fields['customSettings']   = wp_json_encode( $custom_settings );
			$custom_switchers           = $switchers;
		}

		$saved = $this->patch_settings( $fields, $api_key );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $this->switchers_version( $switchers, $custom_switchers );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function get_translation_rules( $input = null ) {
		$allowed = $this->guard( 'weglot/get-translation-rules' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$rules     = $this->rules();
		$languages = array();
		foreach ( $rules->languages( $settings ) as $code => $language ) {
			$languages[] = array(
				'id'        => $language['id'],
				'language'  => (string) $code,
				'published' => $language['published'],
			);
		}

		return array(
			'language_from'   => isset( $settings->language_from ) && is_string( $settings->language_from ) ? $settings->language_from : '',
			'languages'       => $languages,
			'excluded_blocks' => $rules->excluded_blocks( $settings ),
			'excluded_paths'  => $rules->excluded_paths( $settings ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function get_dashboard_links( $input = null ) {
		$allowed = $this->guard( 'weglot/get-dashboard-links' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$page_url = $this->site_page_url( $input );
		if ( is_wp_error( $page_url ) ) {
			return $page_url;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$project_slug   = isset( $settings->project_slug ) && is_string( $settings->project_slug ) ? trim( $settings->project_slug ) : '';
		$workspace_slug = trim( (string) weglot_get_service( User_Api_Service_Weglot::class )->get_workspace_slug() );
		if ( '' === $project_slug || '' === $workspace_slug ) {
			return new WP_Error( 'weglot_dashboard_unavailable', __( 'Weglot did not return the name of the project or of its workspace: retry in a few minutes.', 'weglot' ), array( 'status' => 502 ) );
		}

		$dashboard = Helper_API::get_dashboard_app_url( isset( $settings->api_base_url ) ? $settings->api_base_url : null );
		$languages = $this->rules()->languages( $settings );
		$entries   = $this->front_languages( array_keys( $languages ) );
		$request_url = weglot_get_service( Request_Url_Service_Weglot::class );
		// create_url_object() checks page unpublications against the current request, which is
		// this REST call: check them against the page given. Hidden languages follow the caller.
		$page        = $request_url->create_url_object( $page_url );
		$unpublished = $request_url->get_excluded_languages_for_url( $page_url );

		$links = array();
		foreach ( $languages as $code => $language ) {
			$code       = (string) $code;
			$entry      = isset( $entries[ $code ] ) ? $entries[ $code ] : null;
			$translated = null !== $entry && ! in_array( $entry->getInternalCode(), $unpublished, true ) ? $page->getForLanguage( $entry ) : false;
			$links[]    = array(
				'language'      => $code,
				'published'     => $language['published'],
				'translations'  => Helper_API::build_dashboard_project_url( $workspace_slug, $project_slug, 'translations', array( 'lang' => $code ), $dashboard ),
				'visual_editor' => is_string( $translated ) && '' !== $translated
					? Helper_API::build_dashboard_project_url(
						$workspace_slug,
						$project_slug,
						'visual-editor',
						array(
							'lang' => $code,
							'url'  => $translated,
						),
						$dashboard
					)
					: null,
			);
		}

		return array(
			'dashboard' => Helper_API::build_dashboard_project_url( $workspace_slug, $project_slug, 'languages', array(), $dashboard ),
			'languages' => $links,
		);
	}

	/**
	 * A page of this site in its source language: a path, resolved under the home URL, or an
	 * absolute URL on the home host.
	 *
	 * @param mixed $input
	 * @return string|WP_Error
	 */
	private function site_page_url( $input ) {
		$url = is_array( $input ) && isset( $input['url'] ) && is_string( $input['url'] ) ? trim( $input['url'] ) : '';
		$url = explode( '#', $url, 2 )[0];
		if ( '' === $url ) {
			return home_url( '/' );
		}

		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$invalid   = new WP_Error(
			'weglot_invalid_url',
			/* translators: %s: host name of the site. */
			sprintf( __( 'Give a page of this site in its source language: a path such as /about/, or a full URL on %s.', 'weglot' ), is_string( $home_host ) ? $home_host : '' ),
			array( 'status' => 400 )
		);

		// A path: "//host" and "/\host" are host names to a browser.
		if ( '/' === $url[0] ) {
			return ( isset( $url[1] ) && ( '/' === $url[1] || '\\' === $url[1] ) ) ? $invalid : home_url( $url );
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) || ! is_string( $home_host ) || strtolower( $host ) !== strtolower( $home_host ) ) {
			return $invalid;
		}

		// On a subdirectory install, the rest of the host is another site.
		$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
		$home_path = is_string( $home_path ) ? rtrim( $home_path, '/' ) : '';
		$path      = wp_parse_url( $url, PHP_URL_PATH );
		$path      = is_string( $path ) ? $path : '';
		if ( '' !== $home_path && $path !== $home_path && 0 !== strpos( $path, $home_path . '/' ) ) {
			return $invalid;
		}

		// The site's own scheme and host: the dashboard compares the page with the project's URLs.
		$home  = (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . $home_host;
		$port  = wp_parse_url( home_url(), PHP_URL_PORT );
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		return $home . ( is_int( $port ) ? ':' . $port : '' ) . ( '' !== $path ? $path : '/' ) . ( is_string( $query ) && '' !== $query ? '?' . $query : '' );
	}

	/**
	 * The front's entries of these languages, keyed by the code the API gives. A language added a
	 * few seconds ago may be missing from the cached settings: read them again once.
	 *
	 * @param array<int|string> $codes
	 * @return array<string, \Weglot\Client\Api\LanguageEntry>
	 */
	private function front_languages( array $codes ) {
		$language_service = weglot_get_service( Language_Service_Weglot::class );
		$entries          = $this->index_languages( $language_service->get_destination_languages( true ) );

		if ( array() !== array_diff( array_map( 'strval', $codes ), array_keys( $entries ) ) ) {
			// No shutdown invalidation as in forget_cached_settings(): the read below is the fresh copy to keep.
			delete_transient( 'weglot_cache_cdn' );
			weglot_get_service( Option_Service_Weglot::class )->forget_memoized_options();
			$entries = $this->index_languages( $language_service->get_destination_languages( true ) );
		}

		return $entries;
	}

	/**
	 * Keyed by internal and external code: Weglot 2 names a language by its visible code.
	 *
	 * @param array<int, \Weglot\Client\Api\LanguageEntry> $languages
	 * @return array<string, \Weglot\Client\Api\LanguageEntry>
	 */
	private function index_languages( array $languages ) {
		$indexed = array();
		foreach ( $languages as $language ) {
			$indexed[ $language->getInternalCode() ] = $language;
			$indexed[ $language->getExternalCode() ] = $language;
		}

		return $indexed;
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function add_language( $input = null ) {
		$allowed = $this->guard( 'weglot/add-language' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$code = is_array( $input ) && isset( $input['language'] ) && is_string( $input['language'] ) ? strtolower( trim( $input['language'] ) ) : '';
		if ( '' === $code ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give the code of the language to add, e.g. es.', 'weglot' ), array( 'status' => 400 ) );
		}
		if ( isset( $settings->language_from ) && $code === $settings->language_from ) {
			return new WP_Error( 'weglot_invalid_language', __( 'This is the source language of the Weglot project: the site cannot be translated into it.', 'weglot' ), array( 'status' => 400 ) );
		}

		$requested = array(
			'language'  => $code,
			'published' => ! ( is_array( $input ) && isset( $input['published'] ) && false === $input['published'] ),
		);
		$was_first = array() === $this->rules()->languages( $settings );
		$find      = function ( $project_settings ) use ( $code ) {
			$languages = $this->rules()->languages( $project_settings );
			return isset( $languages[ $code ] ) ? array(
				'id'        => $languages[ $code ]['id'],
				'language'  => $code,
				'published' => $languages[ $code ]['published'],
			) : null;
		};

		$result = $this->create_rule(
			'language',
			Project_Rules_Service_Weglot::LANGUAGE_PAIRS,
			array(
				'target'    => '/languages/' . $code,
				'published' => $requested['published'],
			),
			$requested,
			$find,
			$settings,
			$api_key
		);

		// Agents connecting a project created without a language did not run
		// weglot/request-first-translation after this ability, and Weglot shows a project without a
		// first translation as not set up.
		if ( $was_first && is_array( $result ) && 'created' === $result['status'] ) {
			$result['first_translation'] = $this->first_translation_after_add();
		}

		return $result;
	}

	/**
	 * Waits for Weglot to list the language just added, then loads the home page in it. Through
	 * the service, not the ability: its rate limit is for the agent's calls.
	 *
	 * @return array{status: string, http_code?: int, error_code?: string}
	 */
	private function first_translation_after_add() {
		$deadline = $this->now() + self::FIRST_TRANSLATION_DEADLINE;
		$service  = weglot_get_service( Project_Connection_Service_Weglot::class );

		while ( $this->now() + self::FIRST_TRANSLATION_POLL_INTERVAL <= $deadline ) {
			$this->wait( self::FIRST_TRANSLATION_POLL_INTERVAL );
			$result = $service->request_first_translation();
			if ( ! is_wp_error( $result ) ) {
				return array(
					'status'    => $result['status'],
					'http_code' => $result['http_code'],
				);
			}
			if ( 'weglot_no_destination_language' !== $result->get_error_code() ) {
				return array(
					'status'     => 'error',
					'http_code'  => 0,
					'error_code' => (string) $result->get_error_code(),
				);
			}
		}

		return array( 'status' => 'pending' );
	}

	/**
	 * @return float
	 */
	private function now() {
		return null === self::$clock ? microtime( true ) : (float) call_user_func( self::$clock );
	}

	/**
	 * @param int $seconds
	 * @return void
	 */
	private function wait( $seconds ) {
		if ( null === self::$sleeper ) {
			sleep( $seconds );
			return;
		}
		call_user_func( self::$sleeper, $seconds );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function add_excluded_block( $input = null ) {
		$allowed = $this->guard( 'weglot/add-excluded-block' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$selector = is_array( $input ) && isset( $input['selector'] ) && is_string( $input['selector'] ) ? trim( $input['selector'] ) : '';
		if ( '' === $selector ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give the CSS selector of the elements to leave untranslated.', 'weglot' ), array( 'status' => 400 ) );
		}

		$description = is_array( $input ) && isset( $input['description'] ) && is_string( $input['description'] ) ? trim( $input['description'] ) : '';
		// Weglot refuses markup in the note: refused here rather than stripped, so nothing is changed silently.
		if ( false !== strpos( $description, '<' ) ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'The description must be plain text, without "<".', 'weglot' ), array( 'status' => 400 ) );
		}
		$description = '' === $description ? null : $description;

		$body = array( 'value' => $selector );
		if ( null !== $description ) {
			$body['description'] = $description;
		}

		$find = function ( $project_settings ) use ( $selector ) {
			foreach ( $this->rules()->excluded_blocks( $project_settings ) as $block ) {
				if ( $block['selector'] === $selector ) {
					return $block;
				}
			}
			return null;
		};

		return $this->create_rule(
			'block',
			Project_Rules_Service_Weglot::EXCLUDED_BLOCKS,
			$body,
			array(
				'selector'    => $selector,
				'description' => $description,
			),
			$find,
			$settings,
			$api_key
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function add_excluded_path( $input = null ) {
		$allowed = $this->guard( 'weglot/add-excluded-path' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$requested = $this->rules()->new_path( is_array( $input ) ? $input : array(), array_keys( $this->rules()->languages( $settings ) ) );
		if ( is_wp_error( $requested ) ) {
			return $requested;
		}
		$value = $requested['value'];
		$type  = $requested['type'];

		$find      = function ( $project_settings ) use ( $value, $type ) {
			foreach ( $this->rules()->excluded_paths( $project_settings ) as $path ) {
				if ( $path['value'] === $value && $path['type'] === $type ) {
					return $path;
				}
			}
			return null;
		};

		return $this->create_rule(
			'path',
			Project_Rules_Service_Weglot::EXCLUDED_PATHS,
			$this->rules()->path_body( $requested ),
			$requested,
			$find,
			$settings,
			$api_key
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function update_language( $input = null ) {
		$allowed = $this->guard( 'weglot/update-language' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( ! is_array( $input ) || ! isset( $input['published'] ) || ! is_bool( $input['published'] ) ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give "published": true to show the language to visitors, false to hide it.', 'weglot' ), array( 'status' => 400 ) );
		}
		$published = $input['published'];

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$language = $this->rules()->target_language( $settings, isset( $input['language'] ) ? $input['language'] : null );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		if ( null === $language['id'] ) {
			return new WP_Error( 'weglot_rule_not_found', __( 'The Weglot project has no such target language. Read them with weglot/get-translation-rules.', 'weglot' ), array( 'status' => 404 ) );
		}
		$refusal = $published ? null : $this->rules()->fallback_refusal( $settings, $language['language'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$result = $this->rules()->update( Project_Rules_Service_Weglot::LANGUAGE_PAIRS, $language['id'], array( 'published' => $published ), $api_key );
		if ( ! $result['success'] ) {
			return $this->rule_error( 'language', $result, 'update' );
		}
		$this->forget_cached_settings();
		// Weglot answers 200 to a field it does not apply: what it stored is checked.
		if ( ! isset( $result['body']['published'] ) || $published !== $result['body']['published'] ) {
			return new WP_Error( 'weglot_rule_not_saved', __( 'Weglot did not apply the change: read the rules again with weglot/get-translation-rules.', 'weglot' ), array( 'status' => 502 ) );
		}

		return array(
			'status'   => 'updated',
			'language' => array(
				'id'        => $language['id'],
				'language'  => $language['language'],
				'published' => $published,
			),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function remove_language( $input = null ) {
		$allowed = $this->guard( 'weglot/remove-language' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$settings = $this->read_project_settings( $api_key );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}

		$language = $this->rules()->target_language( $settings, is_array( $input ) && isset( $input['language'] ) ? $input['language'] : null );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		if ( null === $language['id'] ) {
			return array(
				'status'   => 'already_absent',
				'language' => $language['language'],
			);
		}
		$refusal = $this->rules()->fallback_refusal( $settings, $language['language'] );
		if ( null !== $refusal ) {
			return $refusal;
		}

		return $this->remove_rule( 'language', Project_Rules_Service_Weglot::LANGUAGE_PAIRS, $language['id'], $api_key, $language['language'] );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function update_excluded_block( $input = null ) {
		$allowed = $this->guard( 'weglot/update-excluded-block' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$input = is_array( $input ) ? $input : array();
		$id    = $this->rules()->rule_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$body = $this->rules()->block_changes( $input );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( array() === $body ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give the "selector" or the "description" to change.', 'weglot' ), array( 'status' => 400 ) );
		}

		$result = $this->rules()->update( Project_Rules_Service_Weglot::EXCLUDED_BLOCKS, $id, $body, $api_key );
		if ( ! $result['success'] ) {
			return $this->rule_error( 'block', $result, 'update' );
		}
		$this->forget_cached_settings();
		if ( ! isset( $result['body']['uuid'] ) ) {
			return $this->unreadable_change();
		}

		return array(
			'status' => 'updated',
			'block'  => array( 'id' => $id ) + $this->rules()->block_from_answer( $result['body'] ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function remove_excluded_block( $input = null ) {
		return $this->remove_rule_by_id( 'weglot/remove-excluded-block', 'block', Project_Rules_Service_Weglot::EXCLUDED_BLOCKS, $input );
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function update_excluded_path( $input = null ) {
		$allowed = $this->guard( 'weglot/update-excluded-path' );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$input = is_array( $input ) ? $input : array();
		$id    = $this->rules()->rule_id( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$targets = array();
		// The target languages are only needed to check the languages given.
		if ( array_key_exists( 'languages', $input ) ) {
			$settings = $this->read_project_settings( $api_key );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$targets = array_keys( $this->rules()->languages( $settings ) );
		}
		$fields = $this->rules()->path_changes( $input, $targets );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( array() === $fields ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give at least one field of the excluded path to change.', 'weglot' ), array( 'status' => 400 ) );
		}

		$result = $this->rules()->update( Project_Rules_Service_Weglot::EXCLUDED_PATHS, $id, $this->rules()->path_body( $fields ), $api_key );
		if ( ! $result['success'] ) {
			return $this->rule_error( 'path', $result, 'update' );
		}
		$this->forget_cached_settings();
		if ( ! isset( $result['body']['uuid'] ) ) {
			return $this->unreadable_change();
		}

		return array(
			'status' => 'updated',
			'path'   => array( 'id' => $id ) + $this->rules()->path_from_answer( $result['body'] ),
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>|WP_Error
	 * @since 6.5.3
	 */
	public function remove_excluded_path( $input = null ) {
		return $this->remove_rule_by_id( 'weglot/remove-excluded-path', 'path', Project_Rules_Service_Weglot::EXCLUDED_PATHS, $input );
	}

	/**
	 * A 200 without the rule: the change cannot be confirmed.
	 *
	 * @return WP_Error
	 */
	private function unreadable_change() {
		return new WP_Error( 'weglot_rule_not_saved', __( 'Weglot did not confirm the change: read the rules again with weglot/get-translation-rules.', 'weglot' ), array( 'status' => 502 ) );
	}

	/**
	 * @param string $ability
	 * @param string $name     block or path.
	 * @param string $endpoint
	 * @param mixed  $input
	 * @return array<string,mixed>|WP_Error
	 */
	private function remove_rule_by_id( $ability, $name, $endpoint, $input ) {
		$allowed = $this->guard( $ability );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$api_key = $this->connected_api_key();
		if ( is_wp_error( $api_key ) ) {
			return $api_key;
		}

		$id = $this->rules()->rule_id( is_array( $input ) ? $input : array() );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return $this->remove_rule( $name, $endpoint, $id, $api_key, $id );
	}

	/**
	 * @param string $name     language, block or path.
	 * @param string $endpoint
	 * @param string $id
	 * @param string $api_key
	 * @param string $removed  What the output names: the language code or the rule id.
	 * @return array<string,mixed>|WP_Error
	 */
	private function remove_rule( $name, $endpoint, $id, $api_key, $removed ) {
		$key    = 'language' === $name ? 'language' : 'id';
		$result = $this->rules()->delete( $endpoint, $id, $api_key );
		if ( $result['success'] ) {
			$this->forget_cached_settings();
			return array(
				'status' => 'removed',
				$key     => $removed,
			);
		}
		if ( 404 === $result['code'] && isset( $result['body']['status'] ) ) {
			$settings = weglot_get_service( Option_Service_Weglot::class )->get_project_settings( $api_key );
			if ( null === $settings ) {
				return $this->rule_error( $name, array( 'code' => 0 ) + $result, 'delete' );
			}
			if ( ! $this->rules()->lists( $settings, $id ) ) {
				return array(
					'status' => 'already_absent',
					$key     => $removed,
				);
			}
			return new WP_Error( 'weglot_rule_not_found', __( 'Weglot has no rule of this kind with this id: nothing was removed. Check the id with weglot/get-translation-rules.', 'weglot' ), array( 'status' => 404 ) + array( 'http_code' => 404 ) );
		}

		return $this->rule_error( $name, $result, 'delete' );
	}

	/**
	 * Creates a rule unless the project already has it. The API refuses a duplicate with the same
	 * 422 as an invalid rule: after a 422 the settings are read again, and a rule found there was
	 * created by a concurrent call, so the answer does not depend on the wording of the error.
	 *
	 * @param string                                   $name      Output key: language, block or path.
	 * @param string                                   $endpoint
	 * @param array<string,mixed>                      $body      What is sent to the API.
	 * @param array<string,mixed>                      $requested The rule as the output shows it.
	 * @param callable(object): (array<string,mixed>|null) $find  The rule of the project with the same identity.
	 * @param object                                   $settings
	 * @param string                                   $api_key
	 * @return array<string,mixed>|WP_Error
	 */
	private function create_rule( $name, $endpoint, array $body, array $requested, callable $find, $settings, $api_key ) {
		$existing = $find( $settings );
		if ( null !== $existing ) {
			return $this->rule_already_present( $name, $existing, $requested );
		}

		$result = $this->rules()->create( $endpoint, $body, $api_key );
		if ( $result['success'] ) {
			$this->forget_cached_settings();
			// The settings may not list the new rule for a few seconds: its id comes from the answer.
			return array(
				'status'          => 'created',
				'matches_request' => true,
				$name             => array( 'id' => isset( $result['body']['uuid'] ) && is_string( $result['body']['uuid'] ) ? $result['body']['uuid'] : null ) + $requested,
			);
		}

		if ( 422 === $result['code'] ) {
			$settings = weglot_get_service( Option_Service_Weglot::class )->get_project_settings( $api_key );
			// A duplicate cannot be ruled out: retrying is the way to know.
			if ( null === $settings ) {
				return $this->rule_error( $name, array( 'code' => 0 ) + $result );
			}
			$existing = $find( $settings );
			if ( null !== $existing ) {
				return $this->rule_already_present( $name, $existing, $requested );
			}
		}

		return $this->rule_error( $name, $result );
	}

	/**
	 * @param string              $name
	 * @param array<string,mixed> $existing
	 * @param array<string,mixed> $requested
	 * @return array<string,mixed>
	 */
	private function rule_already_present( $name, array $existing, array $requested ) {
		$matches = true;
		foreach ( $requested as $field => $value ) {
			// A block given without a note matches whatever note it has.
			if ( 'description' === $field && null === $value ) {
				continue;
			}
			if ( ! array_key_exists( $field, $existing ) || $existing[ $field ] !== $value ) {
				$matches = false;
			}
		}

		return array(
			'status'          => 'already_present',
			'matches_request' => $matches,
			$name             => $existing,
		);
	}

	/**
	 * @param string                                             $name      language, block or path.
	 * @param array{success: bool, code: int, body: array<string,mixed>} $result
	 * @param string                                             $operation create, update or delete.
	 * @return WP_Error
	 */
	private function rule_error( $name, array $result, $operation = 'create' ) {
		$code = $result['code'];
		$body = $result['body'];
		$data = array( 'http_code' => $code );
		foreach ( array( 'violations', 'detail' ) as $key ) {
			if ( isset( $body[ $key ] ) ) {
				$data[ $key ] = $body[ $key ];
			}
		}
		// Only an answer of the API itself (a problem document) speaks for the rule or the key: a
		// proxy in front of it may also answer 403 or 404.
		$from_api = isset( $body['status'] );
		$nothing  = 'create' === $operation ? __( 'nothing was added', 'weglot' ) : __( 'nothing was changed', 'weglot' );

		if ( 402 === $code ) {
			/* translators: %s: "nothing was added" or "nothing was changed". */
			return new WP_Error( 'weglot_plan_limit', sprintf( __( 'The Weglot plan of this project allows no more languages: %s.', 'weglot' ), $nothing ), array( 'status' => 402 ) + $data );
		}
		if ( 'create' === $operation && 'language' === $name && 400 === $code ) {
			return new WP_Error( 'weglot_unknown_language', __( 'Weglot does not know this language code: nothing was added.', 'weglot' ), array( 'status' => 400 ) + $data );
		}
		if ( 'update' === $operation && 404 === $code && $from_api ) {
			return new WP_Error( 'weglot_rule_not_found', __( 'The Weglot project has no rule with this id: it was removed or never existed. Read the rules again with weglot/get-translation-rules.', 'weglot' ), array( 'status' => 404 ) + $data );
		}
		if ( 403 === $code && $from_api ) {
			$message = 'create' === $operation
				? __( 'The Weglot project key of this site cannot create this kind of rule: nothing was added. Ask the site owner to add it from the Weglot dashboard or to contact Weglot support.', 'weglot' )
				: __( 'The Weglot project key of this site cannot change or remove rules: nothing was changed. Ask the site owner to do it from the Weglot dashboard or to contact Weglot support.', 'weglot' );
			return new WP_Error( 'weglot_rule_not_allowed', $message, array( 'status' => 409 ) + $data );
		}
		if ( 400 === $code || 422 === $code ) {
			/* translators: %s: "nothing was added" or "nothing was changed". */
			return new WP_Error( 'weglot_rule_rejected', sprintf( __( 'Weglot refused this rule: %s, and the same call will be refused again.', 'weglot' ), $nothing ), array( 'status' => 422 ) + $data );
		}

		$retry = array(
			'create' => __( 'The rule may not have been saved to Weglot: retry later. A rule that was saved comes back as "already_present".', 'weglot' ),
			'update' => __( 'The change may not have been saved to Weglot: retry later, the same change can be sent again.', 'weglot' ),
			'delete' => __( 'The rule may not have been removed from Weglot: retry later. A rule already removed comes back as "already_absent".', 'weglot' ),
		);

		return new WP_Error( 'weglot_rule_not_saved', $retry[ $operation ], array( 'status' => $this->upstream_status( $code ) ) + $data );
	}

	/**
	 * @return Project_Rules_Service_Weglot
	 */
	private function rules() {
		return weglot_get_service( Project_Rules_Service_Weglot::class );
	}

	/**
	 * The front reads the project settings from this cache for five minutes.
	 *
	 * @return void
	 */
	private function forget_cached_settings() {
		delete_transient( 'weglot_cache_cdn' );
		weglot_get_service( Option_Service_Weglot::class )->forget_memoized_options();
		// The REST answer goes through the page translation at shutdown, which reads the settings
		// again from an endpoint a few seconds behind the write and would cache them for 5 minutes.
		add_action( 'shutdown', array( $this, 'forget_cached_settings_at_shutdown' ), PHP_INT_MAX );
	}

	/**
	 * @return void
	 * @since 6.5.3
	 */
	public function forget_cached_settings_at_shutdown() {
		delete_transient( 'weglot_cache_cdn' );
	}

	/**
	 * @return string|WP_Error The private key of the connected Weglot 2 project.
	 */
	private function connected_api_key() {
		$api_key = weglot_get_service( Option_Service_Weglot::class )->get_api_key_private();
		if ( ! is_string( $api_key ) || '' === $api_key ) {
			return new WP_Error( 'weglot_not_connected', __( 'The site is not connected to a Weglot project: run weglot/setup first.', 'weglot' ), array( 'status' => 409 ) );
		}

		if ( 2 !== weglot_get_service( Version_Service_Weglot::class )->get_version_from_api_key_private( $api_key ) ) {
			return new WP_Error( 'weglot_v1_project', __( 'The site is connected to a Weglot 1 project; change it from the Weglot settings screen.', 'weglot' ), array( 'status' => 409 ) );
		}

		return $api_key;
	}

	/**
	 * @param string $api_key
	 * @return object|WP_Error
	 */
	private function read_project_settings( $api_key ) {
		$settings = weglot_get_service( Option_Service_Weglot::class )->get_project_settings( $api_key );
		if ( null === $settings ) {
			return new WP_Error( 'weglot_settings_unavailable', __( 'The Weglot project settings could not be read: nothing was changed. Retry later.', 'weglot' ), array( 'status' => 502 ) );
		}

		return $settings;
	}

	/**
	 * @param array<string,mixed> $fields
	 * @param string              $api_key
	 * @return true|WP_Error
	 */
	private function patch_settings( array $fields, $api_key ) {
		/** @var Option_Service_Weglot $option_services */
		$option_services = weglot_get_service( Option_Service_Weglot::class );

		$response = $option_services->patch_project_settings( $fields, $api_key );
		if ( true === $response['success'] ) {
			$this->forget_cached_settings();
			return true;
		}

		$code = isset( $response['code'] ) && is_int( $response['code'] ) ? $response['code'] : 0;
		$body = isset( $response['body'] ) && is_array( $response['body'] ) ? $response['body'] : array();
		if ( 400 === $code || 422 === $code ) {
			$data = array(
				'status'    => 422,
				'http_code' => $code,
			);
			foreach ( array( 'violations', 'detail' ) as $key ) {
				if ( isset( $body[ $key ] ) ) {
					$data[ $key ] = $body[ $key ];
				}
			}
			return new WP_Error( 'weglot_settings_rejected', __( 'Weglot refused these settings: nothing was changed, and the same call will be refused again.', 'weglot' ), $data );
		}

		return new WP_Error(
			'weglot_settings_not_saved',
			__( 'The settings could not be saved to Weglot: nothing was changed. Retry later, unless "http_code" is 401 or 403.', 'weglot' ),
			array(
				'status'    => $this->upstream_status( $code ),
				'http_code' => $code,
			)
		);
	}

	/**
	 * The REST status of a refused Weglot call: agents retry a 5xx, so only an unreachable or
	 * failing API gets one. A refusal the same call would meet again gets a 4xx.
	 *
	 * @param int $http_code The Weglot API answer, 0 when it could not be reached.
	 * @return int
	 */
	private function upstream_status( $http_code ) {
		if ( 400 === $http_code || 422 === $http_code ) {
			return 422;
		}

		return $http_code >= 400 && $http_code < 500 ? 409 : 502;
	}

	/**
	 * The API validates the whole custom settings on every write and refuses a switcher style
	 * without a flag type: the missing style keys get the plugin's defaults, the others are kept.
	 *
	 * @param object $settings
	 * @return stdClass
	 */
	private function custom_settings_with_button_style( $settings ) {
		// An empty object comes back from json_decode() as an empty array.
		$custom_settings = isset( $settings->custom_settings ) && $settings->custom_settings instanceof stdClass ? $settings->custom_settings : new stdClass();
		$button_style    = isset( $custom_settings->button_style ) && $custom_settings->button_style instanceof stdClass ? $custom_settings->button_style : new stdClass();

		$defaults = weglot_get_service( Option_Service_Weglot::class )->get_options_default();
		foreach ( $defaults['custom_settings']['button_style'] as $key => $value ) {
			if ( ! property_exists( $button_style, $key ) ) {
				$button_style->$key = $value;
			}
		}

		$custom_settings->button_style = $button_style;

		return $custom_settings;
	}

	/**
	 * @param string $existing
	 * @param string $css Trimmed, with \n line endings.
	 * @return string The existing CSS, unchanged when it already holds the rules on lines of their own.
	 */
	private function append_css( $existing, $css ) {
		// Whole lines only: ".a{}" is not already in ".b .a{}".
		if ( false !== strpos( "\n" . str_replace( "\r\n", "\n", $existing ) . "\n", "\n" . $css . "\n" ) ) {
			return $existing;
		}

		return '' === trim( $existing ) ? $css : rtrim( $existing ) . "\n" . $css;
	}

	/**
	 * @param mixed $input
	 * @return string|WP_Error The CSS, trimmed, with \n line endings.
	 */
	private function css_input( $input ) {
		$css = is_array( $input ) && isset( $input['css'] ) && is_string( $input['css'] ) ? trim( str_replace( "\r\n", "\n", $input['css'] ) ) : '';
		// The front prints the CSS unescaped inside <style>.
		if ( '' === $css || false !== strpos( $css, '<' ) ) {
			return new WP_Error( 'weglot_invalid_css', __( 'The CSS must not be empty and cannot contain "<".', 'weglot' ), array( 'status' => 400 ) );
		}

		return $css;
	}

	/**
	 * @param object $settings
	 * @return array{0: string, 1: string} The project CSS, then the switcher style CSS the front prints, null as '' and with \n line endings.
	 */
	private function read_custom_css( $settings ) {
		$project_css = isset( $settings->custom_css ) && is_string( $settings->custom_css ) ? $settings->custom_css : '';
		$front_css   = '';
		if (
			isset( $settings->custom_settings->button_style->custom_css )
			&& $settings->custom_settings instanceof stdClass
			&& $settings->custom_settings->button_style instanceof stdClass
			&& is_string( $settings->custom_settings->button_style->custom_css )
		) {
			$front_css = $settings->custom_settings->button_style->custom_css;
		}

		return array( str_replace( "\r\n", "\n", $project_css ), str_replace( "\r\n", "\n", $front_css ) );
	}

	/**
	 * @param string $css       As read_custom_css() returns it.
	 * @param string $front_css As read_custom_css() returns it.
	 * @return string
	 */
	private function css_version( $css, $front_css ) {
		// JSON keeps "a\n" + "b" apart from "a" + "\nb".
		return md5( (string) wp_json_encode( array( $css, $front_css ) ) );
	}

	/**
	 * Writes the same CSS to both fields: the settings form copies the project CSS over the
	 * switcher style CSS on save, so clearing only one would bring it back.
	 *
	 * @param object $settings
	 * @param string $css      '' removes the CSS.
	 * @param string $api_key
	 * @return true|WP_Error
	 */
	private function write_custom_css( $settings, $css, $api_key ) {
		$custom_settings = $this->custom_settings_with_button_style( $settings );
		// The weglot_css_custom_inline filter hands this value to callbacks expecting a string.
		$custom_settings->button_style->custom_css = $css;

		return $this->patch_settings(
			array(
				// A project without CSS holds null, as a new project does.
				'customCss'      => '' === $css ? null : $css,
				'customSettings' => wp_json_encode( $custom_settings ),
			),
			$api_key
		);
	}

	/**
	 * @param object $settings
	 * @return string[] The source language, then the published destination languages: the redirect
	 *                  does not check that its fallback is public.
	 */
	private function project_languages( $settings ) {
		$languages = isset( $settings->language_from ) && is_string( $settings->language_from ) ? array( $settings->language_from ) : array();
		if ( isset( $settings->languages ) && is_array( $settings->languages ) ) {
			foreach ( $settings->languages as $language ) {
				if ( isset( $language->language_to, $language->enabled ) && is_string( $language->language_to ) && true === $language->enabled ) {
					$languages[] = $language->language_to;
				}
			}
		}

		return $languages;
	}

	/**
	 * Runs in the execute callbacks, not in the permission callback: REST runs the permission
	 * callback twice per call, and outside REST core replaces its error with a generic one.
	 * The IP comes first, so a refused caller does not use up the allowed caller's calls.
	 *
	 * @param string $ability
	 * @return true|WP_Error
	 */
	private function guard( $ability ) {
		$allowed = $this->check_client_ip( $ability );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		return $this->throttle( $ability );
	}

	/**
	 * Only REMOTE_ADDR: forwarded headers are set by the client. Behind a proxy, list the proxy IP.
	 *
	 * @param string $ability
	 * @return true|WP_Error
	 */
	private function check_client_ip( $ability ) {
		/**
		 * IP addresses allowed to run the Weglot abilities, compared with REMOTE_ADDR. Single
		 * addresses only, no CIDR range. Empty (default): no restriction.
		 *
		 * @param string[] $ips
		 * @param string   $ability Ability name, e.g. weglot/setup.
		 * @since 6.5.3
		 */
		$ips = apply_filters( 'weglot_abilities_allowed_ips', array(), $ability );
		$ips = is_array( $ips ) ? array_filter( $ips, 'is_string' ) : array();
		if ( array() === $ips ) {
			return true;
		}

		// phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__ -- set by the web server, compared in is_same_ip(); REST answers are not page-cached.
		$client_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' !== $client_ip ) {
			foreach ( $ips as $ip ) {
				if ( $this->is_same_ip( $client_ip, trim( $ip ) ) ) {
					return true;
				}
			}
		}

		return new WP_Error(
			'weglot_ip_not_allowed',
			__( 'This ability cannot be run from this IP address.', 'weglot' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Compares the binary forms, so ::1 matches 0:0:0:0:0:0:0:1.
	 *
	 * @param string $first
	 * @param string $second
	 * @return bool
	 */
	private function is_same_ip( $first, $second ) {
		if ( false !== filter_var( $first, FILTER_VALIDATE_IP ) && false !== filter_var( $second, FILTER_VALIDATE_IP ) ) {
			return $this->ip_to_binary( $first ) === $this->ip_to_binary( $second );
		}

		return $first === $second;
	}

	/**
	 * A dual-stack server reports an IPv4 client as ::ffff:a.b.c.d: reduced to its IPv4 form.
	 *
	 * @param string $ip A valid IP address.
	 * @return string
	 */
	private function ip_to_binary( $ip ) {
		$binary = (string) inet_pton( $ip );
		if ( 16 === strlen( $binary ) && 0 === strpos( $binary, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return substr( $binary, 12 );
		}

		return $binary;
	}

	/**
	 * Fixed window per user and per ability. Read then write, not atomic: two concurrent calls
	 * can both pass at the limit, which is fine against a loop.
	 *
	 * @param string $ability
	 * @return true|WP_Error
	 */
	private function throttle( $ability ) {
		/**
		 * Calls allowed per minute, per user and per ability. 0 or less: no limit.
		 *
		 * @param int    $limit
		 * @param string $ability Ability name, e.g. weglot/setup.
		 * @since 6.5.3
		 */
		$limit = (int) apply_filters( 'weglot_abilities_rate_limit', 5, $ability );
		if ( $limit <= 0 ) {
			return true;
		}

		$transient = $this->rate_limit_transient( $ability );
		$now       = time();
		$window    = get_transient( $transient );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= self::RATE_LIMIT_WINDOW ) {
			$window = array(
				'start' => $now,
				'count' => 0,
			);
		}

		// Never 0: a transient set with no expiration would never expire.
		$seconds_left = min( self::RATE_LIMIT_WINDOW, max( 1, self::RATE_LIMIT_WINDOW - ( $now - (int) $window['start'] ) ) );
		if ( (int) $window['count'] >= $limit ) {
			return new WP_Error(
				'weglot_rate_limited',
				/* translators: %d: seconds to wait before the next call. */
				sprintf( __( 'Too many calls to this ability: retry in %d seconds.', 'weglot' ), $seconds_left ),
				array(
					'status'      => 429,
					'retry_after' => $seconds_left,
				)
			);
		}

		$window['count'] = (int) $window['count'] + 1;
		set_transient( $transient, $window, $seconds_left );

		return true;
	}

	/**
	 * @param string $ability
	 * @return string
	 */
	private function rate_limit_transient( $ability ) {
		return self::RATE_LIMIT_TRANSIENT_PREFIX . md5( get_current_user_id() . '|' . $ability );
	}

	/**
	 * Only what an agent needs from the project settings: they also hold every local setting.
	 *
	 * @param array<string,mixed> $settings
	 * @return array{language_from: string, languages: string[]}
	 */
	private function project_summary( array $settings ) {
		$languages = array();
		if ( isset( $settings['languages'] ) && is_array( $settings['languages'] ) ) {
			foreach ( $settings['languages'] as $language ) {
				if ( is_array( $language ) && isset( $language['language_to'] ) && is_string( $language['language_to'] ) ) {
					$languages[] = $language['language_to'];
				}
			}
		}

		return array(
			'language_from' => isset( $settings['language_from'] ) && is_string( $settings['language_from'] ) ? $settings['language_from'] : '',
			'languages'     => $languages,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function project_output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'language_from' => array( 'type' => 'string' ),
				'languages'     => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			'required'   => array( 'language_from', 'languages' ),
		);
	}
}
