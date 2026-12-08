<?php

namespace WeglotWP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Helpers\Helper_API;

/**
 * Translated slugs of Weglot 2 projects.
 *
 * Weglot 1 slugs come from /translations/slugs and are merged into custom_urls by
 * Option_Service_Weglot; this service gives Weglot 2 the same [language => [translated => original]]
 * shape, so URL rewriting, links, the switcher and hreflang need no change.
 *
 * Slugs are cached in one option per language and served even when outdated: a single request
 * refreshes them under a lock, every other request keeps the previous slugs instead of waiting on
 * the API.
 *
 * The API serves a language page by page. A language is only stored once all its pages are read; a
 * language that does not fit in one request's FETCH_BUDGET keeps its progress in an option and the
 * next request resumes it, so a project with tens of thousands of slugs gets them over a few
 * requests instead of never. The API paginates by offset: a slug edited during a crawl can be
 * missed or read twice, which the next version bump (that edit's) refetches.
 *
 * @since 6.5
 *
 * @phpstan-type SlugEntry array{version: string|null, fetched_at: int, purge: int, slugs: array<string, string>, redirects: array<string, string>}
 * @phpstan-type SlugProgress array{version: string|null, started_at: int, purge: int, next_page: int, slugs: array<string, string>, redirects: array<string, string>}
 * @phpstan-type SlugRetry array{until: int, purge: int}
 * @phpstan-type SlugPage array{slugs: array<string, string>, redirects: array<string, string>, next_page: int|null}
 */
class Slug_Translation_V2_Service_Weglot {
	const ROUTE = 'slug-translations/per-slug';

	/**
	 * Single option holding every language, written by 6.5: migrated once, then deleted.
	 */
	const LEGACY_CACHE_OPTION = 'weglot_slugs_v2_cache';

	/**
	 * One option per language: a project with tens of thousands of slugs in several languages does
	 * not fit in one row (max_allowed_packet is 4 MB on MySQL 5.7), and an update_option() that
	 * fails does so without a trace.
	 */
	const LANGUAGE_OPTION_PREFIX = 'weglot_slugs_v2_cache_';
	const PROGRESS_OPTION_PREFIX = 'weglot_slugs_v2_progress_';
	const RETRY_OPTION           = 'weglot_slugs_v2_retry';
	const PURGE_OPTION           = 'weglot_slugs_v2_purge';
	const LOCK_OPTION            = 'weglot_slugs_v2_lock';
	const LAST_ERROR_OPTION      = 'weglot_slugs_v2_last_error';

	/**
	 * Slug targets per API page (the API default).
	 */
	const PER_PAGE = 1000;

	/**
	 * Guards against an API that would never answer next_page: null.
	 */
	const MAX_PAGES = 1000;

	/**
	 * Refreshed at least daily: the API may not bump versions.slugTranslations when only a
	 * redirect changes.
	 */
	const MAX_AGE = 86400;

	/**
	 * Delay before a language whose fetch failed is requested again.
	 */
	const RETRY_DELAY = 300;

	/**
	 * A lock older than this is considered abandoned (the request holding it died).
	 */
	const LOCK_TIMEOUT = 30;

	/**
	 * Total time one request may spend fetching pages; the rest waits for the next request.
	 */
	const FETCH_BUDGET = 5;

	/**
	 * No page is started with less budget left: its shortened timeout would likely expire.
	 */
	const MIN_PAGE_TIME = 1;

	/**
	 * Cache entries resolved for the current request.
	 *
	 * @var array<string, SlugEntry>|null
	 */
	private $entries = null;

	/**
	 * @var bool
	 */
	private $is_loading = false;

	/**
	 * Not tied to the auto_slug_translation_enabled project setting: it only controls the
	 * automatic translation of new slugs, existing translations (manual ones, or imported from a
	 * Weglot 1 project, whose migration leaves the setting off) keep being served.
	 *
	 * @since 6.5
	 *
	 * @param mixed $api_key
	 *
	 * @return bool
	 */
	public function is_enabled( $api_key ) {
		$version_service = weglot_get_service( Version_Service_Weglot::class );
		if ( ! is_string( $api_key ) || ! $version_service instanceof Version_Service_Weglot || 2 !== $version_service->get_version_from_api_key_private( $api_key ) ) {
			return false;
		}

		/** This filter is documented in src/services/class-option-service-weglot.php */
		return (bool) apply_filters( 'weglot_active_slugs', true );
	}

	/**
	 * Translated slugs, in the shape custom_urls expects.
	 *
	 * @since 6.5
	 *
	 * @param array<string, mixed> $options Mapped project options.
	 * @param string $api_key Private API key of the project.
	 * @param string[] $languages Internal codes of the destination languages.
	 *
	 * @return array<string, array<string, string>> [language => [translated slug => original slug]]
	 */
	public function get_slugs( array $options, $api_key, array $languages ) {
		$slugs = array();

		foreach ( $this->get_entries( $options, $api_key, $languages ) as $language => $entry ) {
			$map = $this->reverse_slugs( $entry['slugs'] );
			if ( array() !== $map ) {
				$slugs[ $language ] = $map;
			}
		}

		return $slugs;
	}

	/**
	 * Former translated slugs still pointing to a current one, for the 301s of renamed slugs.
	 *
	 * Only read from what get_slugs() already loaded during the request: no API call.
	 *
	 * @since 6.5
	 *
	 * @param string $language Internal code of the language.
	 *
	 * @return array<string, string> [former translated slug => current translated slug]
	 */
	public function get_redirects( $language ) {
		if ( null === $this->entries || ! isset( $this->entries[ $language ] ) ) {
			return array();
		}

		return $this->entries[ $language ]['redirects'];
	}

	/**
	 * Mark every language as outdated, so the next request refreshes them while the current
	 * slugs keep being served. Called by the Weglot 2 cache purge webhook.
	 *
	 * Only a purge counter: the webhook does not hold the lock, so it must not write the options
	 * the lock holder writes. Each language remembers the counter its fetch started with; a fetch
	 * already running finishes with the previous counter and is refreshed again on the next request.
	 * A counter, not a time: a fetch in the same second as the purge could not be ordered with it.
	 *
	 * @since 6.5
	 *
	 * @return void
	 */
	public function mark_stale() {
		update_option( self::PURGE_OPTION, $this->purge_count() + 1, true );
		$this->entries = null;
	}

	/**
	 * @return int
	 */
	private function purge_count() {
		return (int) get_option( self::PURGE_OPTION, 0 );
	}

	/**
	 * Path to send a former translated slug to.
	 *
	 * Works on the request path as the visitor typed it, before Weglot\Util\Url maps translated
	 * slugs back to original ones: there, a former translated slug equal to another page's
	 * original slug ('contact' for /es/contacto) could not be told apart and the live page would
	 * get a permanent redirect.
	 *
	 * A former slug that is now the current slug of another page is not redirected: that page owns
	 * it. A target that is no longer a current slug is ignored, which also rules out loops.
	 *
	 * Known limitation: a page whose slug is the same in both languages (or untranslated) is not in
	 * custom_urls, so if that slug is also another page's former slug, the request is redirected.
	 *
	 * @since 6.5
	 *
	 * @param string $path Request path, translated slugs, no language segment.
	 * @param string $language Internal code of the language.
	 * @param array<int|string, mixed> $custom_urls [translated slug => original slug] of the language.
	 *
	 * @return string|null Null when nothing has to be redirected.
	 */
	public function find_redirect_path( $path, $language, array $custom_urls ) {
		$redirects = $this->get_redirects( $language );
		if ( array() === $redirects ) {
			return null;
		}

		$segments   = explode( '/', $path );
		$redirected = false;

		foreach ( $segments as $index => $segment ) {
			if ( isset( $redirects[ $segment ] ) && ! isset( $custom_urls[ $segment ] ) && isset( $custom_urls[ $redirects[ $segment ] ] ) ) {
				$segments[ $index ] = $redirects[ $segment ];
				$redirected         = true;
			}
		}

		return $redirected ? implode( '/', $segments ) : null;
	}

	/**
	 * @param array<string, mixed> $options
	 * @param string $api_key
	 * @param string[] $languages
	 *
	 * @return array<string, SlugEntry>
	 */
	private function get_entries( array $options, $api_key, array $languages ) {
		if ( null !== $this->entries ) {
			return $this->entries;
		}

		// A weglot_active_slugs callback, or Helper_API::get_api_domain() on a cold cache, can read
		// the options again: the nested call gets nothing and, unlike the outer one, is not memoised.
		if ( $this->is_loading ) {
			return array();
		}

		$this->is_loading = true;

		try {
			$this->entries = $this->is_enabled( $api_key )
				? $this->load( $this->read_version( $options ), $api_key, $languages )
				: array();
		} finally {
			$this->is_loading = false;
		}

		return $this->entries;
	}

	/**
	 * @param string|null $version
	 * @param string $api_key
	 * @param string[] $languages
	 *
	 * @return array<string, SlugEntry>
	 */
	private function load( $version, $api_key, array $languages ) {
		$fingerprint = hash( 'sha256', $api_key );
		$now         = time();
		$entries     = $this->read_entries( $fingerprint, $languages, false );
		$legacy      = array();
		if ( count( $entries ) < count( $languages ) ) {
			// Right after the update from 6.5: served until the request holding the lock migrates it.
			$legacy   = $this->legacy_entries( $fingerprint, $languages, false );
			$entries += $legacy;
		}
		$retry = $this->read_retry( false );
		$purge = $this->purge_count();

		if ( ( array() !== $legacy || array() !== $this->outdated_languages( $entries, $retry, $languages, $version, $now, $purge ) ) && $this->acquire_lock() ) {
			try {
				// Read again under the lock: the request that held it may have just refreshed.
				$this->migrate_legacy_cache( $fingerprint );
				// A 6.5 cache still there holds a language its own option could not store: kept served.
				$entries  = $this->read_entries( $fingerprint, $languages, true ) + $this->legacy_entries( $fingerprint, $languages, true );
				$retry    = $this->read_retry( true );
				$outdated = $this->outdated_languages( $entries, $retry, $languages, $version, $now, $purge );
				if ( array() !== $outdated ) {
					$entries = $this->refresh( $fingerprint, $entries, $retry, $outdated, $version, $api_key, $now, $purge );
				}
			} finally {
				delete_option( self::LOCK_OPTION );
			}
		}

		return $entries;
	}

	/**
	 * @param string $language
	 *
	 * @return string
	 */
	private function language_option( $language ) {
		return self::LANGUAGE_OPTION_PREFIX . $this->option_suffix( $language );
	}

	/**
	 * @param string $language
	 *
	 * @return string
	 */
	private function progress_option( $language ) {
		return self::PROGRESS_OPTION_PREFIX . $this->option_suffix( $language );
	}

	/**
	 * @param string $language
	 *
	 * @return string
	 */
	private function option_suffix( $language ) {
		return strtolower( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $language ) );
	}

	/**
	 * @param string $option
	 * @param bool $bypass_cache Read the database: the options cache would not see an update made
	 *                           by the request that held the lock.
	 *
	 * @return mixed
	 */
	private function read_option( $option, $bypass_cache ) {
		if ( $bypass_cache ) {
			wp_cache_delete( $option, 'options' );
			$not_options = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $not_options ) && isset( $not_options[ $option ] ) ) {
				unset( $not_options[ $option ] );
				wp_cache_set( 'notoptions', $not_options, 'options' );
			}
		}

		return get_option( $option );
	}

	/**
	 * update_option() returns false both when the value is unchanged and when the query failed
	 * (a row larger than max_allowed_packet): only the database error tells them apart.
	 *
	 * @param string $option
	 * @param mixed $value
	 *
	 * @return bool False when the database refused the write.
	 */
	private function write_option( $option, $value ) {
		global $wpdb;

		$wpdb->last_error = '';
		update_option( $option, $value, false );

		return '' === $this->database_error();
	}

	/**
	 * @return string
	 */
	private function database_error() {
		global $wpdb;

		return (string) $wpdb->last_error;
	}

	/**
	 * A language cached for another key (key rotation, WEGLOT_API_KEY_PRIVATE, another project) is
	 * left out rather than served: its slugs belong to another project.
	 *
	 * @param string $fingerprint
	 * @param string[] $languages
	 * @param bool $bypass_cache
	 *
	 * @return array<string, SlugEntry>
	 */
	private function read_entries( $fingerprint, array $languages, $bypass_cache ) {
		$entries = array();

		foreach ( $languages as $language ) {
			$stored = $this->read_option( $this->language_option( $language ), $bypass_cache );
			if ( ! is_array( $stored ) || ! isset( $stored['key'], $stored['fetched_at'], $stored['maps'] ) || $fingerprint !== $stored['key'] ) {
				continue;
			}

			$maps = $this->decode_maps( $stored['maps'] );
			if ( null === $maps ) {
				continue;
			}

			$entries[ $language ] = array(
				'version'    => isset( $stored['version'] ) && is_string( $stored['version'] ) ? $stored['version'] : null,
				'fetched_at' => (int) $stored['fetched_at'],
				'purge'      => isset( $stored['purge'] ) ? (int) $stored['purge'] : 0,
				'slugs'      => $maps['slugs'],
				'redirects'  => $maps['redirects'],
			);
		}

		return $entries;
	}

	/**
	 * @param string $fingerprint
	 * @param string $language
	 * @param SlugEntry $entry
	 *
	 * @return bool
	 */
	private function write_entry( $fingerprint, $language, array $entry ) {
		return $this->write_option(
			$this->language_option( $language ),
			array(
				'key'        => $fingerprint,
				'version'    => $entry['version'],
				'fetched_at' => $entry['fetched_at'],
				'purge'      => $entry['purge'],
				'maps'       => $this->encode_maps( $entry['slugs'], $entry['redirects'] ),
			)
		);
	}

	/**
	 * Compressed: 54,000 slugs weigh about 3.8 MB serialized and 0.36 MB compressed. Stored as is
	 * when zlib is missing.
	 *
	 * @param array<string, string> $slugs
	 * @param array<string, string> $redirects
	 *
	 * @return string|array{slugs: array<string, string>, redirects: array<string, string>}
	 */
	private function encode_maps( array $slugs, array $redirects ) {
		$maps = array(
			'slugs'     => $slugs,
			'redirects' => $redirects,
		);

		if ( ! function_exists( 'gzcompress' ) ) {
			return $maps;
		}

		$json = wp_json_encode( $maps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			return $maps;
		}

		$compressed = gzcompress( $json );
		if ( false === $compressed ) {
			return $maps;
		}

		// base64: an option is a text column, raw compressed bytes would not survive its charset.
		return base64_encode( $compressed ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-safe storage of compressed data, not obfuscation.
	}

	/**
	 * @param mixed $maps
	 *
	 * @return array{slugs: array<string, string>, redirects: array<string, string>}|null Null when
	 *         unreadable (zlib gone since the write, corrupted data): the language is fetched again.
	 */
	private function decode_maps( $maps ) {
		if ( is_string( $maps ) ) {
			if ( ! function_exists( 'gzuncompress' ) ) {
				return null;
			}
			$compressed = base64_decode( $maps, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see encode_maps().
			$json       = false === $compressed ? false : @gzuncompress( $compressed ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- corrupted data only warns; handled as unreadable.
			$maps       = false === $json ? null : json_decode( $json, true );
		}

		if ( ! is_array( $maps ) || ! isset( $maps['slugs'], $maps['redirects'] ) || ! is_array( $maps['slugs'] ) || ! is_array( $maps['redirects'] ) ) {
			return null;
		}

		/** @var array{slugs: array<string, string>, redirects: array<string, string>} $maps */
		return $maps;
	}

	/**
	 * @param bool $bypass_cache
	 *
	 * @return array<string, SlugRetry> [language => until when it is not requested again, purge
	 *         counter when it failed]
	 */
	private function read_retry( $bypass_cache ) {
		$stored = $this->read_option( self::RETRY_OPTION, $bypass_cache );
		$retry  = array();

		if ( is_array( $stored ) ) {
			foreach ( $stored as $language => $wait ) {
				if ( is_array( $wait ) && isset( $wait['until'], $wait['purge'] ) ) {
					$retry[ (string) $language ] = array(
						'until' => (int) $wait['until'],
						'purge' => (int) $wait['purge'],
					);
				}
			}
		}

		return $retry;
	}

	/**
	 * Languages of the single option 6.5 wrote, for the given key.
	 *
	 * @param string $fingerprint
	 * @param string[]|null $languages Null for every language of the option.
	 * @param bool $bypass_cache
	 *
	 * @return array<string, SlugEntry>
	 */
	private function legacy_entries( $fingerprint, $languages, $bypass_cache ) {
		$legacy = $this->read_option( self::LEGACY_CACHE_OPTION, $bypass_cache );
		if ( ! is_array( $legacy ) || ! isset( $legacy['key'], $legacy['languages'] ) || $fingerprint !== $legacy['key'] || ! is_array( $legacy['languages'] ) ) {
			return array();
		}

		$entries = array();
		foreach ( $legacy['languages'] as $language => $entry ) {
			$language = (string) $language;
			if ( ( null !== $languages && ! in_array( $language, $languages, true ) )
				|| ! is_array( $entry ) || ! isset( $entry['fetched_at'], $entry['slugs'], $entry['redirects'] )
				|| ! is_array( $entry['slugs'] ) || ! is_array( $entry['redirects'] )
			) {
				continue;
			}
			$entries[ $language ] = array(
				'version'    => isset( $entry['version'] ) && is_string( $entry['version'] ) ? $entry['version'] : null,
				'fetched_at' => (int) $entry['fetched_at'],
				'purge'      => 0,
				'slugs'      => $entry['slugs'],
				'redirects'  => $entry['redirects'],
			);
		}

		return $entries;
	}

	/**
	 * 6.5 kept every language in one option; its languages are copied to their own options once.
	 * A language option already there is kept unless the 6.5 data is fresher, which happens after
	 * a downgrade to 6.5 followed by a new update. The 6.5 option is only deleted once every
	 * language is stored: it is the only copy of the slugs until then.
	 *
	 * @param string $fingerprint
	 *
	 * @return void
	 */
	private function migrate_legacy_cache( $fingerprint ) {
		if ( false === $this->read_option( self::LEGACY_CACHE_OPTION, true ) ) {
			return;
		}

		$stored = true;
		foreach ( $this->legacy_entries( $fingerprint, null, true ) as $language => $entry ) {
			$current = $this->read_entries( $fingerprint, array( $language ), true );
			if ( isset( $current[ $language ] ) && $current[ $language ]['fetched_at'] >= $entry['fetched_at'] ) {
				continue;
			}
			if ( ! $this->write_entry( $fingerprint, $language, $entry ) ) {
				$this->record_error( $language, 'Could not store the slugs' );
				$stored = false;
			}
		}

		if ( $stored ) {
			delete_option( self::LEGACY_CACHE_OPTION );
		}
	}

	/**
	 * @param array<string, SlugEntry> $entries
	 * @param array<string, SlugRetry> $retry
	 * @param string[] $languages
	 * @param string|null $version
	 * @param int $now
	 * @param int $purge Purge counter.
	 *
	 * @return string[]
	 */
	private function outdated_languages( array $entries, array $retry, array $languages, $version, $now, $purge ) {
		$outdated = array();

		foreach ( $languages as $language ) {
			if ( $this->is_stale( $entries, $retry, $language, $version, $now, $purge ) ) {
				$outdated[] = $language;
			}
		}

		return $outdated;
	}

	/**
	 * @param array<string, SlugEntry> $entries
	 * @param array<string, SlugRetry> $retry
	 * @param string $language
	 * @param string|null $version
	 * @param int $now
	 * @param int $purge Purge counter.
	 *
	 * @return bool
	 */
	private function is_stale( array $entries, array $retry, $language, $version, $now, $purge ) {
		// A failed language waits, unless a purge came after the failure.
		if ( isset( $retry[ $language ] ) && $retry[ $language ]['until'] > $now && $retry[ $language ]['purge'] >= $purge ) {
			return false;
		}

		if ( ! isset( $entries[ $language ] ) ) {
			return true;
		}

		$entry = $entries[ $language ];

		return $entry['version'] !== $version
			|| $now - $entry['fetched_at'] > self::MAX_AGE
			|| $entry['purge'] < $purge;
	}

	/**
	 * @param string $fingerprint
	 * @param array<string, SlugEntry> $entries
	 * @param array<string, SlugRetry> $retry
	 * @param string[] $languages
	 * @param string|null $version
	 * @param string $api_key
	 * @param int $now
	 * @param int $purge Purge counter.
	 *
	 * @return array<string, SlugEntry>
	 */
	private function refresh( $fingerprint, array $entries, array $retry, array $languages, $version, $api_key, $now, $purge ) {
		$wait = array(
			'until' => $now + self::RETRY_DELAY,
			'purge' => $purge,
		);

		$api_domain = Helper_API::get_api_domain( $api_key );

		// get_api_domain() falls back on the dashboard host when the API host is unknown: there is
		// no slug route there. Every language waits before the next attempt, or each page view
		// would ask get_api_domain() again.
		if ( in_array( $api_domain, array( Helper_API::DASHBOARD_BASE_V2, Helper_API::DASHBOARD_BASE_V2_STAGING ), true ) ) {
			$this->record_error( '*', 'API host unknown' );
			foreach ( $languages as $language ) {
				$retry[ $language ] = $wait;
			}
			$this->write_retry( $retry );
			return $entries;
		}

		$started = $this->now();
		// Capped at the budget: above it, the first page would already count as shortened and every
		// failure would pass for an exhausted budget, retried on every page view.
		$timeout = min( (float) apply_filters( 'custom_http_request_timeout', 3 ), (float) self::FETCH_BUDGET );

		foreach ( $languages as $language ) {
			$progress = $this->read_progress( $fingerprint, $language, $version, $now, $purge );
			$outcome  = $this->crawl( $progress, $api_domain, $api_key, $language, $started, $timeout );
			$progress = $outcome['progress'];

			if ( 'done' === $outcome['status'] ) {
				$entry = array(
					'version'    => $progress['version'],
					'fetched_at' => $progress['started_at'],
					'purge'      => $progress['purge'],
					'slugs'      => $progress['slugs'],
					'redirects'  => $progress['redirects'],
				);
				if ( $this->write_entry( $fingerprint, $language, $entry ) ) {
					delete_option( $this->progress_option( $language ) );
					$entries[ $language ] = $entry;
					unset( $retry[ $language ] );
				} else {
					// The pages read are kept: if the progress fits, the next attempt only rereads
					// the last page.
					$this->record_error( $language, 'Could not store the slugs' );
					$retry[ $language ] = $wait;
				}
				continue;
			}

			if ( 'drop' === $outcome['status'] ) {
				delete_option( $this->progress_option( $language ) );
			} elseif ( ! $this->write_progress( $fingerprint, $language, $progress ) ) {
				// The progress already stored belongs to the same crawl: resumed from there.
				$this->record_error( $language, 'Could not store the slugs' );
				$retry[ $language ] = $wait;
				continue;
			}

			if ( 'paused' === $outcome['status'] ) {
				// The budget is spent: the next request resumes this language and does the others.
				break;
			}

			$retry[ $language ] = $wait;
		}

		$this->write_retry( $retry );

		return $entries;
	}

	/**
	 * Fetch the pages of one language until the last one, a failure, or the end of the budget.
	 *
	 * @param SlugProgress $progress
	 * @param string $api_domain
	 * @param string $api_key
	 * @param string $language
	 * @param float $started Start of the request's budget.
	 * @param float $timeout
	 *
	 * @return array{status: 'done'|'paused'|'keep'|'drop', progress: SlugProgress} keep: failed, the
	 *         pages read stay valid; drop: failed, start over next time.
	 */
	private function crawl( array $progress, $api_domain, $api_key, $language, $started, $timeout ) {
		while ( true ) {
			$remaining = self::FETCH_BUDGET - ( $this->now() - $started );
			if ( $remaining < self::MIN_PAGE_TIME ) {
				return array(
					'status'   => 'paused',
					'progress' => $progress,
				);
			}

			if ( $progress['next_page'] > self::MAX_PAGES ) {
				$this->record_error( $language, 'Too many pages' );
				return array(
					'status'   => 'drop',
					'progress' => $progress,
				);
			}

			$page_timeout = min( $timeout, $remaining );
			$page         = $this->fetch_page( $api_domain, $api_key, $language, $progress['version'], $progress['next_page'], $page_timeout, $page_timeout < $timeout );

			if ( is_string( $page ) ) {
				return array(
					'status'   => $page,
					'progress' => $progress,
				);
			}

			// Key by key, later pages win (the API's contract). Not array_merge(): it renumbers
			// numeric keys, and PHP turns a '2024' slug into one.
			foreach ( $page['slugs'] as $from => $to ) {
				$progress['slugs'][ $from ] = $to;
			}
			foreach ( $page['redirects'] as $from => $to ) {
				$progress['redirects'][ $from ] = $to;
			}

			if ( null === $page['next_page'] ) {
				return array(
					'status'   => 'done',
					'progress' => $progress,
				);
			}

			$progress['next_page'] = $page['next_page'];
		}
	}

	/**
	 * A crawl in progress is resumed even when the slug version changed since it started: it is
	 * stored with its own version, so it is served then refreshed, instead of restarting on every
	 * bump and never finishing on a project whose slugs keep changing.
	 *
	 * @param string $fingerprint
	 * @param string $language
	 * @param string|null $version Version a new crawl starts with.
	 * @param int $now
	 * @param int $purge Purge counter a new crawl starts with.
	 *
	 * @return SlugProgress
	 */
	private function read_progress( $fingerprint, $language, $version, $now, $purge ) {
		$stored = $this->read_option( $this->progress_option( $language ), true );

		if ( is_array( $stored ) && isset( $stored['key'], $stored['started_at'], $stored['next_page'], $stored['maps'] )
			&& $fingerprint === $stored['key']
			&& $now - (int) $stored['started_at'] <= self::MAX_AGE
			&& (int) $stored['next_page'] > 1
		) {
			$maps = $this->decode_maps( $stored['maps'] );
			if ( null !== $maps ) {
				return array(
					'version'    => isset( $stored['version'] ) && is_string( $stored['version'] ) ? $stored['version'] : null,
					'started_at' => (int) $stored['started_at'],
					'purge'      => isset( $stored['purge'] ) ? (int) $stored['purge'] : 0,
					'next_page'  => (int) $stored['next_page'],
					'slugs'      => $maps['slugs'],
					'redirects'  => $maps['redirects'],
				);
			}
		}

		return array(
			'version'    => $version,
			'started_at' => $now,
			'purge'      => $purge,
			'next_page'  => 1,
			'slugs'      => array(),
			'redirects'  => array(),
		);
	}

	/**
	 * @param string $fingerprint
	 * @param string $language
	 * @param SlugProgress $progress
	 *
	 * @return bool
	 */
	private function write_progress( $fingerprint, $language, array $progress ) {
		if ( 1 === $progress['next_page'] ) {
			// Nothing read yet: nothing to resume.
			delete_option( $this->progress_option( $language ) );
			return true;
		}

		return $this->write_option(
			$this->progress_option( $language ),
			array(
				'key'        => $fingerprint,
				'version'    => $progress['version'],
				'started_at' => $progress['started_at'],
				'purge'      => $progress['purge'],
				'next_page'  => $progress['next_page'],
				'maps'       => $this->encode_maps( $progress['slugs'], $progress['redirects'] ),
			)
		);
	}

	/**
	 * @param array<string, SlugRetry> $retry
	 *
	 * @return void
	 */
	private function write_retry( array $retry ) {
		$now = time();
		foreach ( $retry as $language => $wait ) {
			if ( $wait['until'] <= $now ) {
				unset( $retry[ $language ] );
			}
		}

		if ( array() === $retry ) {
			delete_option( self::RETRY_OPTION );
			return;
		}

		update_option( self::RETRY_OPTION, $retry, false );
	}

	/**
	 * @param string $api_domain
	 * @param string $api_key
	 * @param string $language Internal code of the language.
	 * @param string|null $version
	 * @param int $page
	 * @param float $timeout
	 * @param bool $timeout_shortened The timeout was cut to fit the budget: a transport error then
	 *                                means the budget ran out, not that the API failed.
	 *
	 * @return SlugPage|'paused'|'keep'|'drop'
	 */
	private function fetch_page( $api_domain, $api_key, $language, $version, $page, $timeout, $timeout_shortened ) {
		$query = array( 'language' => rawurlencode( $language ) );
		// Optional for the API: it lets an edge cache key the answer on the slug version. The
		// MAX_AGE and mark_stale() refreshes send the same v, so that cache must be invalidated
		// whenever the API changes a slug or a redirect without bumping the version.
		if ( null !== $version ) {
			$query['v'] = rawurlencode( $version );
		}
		// Always sent, page 1 included: without them the API returns the whole language at once.
		$query['page']     = $page;
		$query['per_page'] = self::PER_PAGE;

		$response = wp_remote_get( // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- a few calls per language and per day at most, the result is cached in an option.
			add_query_arg( $query, $api_domain . '/' . self::ROUTE ),
			array(
				'timeout' => $timeout,
				'headers' => array( 'Authorization' => 'Key ' . $api_key ),
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( $timeout_shortened ) {
				return 'paused';
			}
			$this->record_error( $language, $response->get_error_message() );
			return 'keep';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || ! is_array( $body ) ) {
			$this->record_error( $language, sprintf( 'HTTP %s', $status ) );
			// 5xx and 429 are temporary; another 4xx means this request will never be accepted
			// (invalid page, key refused).
			return ( 200 === $status || 429 === $status || $status >= 500 ) ? 'keep' : 'drop';
		}

		// Absent: an API without pagination answered the whole language.
		$next_page = array_key_exists( 'next_page', $body ) ? $body['next_page'] : null;
		if ( null !== $next_page && $page + 1 !== $next_page ) {
			$this->record_error( $language, 'Unexpected next_page' );
			return 'drop';
		}

		return array(
			'slugs'     => $this->sanitize_map( isset( $body['slugs'] ) ? $body['slugs'] : array() ),
			'redirects' => $this->sanitize_map( isset( $body['redirects'] ) ? $body['redirects'] : array() ),
			'next_page' => $next_page,
		);
	}

	/**
	 * Time source of the fetch budget; tests override it.
	 *
	 * @return float
	 */
	protected function now() {
		return microtime( true );
	}

	/**
	 * Keep string => string pairs that can stand for one path segment.
	 *
	 * @param mixed $map
	 *
	 * @return array<string, string>
	 */
	private function sanitize_map( $map ) {
		if ( ! is_array( $map ) ) {
			return array();
		}

		$clean = array();
		foreach ( $map as $from => $to ) {
			$from = (string) $from;
			if ( ! is_string( $to ) || '' === $from || '' === $to || $from === $to || false !== strpos( $from . $to, '/' ) ) {
				continue;
			}
			$clean[ $from ] = $to;
		}

		return $clean;
	}

	/**
	 * Original => translated becomes translated => original. A translated slug shared by two pages,
	 * or equal to the original slug of another page, cannot be resolved: it is left out.
	 *
	 * @param array<string, string> $slugs [original slug => translated slug]
	 *
	 * @return array<string, string>
	 */
	private function reverse_slugs( array $slugs ) {
		$counts   = array_count_values( $slugs );
		$reversed = array();

		foreach ( $slugs as $original => $translated ) {
			if ( $counts[ $translated ] > 1 || isset( $slugs[ $translated ] ) ) {
				continue;
			}
			$reversed[ $translated ] = (string) $original;
		}

		return $reversed;
	}

	/**
	 * @param array<string, mixed> $options
	 *
	 * @return string|null
	 */
	private function read_version( array $options ) {
		// Weglot 2 names the field in the plural (versions.slugTranslations); the singular
		// versions.slugTranslation belongs to the Weglot 1 CDN.
		if ( ! isset( $options['versions'] ) || ! is_array( $options['versions'] ) || ! isset( $options['versions']['slugTranslations'] ) ) {
			return null;
		}

		$version = $options['versions']['slugTranslations'];

		return is_int( $version ) || is_string( $version ) ? (string) $version : null;
	}

	/**
	 * Same pattern as WP_Upgrader::create_lock(), not loaded on the front: add_option() would not
	 * do, it runs an INSERT ... ON DUPLICATE KEY UPDATE that two requests can both win.
	 *
	 * @return bool
	 */
	private function acquire_lock() {
		global $wpdb;

		$now = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock, the options API has no insert-if-absent.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `$wpdb->options` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )", self::LOCK_OPTION, (string) $now ) );

		if ( $inserted ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past the options cache, which does not know about the INSERT above.
		$locked_at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `$wpdb->options` WHERE option_name = %s", self::LOCK_OPTION ) );

		if ( $locked_at > $now - self::LOCK_TIMEOUT ) {
			return false;
		}

		// Abandoned lock: dropped, then taken with the same atomic INSERT, so two requests that both
		// saw it expired cannot both win.
		delete_option( self::LOCK_OPTION );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		return (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `$wpdb->options` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' )", self::LOCK_OPTION, (string) $now ) );
	}

	/**
	 * @param string $language
	 * @param string $error
	 *
	 * @return void
	 */
	private function record_error( $language, $error ) {
		update_option(
			self::LAST_ERROR_OPTION,
			array(
				'language' => $language,
				'error'    => $error,
				'time'     => time(),
			),
			false
		);
	}
}
