<?php
/*
* Plugin Name: Weglot Translate
* Plugin URI: https://www.weglot.com/integrations/wordpress-translation-plugin
* Description: Translate your website into multiple languages in minutes without doing any coding. Fully SEO compatible.
* Author: Weglot Translate team
* Author URI: https://www.weglot.com/
* Text Domain: weglot
* Domain Path: /languages/
* WC requires at least: 4.0
* WC tested up to: 11.3
* Version: 6.5.3
* License: GPLv2 or later
* License URI: https://www.gnu.org/licenses/gpl-2.0.html
*/

/**
 * This file need to be compatible with PHP 5.3
 * Example : Don't use short syntax for array()
 */

use WeglotWP\Third\Wprocket\Wprocket_Active;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEGLOT_NAME', 'Weglot' );
define( 'WEGLOT_SLUG', 'weglot-translate' );
define( 'WEGLOT_OPTION_GROUP', 'group-weglot-translate' );
define( 'WEGLOT_VERSION', '6.5.3' );
define( 'WEGLOT_PHP_MIN', '7.4' );
define( 'WEGLOT_BNAME', plugin_basename( __FILE__ ) );
define( 'WEGLOT_DIR', __DIR__ );
define( 'WEGLOT_DIR_LANGUAGES', WEGLOT_DIR . '/languages' );
define( 'WEGLOT_DIR_DIST', WEGLOT_DIR . '/dist' );

define( 'WEGLOT_DIRURL', plugin_dir_url( __FILE__ ) );
define( 'WEGLOT_URL_DIST', WEGLOT_DIRURL . 'dist' );
define( 'WEGLOT_LATEST_VERSION', '6.5.2' );
define( 'WEGLOT_DEBUG', false );
define( 'WEGLOT_DEV', false );

define( 'WEGLOT_TEMPLATES', WEGLOT_DIR . '/templates' );
define( 'WEGLOT_TEMPLATES_ADMIN', WEGLOT_TEMPLATES . '/admin' );
define( 'WEGLOT_TEMPLATES_ADMIN_NOTICES', WEGLOT_TEMPLATES_ADMIN . '/notices' );
define( 'WEGLOT_TEMPLATES_ADMIN_PAGES', WEGLOT_TEMPLATES_ADMIN . '/pages' );
/* Start editing Weglot X WooCommerce */
define('WEGLOT_WOOCOMMERCE', false);
/* Stop editing Weglot X WooCommerce */

if ( ! function_exists( 'is_plugin_active' ) ) {
	include_once ABSPATH . 'wp-admin/includes/plugin.php';
}


// Compatibility Yoast premium Redirection
$dir_yoast = plugin_dir_path( __DIR__ ) . 'wordpress-seo';
$dir_yoast_premium = plugin_dir_path( __DIR__ ) . 'wordpress-seo-premium';
if ( file_exists( $dir_yoast_premium . '/wp-seo-premium.php' ) ) {

	if ( ! weglot_is_compatible() ) {
		return;
	}

	$yoast_plugin_data        = get_plugin_data( $dir_yoast_premium . '/wp-seo-premium.php', true, false );
	$dir_yoast_premium_inside = $dir_yoast_premium . '/';
	$dir_yoast_inside = $dir_yoast . '/';
	// Override yoast redirect
	if (
		! is_admin() &&
		version_compare( $yoast_plugin_data['Version'], '7.1.0', '>=' ) &&
		is_plugin_active( 'wordpress-seo-premium/wp-seo-premium.php' ) &&
		file_exists( $dir_yoast_premium_inside ) &&
		file_exists( $dir_yoast_premium_inside . 'src/initializers/redirect-handler.php' ) &&
		file_exists( $dir_yoast_premium_inside . 'classes/redirect/redirect-util.php' )
	) {
		require_once __DIR__ . '/weglot-autoload.php';
		require_once __DIR__ . '/vendor/autoload.php';
		require_once __DIR__ . '/bootstrap.php';
		require_once __DIR__ . '/weglot-functions.php';
		include_once __DIR__ . '/src/third/yoast/redirect-premium.php';
	}
}

gtranslate_is_active();
polylang_is_active();
translatepress_is_active();
wpml_is_active();

/**
 * Check compatibility this Weglot with WordPress config.
 * @return bool
 */
function weglot_is_compatible() {
	if ( version_compare( PHP_VERSION, WEGLOT_PHP_MIN ) < 0 ) {
		add_action( 'admin_notices', 'weglot_php_min_compatibility' );
		return false;
	}

	if ( weglot_should_skip_init() ) {
		return false;
	}

	return true;
}

/**
 *
 * @return array{
 *   pages: string[],
 *   screens: string[],
 *   callbacks: callable[]
 * }
 */
function weglot_skip_contexts() {
	$contexts = [
		'pages'     => [
			'integration-cds',
		],
		'screens'   => [
		],
		'callbacks' => [
		],
	];

	return apply_filters( 'weglot/skip_contexts', $contexts );
}

/**
 * @return bool
 */
function weglot_should_skip_init() {
	if ( ! is_admin() ) {
		return false;
	}

	$contexts = weglot_skip_contexts();

	$page = '';
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only admin page routing, no state change.
	if ( isset( $_GET['page'] ) ) {
		$page = sanitize_key( wp_unslash( $_GET['page'] ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $page && in_array( $page, $contexts['pages'], true ) ) {
		return true;
	}

	if ( function_exists('get_current_screen') ) {
		$screen = get_current_screen();
		if ( $screen && ! empty( $contexts['screens'] ) && in_array( $screen->id, $contexts['screens'], true ) ) {
			return true;
		}
	}

	foreach ( (array) $contexts['callbacks'] as $cb ) {
		if ( is_callable( $cb ) && (bool) call_user_func( $cb ) === true ) {
			return true;
		}
	}

	return false;
}

/**
 * Check if GTranslate is active.
 * @return void
 */
function gtranslate_is_active() {
	// Check gtranslate is active.
	if ( is_plugin_active( 'gtranslate/gtranslate.php' ) ) {
		remove_action( 'admin_notices', 'gt_admin_notices');
		add_action( 'admin_notices', 'weglot_gtranslate_activate', PHP_INT_MAX );
	}
}

/**
 * Check if Polylang is active.
 * @return void
 */
function polylang_is_active() {
	// Check polylang is active.
	if ( is_plugin_active( 'polylang/polylang.php' ) ) {
		add_action( 'admin_notices', 'weglot_polylang_activate' );
	}
}

/**
 * Check if TranslatePress is active.
 * @return void
 */
function translatepress_is_active() {
	// Check TranslatePress is active.
	if ( is_plugin_active( 'translatepress-multilingual/index.php' ) ) {
		add_action( 'admin_notices', 'weglot_translatepress_activate' );
	}
}

/**
 * Check if TranslatePress is active.
 * @return void
 */
function wpml_is_active() {
	// Check WPML is active.
	if ( is_plugin_active( 'sitepress-multilingual-cms/sitepress.php' ) ) {
		add_action( 'admin_notices', 'weglot_wpml_activate' );
	}
}

/**
 * Admin notices if GTranslate is install and activate
 *
 * @return void
 */
function weglot_gtranslate_activate() {
	if ( ! file_exists( WEGLOT_TEMPLATES_ADMIN_NOTICES . '/gtranslate-activate.php' ) ) {
		return;
	}

	include_once WEGLOT_TEMPLATES_ADMIN_NOTICES . '/gtranslate-activate.php';
}

/**
 * Admin notices if Polylang is install and activate
 *
 * @return void
 */
function weglot_polylang_activate() {
	if ( ! file_exists( WEGLOT_TEMPLATES_ADMIN_NOTICES . '/polylang-activate.php' ) ) {
		return;
	}

	include_once WEGLOT_TEMPLATES_ADMIN_NOTICES . '/polylang-activate.php';
}

/** Admin notices if TranslatePress is install and activate
 *
 * @return void
 */
function weglot_translatepress_activate() {
	if ( ! file_exists( WEGLOT_TEMPLATES_ADMIN_NOTICES . '/translatepress-activate.php' ) ) {
		return;
	}

	include_once WEGLOT_TEMPLATES_ADMIN_NOTICES . '/translatepress-activate.php';
}


/** Admin notices if WPML is install and activate
 *
 * @return void
 */
function weglot_wpml_activate() {
	if ( ! file_exists( WEGLOT_TEMPLATES_ADMIN_NOTICES . '/wpml-activate.php' ) ) {
		return;
	}

	include_once WEGLOT_TEMPLATES_ADMIN_NOTICES . '/wpml-activate.php';
}

/**
 * Admin notices if weglot not compatible
 *
 * @return void
 */
function weglot_php_min_compatibility() {
	if ( ! file_exists( WEGLOT_TEMPLATES_ADMIN_NOTICES . '/php-min.php' ) ) {
		return;
	}

	include_once WEGLOT_TEMPLATES_ADMIN_NOTICES . '/php-min.php';
}

/**
 * Activate Weglot.
 * @return void
 * @throws Exception
 * @since 2.0
 */
function weglot_plugin_activate() {
	if ( ! weglot_is_compatible() ) {
		// Deactivate the plugin.
		deactivate_plugins( plugin_basename( __FILE__ ) );

		// Die with an error message.
		wp_die(
			sprintf(
			/* translators: 1: Required PHP version, 2: Current PHP version */
				esc_html__( 'Weglot could not be activated because it requires PHP version %1$s or higher. Your current version is %2$s.', 'weglot' ),
				esc_html( WEGLOT_PHP_MIN ),
				esc_html( PHP_VERSION )
			),
			esc_html__( 'Plugin Activation Error', 'weglot' ),
			array(
				'back_link' => true,
			)
		);
	}


	require_once __DIR__ . '/weglot-autoload.php';
	require_once __DIR__ . '/vendor/autoload.php';
	require_once __DIR__ . '/weglot-compatibility.php';
	require_once __DIR__ . '/weglot-functions.php';
	require_once __DIR__ . '/bootstrap.php';

	Context_Weglot::weglot_get_context()->activate_plugin();

	set_transient( 'weglot_activation_redirect', true, 30 );

	$dir_wp_rocket = plugin_dir_path( __DIR__ ) . 'wp-rocket';
	if ( file_exists( $dir_wp_rocket . '/wp-rocket.php' ) ) {
		if(  weglot_get_service( Wprocket_Active::class )->is_active()) {

			add_filter( 'rocket_htaccess_mod_rewrite', '__return_false' );
			add_filter( 'rocket_cache_mandatory_cookies', 'weglot_mandatory_cookie' );
			flush_wp_rocket();
		}
	}
}

/**
 * Deactivate Weglot.
 * @return void
 * @throws Exception
 * @since 2.0
 */
function weglot_plugin_deactivate() {
	require_once __DIR__ . '/weglot-autoload.php';
	require_once __DIR__ . '/vendor/autoload.php';
	require_once __DIR__ . '/weglot-compatibility.php';
	require_once __DIR__ . '/weglot-functions.php';
	require_once __DIR__ . '/bootstrap.php';

	Context_Weglot::weglot_get_context()->deactivate_plugin();

	delete_option( \WeglotWP\Services\Version_Service_Weglot::API_VERSION_OPTION_NAME );
	delete_option( sprintf( '%s-%s', WEGLOT_SLUG, 'api_domain' ) );

	$dir_wp_rocket = plugin_dir_path( __DIR__ ) . 'wp-rocket';
	if ( file_exists( $dir_wp_rocket . '/wp-rocket.php' ) ) {
		if(  weglot_get_service( Wprocket_Active::class )->is_active()) {
			remove_filter( 'rocket_htaccess_mod_rewrite', '__return_true' );
			remove_filter( 'rocket_cache_mandatory_cookies', 'weglot_mandatory_cookie' );
			flush_wp_rocket();
		}
	}
}

/**
 * Uninstall Weglot.
 * @return void
 * @since 2.0
 */
function weglot_plugin_uninstall() {
	delete_option( WEGLOT_SLUG );
}

/**
 * Rollback v2 => v1
 *
 * @return void
 */
function weglot_rollback() {
	if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'weglot_rollback' ) ) {
		wp_nonce_ays( '' );
	}

	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

	$plugin  = 'weglot';
	// translators: %s is the plugin name.
	$title   = sprintf( __( '%s Update Rollback', 'weglot' ), WEGLOT_NAME );
	$nonce   = 'upgrade-plugin_' . $plugin;
	$url     = 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin );
	$version = WEGLOT_LATEST_VERSION;

	$upgrader_skin = new Plugin_Upgrader_Skin( compact( 'title', 'nonce', 'url', 'plugin', 'version' ) );

	$rollback = new \WeglotWP\Helpers\Helper_Rollback_Weglot( $upgrader_skin );
	$rollback->rollback( $version );
}

/**
 * Load Weglot.
 * @return void
 * @since 2.0
 */
function weglot_plugin_loaded() {
	require_once __DIR__ . '/weglot-autoload.php';
	require_once __DIR__ . '/weglot-compatibility.php';

	add_action( 'admin_post_weglot_rollback', 'weglot_rollback' );

	if ( weglot_is_compatible() ) {
		require_once __DIR__ . '/vendor/autoload.php';
		require_once __DIR__ . '/bootstrap.php';
		require_once __DIR__ . '/weglot-functions.php';

		weglot_init();
	}
}

register_activation_hook( __FILE__, 'weglot_plugin_activate' );
register_deactivation_hook( __FILE__, 'weglot_plugin_deactivate' );
register_uninstall_hook( __FILE__, 'weglot_plugin_uninstall' );

// Change priority to 7 if amp present
$priority = 10;
$dir_amp = plugin_dir_path( __DIR__ ) . 'amp';
if ( file_exists( $dir_amp . '/amp.php' ) ) {
	$priority = 7;
}
add_action( 'plugins_loaded', 'weglot_plugin_loaded' , $priority);


// Add registration hooks if WP Rocket present
$dir_wp_rocket = plugin_dir_path( __DIR__ ) . 'wp-rocket';
if ( file_exists( $dir_wp_rocket . '/wp-rocket.php' ) ) {
	include_once __DIR__ . '/src/third/wprocket/wp-rocket-weglot.php';
}

// Ensure WooCommerce is active before adding compatibility and add compatibility with HPOS WooCommerce
if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) {
	add_action( 'before_woocommerce_init', function() {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	} );
}

/**
 * Redirect to settings page after activation.
 * @return void
 * @since 5.2
 */
function weglot_activation_redirect() {
	// Vérifier si le transient existe
	if ( ! get_transient( 'weglot_activation_redirect' ) ) {
		return;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- activation redirect flow, no form processing; guarded by a one-time transient.
	delete_transient( 'weglot_activation_redirect' );
	if ( isset( $_GET['activate-multi'] ) ) {
		return;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	wp_safe_redirect( admin_url( 'admin.php?page=weglot-settings' ) );
	exit;
}
add_action( 'admin_init', 'weglot_activation_redirect' );
