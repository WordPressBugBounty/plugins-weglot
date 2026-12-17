<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;
use WP_Error;

/**
 * Creates, changes and removes the translation rules of the connected Weglot 2 project with its
 * private key: target languages, excluded blocks and excluded paths (/projects/<rule>). A key
 * created before Weglot let project keys change and remove rules can only create them.
 *
 * @since 6.5.3
 */
class Project_Rules_Service_Weglot {

	const LANGUAGE_PAIRS = '/projects/language-pairs';

	const EXCLUDED_BLOCKS = '/projects/excluded-blocks';

	const EXCLUDED_PATHS = '/projects/excluded-paths';

	const PATH_TYPES = array( 'IS_EXACTLY', 'CONTAIN', 'START_WITH', 'END_WITH', 'NOT_IS_EXACTLY', 'NOT_CONTAIN', 'NOT_START_WITH', 'NOT_END_WITH', 'MATCH_REGEX' );

	const EXCLUSION_BEHAVIORS = array( 'REDIRECT', 'NOT_TRANSLATED', 'NOT_FOUND' );

	const ID_PATTERN = '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$';

	/**
	 * @param string              $endpoint One of the class constants.
	 * @param array<string,mixed> $body     Fields as the API takes them (camelCase).
	 * @param string              $api_key_private
	 * @return array{success: bool, code: int, body: array<string,mixed>} code 0 when the API could not be reached.
	 * @since 6.5.3
	 */
	public function create( $endpoint, array $body, $api_key_private ) {
		return $this->send( 'POST', $endpoint, $body, $api_key_private );
	}

	/**
	 * @param string              $endpoint One of the class constants.
	 * @param string              $id       Id of the rule, see is_rule_id().
	 * @param array<string,mixed> $body     Only the fields to change, as the API takes them.
	 * @param string              $api_key_private
	 * @return array{success: bool, code: int, body: array<string,mixed>} code 0 when the API could not be reached or the id is not one.
	 * @since 6.5.3
	 */
	public function update( $endpoint, $id, array $body, $api_key_private ) {
		if ( ! $this->is_rule_id( $id ) ) {
			return $this->failure();
		}

		return $this->send( 'PATCH', $endpoint . '/' . rawurlencode( $id ), $body, $api_key_private );
	}

	/**
	 * @param string $endpoint One of the class constants.
	 * @param string $id       Id of the rule, see is_rule_id().
	 * @param string $api_key_private
	 * @return array{success: bool, code: int, body: array<string,mixed>} code 0 when the API could not be reached or the id is not one.
	 * @since 6.5.3
	 */
	public function delete( $endpoint, $id, $api_key_private ) {
		if ( ! $this->is_rule_id( $id ) ) {
			return $this->failure();
		}

		return $this->send( 'DELETE', $endpoint . '/' . rawurlencode( $id ), null, $api_key_private );
	}

	/**
	 * The id goes into the request URL: anything but a UUID could reach another route with the key.
	 *
	 * @param mixed $id
	 * @return bool
	 * @since 6.5.3
	 */
	public function is_rule_id( $id ) {
		// D: without it, $ also matches before a final line break.
		return is_string( $id ) && 1 === preg_match( '/' . self::ID_PATTERN . '/D', $id );
	}

	/**
	 * @param array<string,mixed> $input As an ability receives it.
	 * @return string|WP_Error
	 * @since 6.5.3
	 */
	public function rule_id( array $input ) {
		if ( ! isset( $input['id'] ) || ! $this->is_rule_id( $input['id'] ) ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give the "id" of the rule as weglot/get-translation-rules returns it.', 'weglot' ), array( 'status' => 400 ) );
		}

		return $input['id'];
	}

	/**
	 * @param object $settings
	 * @param mixed  $code     As an ability receives it.
	 * @return array{id: string|null, language: string}|WP_Error id null when the project has no such target language.
	 * @since 6.5.3
	 */
	public function target_language( $settings, $code ) {
		$code = is_string( $code ) ? strtolower( trim( $code ) ) : '';
		if ( '' === $code ) {
			return new WP_Error( 'weglot_invalid_rule', __( 'Give the code of a target language, e.g. es.', 'weglot' ), array( 'status' => 400 ) );
		}
		if ( isset( $settings->language_from ) && $code === $settings->language_from ) {
			return new WP_Error( 'weglot_invalid_language', __( 'This is the source language of the Weglot project, not a target language.', 'weglot' ), array( 'status' => 400 ) );
		}

		$languages = $this->languages( $settings );
		if ( ! isset( $languages[ $code ] ) ) {
			return array(
				'id'       => null,
				'language' => $code,
			);
		}
		// Listed without an id it can be changed by: never reported as absent.
		if ( ! $this->is_rule_id( $languages[ $code ]['id'] ) ) {
			return new WP_Error( 'weglot_rule_not_saved', __( 'Weglot did not give the id of this language: nothing was changed. Retry later.', 'weglot' ), array( 'status' => 502 ) );
		}

		return array(
			'id'       => $languages[ $code ]['id'],
			'language' => $code,
		);
	}

	/**
	 * The redirect sends first-time visitors to the fallback without checking that it is public.
	 *
	 * @param object $settings
	 * @param string $code
	 * @return WP_Error|null
	 * @since 6.5.3
	 */
	public function fallback_refusal( $settings, $code ) {
		if ( isset( $settings->auto_switch_fallback ) && $code === $settings->auto_switch_fallback ) {
			return new WP_Error( 'weglot_language_is_fallback', __( 'Visitors are redirected to this language when theirs is not available: choose another fallback with weglot/set-auto-switch first.', 'weglot' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Whether a rule of any kind has this id: an id of another kind sent to an endpoint gets the
	 * same 404 as a rule already removed.
	 *
	 * @param object $settings
	 * @param string $id
	 * @return bool
	 * @since 6.5.3
	 */
	public function lists( $settings, $id ) {
		$rules = array_merge( array_values( $this->languages( $settings ) ), $this->excluded_blocks( $settings ), $this->excluded_paths( $settings ) );

		return in_array( $id, array_column( $rules, 'id' ), true );
	}

	/**
	 * Checks the fields of an excluded block to change.
	 *
	 * @param array<string,mixed> $input
	 * @return array{value?: string, description?: string|null}|WP_Error Only the fields given, as the API names them.
	 * @since 6.5.3
	 */
	public function block_changes( array $input ) {
		$body = array();
		if ( array_key_exists( 'selector', $input ) ) {
			$selector = is_string( $input['selector'] ) ? trim( $input['selector'] ) : '';
			if ( '' === $selector ) {
				return new WP_Error( 'weglot_invalid_rule', __( 'Give the CSS selector of the elements to leave untranslated.', 'weglot' ), array( 'status' => 400 ) );
			}
			$body['value'] = $selector;
		}
		if ( array_key_exists( 'description', $input ) ) {
			$description = is_string( $input['description'] ) ? trim( $input['description'] ) : '';
			// Weglot refuses markup in the note: refused here rather than stripped, so nothing is changed silently.
			if ( false !== strpos( $description, '<' ) ) {
				return new WP_Error( 'weglot_invalid_rule', __( 'The description must be plain text, without "<".', 'weglot' ), array( 'status' => 400 ) );
			}
			$body['description'] = '' === $description ? null : $description;
		}

		return $body;
	}

	/**
	 * @param array<string,mixed> $body What the API answers for an excluded block.
	 * @return array{id: string|null, selector: string, description: string|null}
	 * @since 6.5.3
	 */
	public function block_from_answer( array $body ) {
		return array(
			'id'          => isset( $body['uuid'] ) && is_string( $body['uuid'] ) ? $body['uuid'] : null,
			'selector'    => isset( $body['value'] ) && is_string( $body['value'] ) ? $body['value'] : '',
			'description' => isset( $body['description'] ) && is_string( $body['description'] ) ? $body['description'] : null,
		);
	}

	/**
	 * The target languages of the project settings, private ones included.
	 *
	 * @param object $settings As read by Option_Service_Weglot::get_project_settings().
	 * @return array<string, array{id: string|null, published: bool}> Keyed by the language code as Weglot 2 names it (e.g. pt-br).
	 * @since 6.5.3
	 */
	public function languages( $settings ) {
		$languages = array();
		if ( isset( $settings->languages ) && is_array( $settings->languages ) ) {
			foreach ( $settings->languages as $language ) {
				if ( isset( $language->language_to ) && is_string( $language->language_to ) ) {
					$languages[ $language->language_to ] = array(
						'id'        => $this->id_of( $language ),
						'published' => isset( $language->enabled ) && true === $language->enabled,
					);
				}
			}
		}

		return $languages;
	}

	/**
	 * @param object $settings
	 * @return array<int, array{id: string|null, selector: string, description: string|null}>
	 * @since 6.5.3
	 */
	public function excluded_blocks( $settings ) {
		$blocks = array();
		if ( isset( $settings->excluded_blocks ) && is_array( $settings->excluded_blocks ) ) {
			foreach ( $settings->excluded_blocks as $block ) {
				if ( isset( $block->value ) && is_string( $block->value ) ) {
					$blocks[] = array(
						'id'          => $this->id_of( $block ),
						'selector'    => $block->value,
						'description' => isset( $block->description ) && is_string( $block->description ) ? $block->description : null,
					);
				}
			}
		}

		return $blocks;
	}

	/**
	 * @param object $settings
	 * @return array<int, array{id: string|null, value: string, type: string, languages: string[], exclusion_behavior: string, language_button_displayed: bool}>
	 * @since 6.5.3
	 */
	public function excluded_paths( $settings ) {
		$paths = array();
		if ( isset( $settings->excluded_paths ) && is_array( $settings->excluded_paths ) ) {
			foreach ( $settings->excluded_paths as $path ) {
				if ( ! isset( $path->value, $path->type ) || ! is_string( $path->value ) || ! is_string( $path->type ) ) {
					continue;
				}
				$languages = isset( $path->excluded_languages ) && is_array( $path->excluded_languages ) ? array_values( array_filter( $path->excluded_languages, 'is_string' ) ) : array();
				sort( $languages );
				$paths[] = array(
					'id'                        => $this->id_of( $path ),
					'value'                     => $path->value,
					'type'                      => $path->type,
					'languages'                 => $languages,
					'exclusion_behavior'        => isset( $path->exclusion_behavior ) && is_string( $path->exclusion_behavior ) ? $path->exclusion_behavior : 'NOT_TRANSLATED', // The front's default.
					'language_button_displayed' => isset( $path->language_button_displayed ) && true === $path->language_button_displayed,
				);
			}
		}

		return $paths;
	}

	/**
	 * Checks the fields of a new excluded path as an ability receives them; the missing ones get
	 * their defaults.
	 *
	 * @param array<string,mixed> $input
	 * @param string[]            $target_languages Codes of the project's target languages.
	 * @return array{value: string, type: string, languages: string[], exclusion_behavior: string, language_button_displayed: bool}|WP_Error
	 * @since 6.5.3
	 */
	public function new_path( array $input, array $target_languages ) {
		$defaults = array(
			'value'                     => '',
			'type'                      => '',
			'languages'                 => array(),
			'exclusion_behavior'        => 'REDIRECT',
			'language_button_displayed' => false,
		);
		$fields   = $this->path_changes( $input + $defaults, $target_languages );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		return array_merge( $defaults, $fields );
	}

	/**
	 * Checks the fields of an excluded path to change. Only the fields given are returned, so a
	 * change never sends a default the request did not ask for.
	 *
	 * @param array<string,mixed> $input
	 * @param string[]            $target_languages Codes of the project's target languages; only read when languages are given.
	 * @return array{value?: string, type?: string, languages?: string[], exclusion_behavior?: string, language_button_displayed?: bool}|WP_Error
	 * @since 6.5.3
	 */
	public function path_changes( array $input, array $target_languages ) {
		$invalid = new WP_Error( 'weglot_invalid_rule', __( 'Give a path "value", a "type" and, if any, an "exclusion_behavior" among the listed ones.', 'weglot' ), array( 'status' => 400 ) );
		$fields  = array();

		if ( array_key_exists( 'value', $input ) ) {
			$value = is_string( $input['value'] ) ? trim( $input['value'] ) : '';
			if ( '' === $value ) {
				return $invalid;
			}
			$fields['value'] = $value;
		}
		if ( array_key_exists( 'type', $input ) ) {
			if ( ! in_array( $input['type'], self::PATH_TYPES, true ) ) {
				return $invalid;
			}
			$fields['type'] = (string) $input['type'];
		}
		if ( array_key_exists( 'languages', $input ) ) {
			$languages = $this->path_languages( $input['languages'], $target_languages );
			if ( is_wp_error( $languages ) ) {
				return $languages;
			}
			$fields['languages'] = $languages;
		}
		if ( array_key_exists( 'exclusion_behavior', $input ) ) {
			if ( ! in_array( $input['exclusion_behavior'], self::EXCLUSION_BEHAVIORS, true ) ) {
				return $invalid;
			}
			$fields['exclusion_behavior'] = (string) $input['exclusion_behavior'];
		}
		if ( array_key_exists( 'language_button_displayed', $input ) ) {
			$fields['language_button_displayed'] = true === $input['language_button_displayed'];
		}

		return $fields;
	}

	/**
	 * @param array{value?: string, type?: string, languages?: string[], exclusion_behavior?: string, language_button_displayed?: bool} $fields As new_path() or path_changes() returns them.
	 * @return array<string,mixed> The same fields as the API names them.
	 * @since 6.5.3
	 */
	public function path_body( array $fields ) {
		$names = array(
			'value'                     => 'value',
			'type'                      => 'type',
			'languages'                 => 'languages',
			'exclusion_behavior'        => 'exclusionBehavior',
			'language_button_displayed' => 'languageButtonDisplayed',
		);
		$body  = array();
		foreach ( $names as $field => $name ) {
			if ( array_key_exists( $field, $fields ) ) {
				$body[ $name ] = $fields[ $field ];
			}
		}

		return $body;
	}

	/**
	 * @param array<string,mixed> $body What the API answers for an excluded path.
	 * @return array{id: string|null, value: string, type: string, languages: string[], exclusion_behavior: string, language_button_displayed: bool}
	 * @since 6.5.3
	 */
	public function path_from_answer( array $body ) {
		$languages = isset( $body['languages'] ) && is_array( $body['languages'] ) ? array_values( array_filter( $body['languages'], 'is_string' ) ) : array();
		sort( $languages );

		return array(
			'id'                        => isset( $body['uuid'] ) && is_string( $body['uuid'] ) ? $body['uuid'] : null,
			'value'                     => isset( $body['value'] ) && is_string( $body['value'] ) ? $body['value'] : '',
			'type'                      => isset( $body['type'] ) && is_string( $body['type'] ) ? $body['type'] : '',
			'languages'                 => $languages,
			'exclusion_behavior'        => isset( $body['exclusionBehavior'] ) && is_string( $body['exclusionBehavior'] ) ? $body['exclusionBehavior'] : 'NOT_TRANSLATED',
			'language_button_displayed' => isset( $body['languageButtonDisplayed'] ) && true === $body['languageButtonDisplayed'],
		);
	}

	/**
	 * Weglot stores any string as a language of the rule without checking it, and the front
	 * compares them with the target languages: only those are accepted, private ones included,
	 * as a hidden language can be previewed.
	 *
	 * @param mixed    $languages
	 * @param string[] $target_languages
	 * @return string[]|WP_Error
	 */
	private function path_languages( $languages, array $target_languages ) {
		$codes = array();
		foreach ( is_array( $languages ) ? $languages : array() as $language ) {
			$code = is_string( $language ) ? strtolower( trim( $language ) ) : '';
			if ( ! in_array( $code, $target_languages, true ) ) {
				return new WP_Error(
					'weglot_invalid_language',
					__( 'The languages of an excluded path must be target languages of the Weglot project.', 'weglot' ),
					array(
						'status'    => 400,
						'languages' => $target_languages,
					)
				);
			}
			$codes[] = $code;
		}
		$codes = array_values( array_unique( $codes ) );
		sort( $codes );

		return $codes;
	}

	/**
	 * @param object $rule
	 * @return string|null
	 */
	private function id_of( $rule ) {
		return isset( $rule->uuid ) && is_string( $rule->uuid ) ? $rule->uuid : null;
	}

	/**
	 * @param string                   $method
	 * @param string                   $path
	 * @param array<string,mixed>|null $body
	 * @param string                   $api_key_private
	 * @return array{success: bool, code: int, body: array<string,mixed>}
	 */
	private function send( $method, $path, $body, $api_key_private ) {
		$headers = array(
			'Authorization' => 'Key ' . $api_key_private,
			'Accept'        => 'application/json',
		);
		$args    = array(
			'method'  => $method,
			'timeout' => 15, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- the rule is changed during this request
		);
		if ( null !== $body ) {
			$json = wp_json_encode( $body );
			if ( false === $json ) {
				return $this->failure();
			}
			// The API takes a change as a JSON merge patch only, and answers 415 to application/json.
			$headers['Content-Type'] = 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json';
			$args['body']            = $json;
		}
		$args['headers'] = $headers;

		// The rule must reach the region that holds the project: the API host stored at connection.
		$response = wp_remote_request( Helper_API::get_api_domain( $api_key_private, 'api_base_url' ) . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $this->failure();
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		return array(
			'success' => $code >= 200 && $code < 300,
			'code'    => $code,
			'body'    => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * @return array{success: bool, code: int, body: array<string,mixed>}
	 */
	private function failure() {
		return array(
			'success' => false,
			'code'    => 0,
			'body'    => array(),
		);
	}
}
