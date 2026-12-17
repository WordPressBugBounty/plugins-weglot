<?php // phpcs:ignore

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WeglotWP\Bootstrap_Weglot;


/**
 * Only use for get one context
 *
 * @since 2.0
 */
abstract class Context_Weglot {

	/**
	 * @static
	 * @since 2.0
	 * @var Bootstrap_Weglot|null
	 */
	protected static $context;

	/**
	 * Create context if not exist
	 *
	 * @static
	 * @return Bootstrap_Weglot
	 * @since 2.0
	 */
	public static function weglot_get_context() {
		if ( null !== self::$context ) {
			return self::$context;
		}

		self::$context = new Bootstrap_Weglot();

		// If PHP > 5.6, it will be possible to autoload the classes without listing them.
		$services = array(
			'\WeglotWP\Services\Button_Service_Weglot',
			'\WeglotWP\Services\Request_Url_Service_Weglot',
			'\WeglotWP\Services\Option_Service_Weglot',
			'\WeglotWP\Services\Redirect_Service_Weglot',
			'\WeglotWP\Services\Language_Service_Weglot',
			'\WeglotWP\Services\Replace_Url_Service_Weglot',
			'\WeglotWP\Services\Multisite_Service_Weglot',
			'\WeglotWP\Services\Replace_Link_Service_Weglot',
			'\WeglotWP\Services\Parser_Service_Weglot',
			'\WeglotWP\Services\User_Api_Service_Weglot',
			'\WeglotWP\Services\Dom_Checkers_Service_Weglot',
			'\WeglotWP\Services\Regex_Checkers_Service_Weglot',
			'\WeglotWP\Services\Generate_Switcher_Service_Weglot',
			'\WeglotWP\Services\Email_Translate_Service_Weglot',
			'\WeglotWP\Services\Pdf_Translate_Service_Weglot',
			'\WeglotWP\Services\Translate_Service_Weglot',
			'\WeglotWP\Services\Private_Language_Service_Weglot',
			'\WeglotWP\Services\Href_Lang_Service_Weglot',
			'\WeglotWP\Services\Noindex_Service_Weglot',
			'\WeglotWP\Services\Feature_Flags_Service_Weglot',
			'\WeglotWP\Services\Menu_Options_Service_Weglot',
			'\WeglotWP\Services\Version_Service_Weglot',
			'\WeglotWP\Services\Webhook_Service_Weglot',
			'\WeglotWP\Services\Slug_Translation_V2_Service_Weglot',
			'\WeglotWP\Services\Project_Connection_Service_Weglot',
			'\WeglotWP\Services\Project_Invitation_Service_Weglot',
			'\WeglotWP\Services\Project_Rules_Service_Weglot',
			'\WeglotWP\Services\Switcher_Template_Service_Weglot',

			'\WeglotWP\Third\Amp\Amp_Service_Weglot',
			'\WeglotWP\Third\Calderaforms\Caldera_Active',
			'\WeglotWP\Third\Edd\Edd_Active',
			'\WeglotWP\Third\Gravityforms\Gf_Active',
			'\WeglotWP\Third\Fibosearch\Fibosearch_Active',
			'\WeglotWP\Third\Divi\Divi_Active',
			'\WeglotWP\Third\Doofinder\Doofinder_Active',
			'\WeglotWP\Third\NinjaForms\Ninja_Active',
			'\WeglotWP\Third\Woocommerce\Wc_Active',
			'\WeglotWP\Third\Woocommercepdf\Wcpdf_Active',
			'\WeglotWP\Third\WPForms\Wpforms_Active',
			'\WeglotWP\Third\UnderConstructionPage\Ucp_Active',
			'\WeglotWP\Third\Maintenance\Maintenance_Active',
			'\WeglotWP\Third\MinimalComingSoon\Minimal_Coming_Soon_Active',
			'\WeglotWP\Third\TheEventsCalendar\Theeventscalendar_Active',
			'\WeglotWP\Third\MailOptin\Mailoptin_Active',
			'\WeglotWP\Third\ContactForm7\Contactform7_Active',
			'\WeglotWP\Third\Formstack\Formstack_Active',
			'\WeglotWP\Third\WpOptimize\Wp_Optimize_Active',
			'\WeglotWP\Third\CacheEnabler\Cache_Enabler_Active',
			'\WeglotWP\Third\Wprocket\Wprocket_Active',
			'\WeglotWP\Third\Wprentals\Wprentals_Active',
			'\WeglotWP\Third\Stackable\Stackable_Active',
			'\WeglotWP\Third\Iubenda\Iubenda_Active',
		);

		self::$context->set_services( $services );

		// If PHP > 5.6, it will be possible to autoload the classes without listing them.
		$actions = array(
			'\WeglotWP\Actions\Email_Translate_Weglot',
			'\WeglotWP\Actions\Register_Widget_Weglot',
			'\WeglotWP\Actions\Admin\Pages_Weglot',
			'\WeglotWP\Actions\Admin\Plugin_Links_Weglot',
			'\WeglotWP\Actions\Admin\Options_Weglot',
			'\WeglotWP\Actions\Admin\Admin_Enqueue_Weglot',
			'\WeglotWP\Actions\Admin\Deactivation_Feedback_Weglot',
			'\WeglotWP\Actions\Admin\Customize_Menu_Weglot',
			'\WeglotWP\Actions\Admin\Permalink_Weglot',
			'\WeglotWP\Actions\Admin\Metabox_Url_Translate_Weglot',
			'\WeglotWP\Actions\Admin\Metabox_Visual_Editor_Weglot',
			'\WeglotWP\Actions\Front\Translate_Page_Weglot',
			'\WeglotWP\Actions\Front\Front_Enqueue_Weglot',
			'\WeglotWP\Actions\Front\Shortcode_Weglot',
			'\WeglotWP\Actions\Front\Redirect_Log_User_Weglot',
			'\WeglotWP\Actions\Migration_Weglot',
			'\WeglotWP\Actions\Abilities_Weglot',
			'\WeglotWP\Actions\Front\Front_Menu_Weglot',
			'\WeglotWP\Actions\Front\Search_Weglot',
			'\WeglotWP\Actions\Front\Redirect_Comment',
			'\WeglotWP\Actions\Front\Redirect_Wp_Weglot',
			'\WeglotWP\Actions\Admin\Ajax_User_Info',
			'\WeglotWP\Actions\Admin\Ajax_Projects_Settings',
			'\WeglotWP\Actions\Admin\Webhook_Action_Weglot',
			'\WeglotWP\Actions\Rest\Cache_Purge_Rest_Weglot',

			'\WeglotWP\Third\Amp\Amp_Enqueue_Weglot',
			'\WeglotWP\Third\Calderaforms\Caldera_I18n_Inline',
			'\WeglotWP\Third\Edd\Edd_Filter_Urls',
			'\WeglotWP\Third\Gravityforms\GF_Filter_Urls',
			'\WeglotWP\Third\Fibosearch\Fibosearch_Service',
			'\WeglotWP\Third\Divi\Divi_Multi_View_Weglot',
			'\WeglotWP\Third\Doofinder\Doofinder_Service',
			'\WeglotWP\Third\Woocommerce\WC_Filter_Urls_Weglot',
			'\WeglotWP\Third\Woocommerce\WC_Cart_Reload_Weglot',
			'\WeglotWP\Third\Woocommerce\WC_Mail_Weglot',
			'\WeglotWP\Third\Woocommerce\WC_Mail_Weglot',
			'\WeglotWP\Third\Woocommercepdf\WCPDF_Weglot',
			'\WeglotWP\Third\UnderConstructionPage\Ucp_Tracking',
			'\WeglotWP\Third\Maintenance\Maintenance_Tracking',
			'\WeglotWP\Third\MinimalComingSoon\Minimal_Coming_Soon_Tracking',
			'\WeglotWP\Third\Woocommerce\Wc_Tracking_Weglot',
			'\WeglotWP\Third\TheEventsCalendar\Theeventscalendar_Words',
			'\WeglotWP\Third\Contactform7\Contactform7_Json_Keys',
			'\WeglotWP\Third\Formstack\Formstack_Weglot',
			'\WeglotWP\Third\WpOptimize\Wp_Optimize_Cache',
			'\WeglotWP\Third\CacheEnabler\Cache_Enabler_Cache',
			'\WeglotWP\Third\Wprocket\Wprocket_Cache',
			'\WeglotWP\Third\Wprentals\Wprentals_translate_calendar',
			'\WeglotWP\Third\Stackable\Stackable_Translate',
			'\WeglotWP\Services\Version_Service_Weglot',
		);

		self::$context->set_actions( $actions );

		return self::$context;
	}
}


/**
 * Load the wordpress.org language pack, then the translations bundled in languages/.
 *
 * The first file loaded for a domain wins and later ones only fill its gaps, so the pack stays
 * authoritative while the bundle covers strings it lacks (new, waiting for validation, or no pack
 * built yet). load_plugin_textdomain() cannot do this: it ignores the bundle once a pack exists.
 *
 * @param string|null $locale Locale passed by change_locale; the current locale when empty (init passes '').
 * @return void
 * @since 6.5
 */
function weglot_load_textdomain( $locale = null ) {
	$locale = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
	/** This filter is documented in wp-includes/l10n.php */
	$locale = apply_filters( 'plugin_locale', $locale, 'weglot' );

	// Reloadable, so that just-in-time loading still works after a locale switch.
	unload_textdomain( 'weglot', true );
	load_textdomain( 'weglot', WP_LANG_DIR . '/plugins/weglot-' . $locale . '.mo', $locale );
	load_textdomain( 'weglot', WEGLOT_DIR_LANGUAGES . '/weglot-' . $locale . '.mo', $locale );
}

/**
 * Init plugin
 * @return void
 * @version 2.0.1
 * @since 2.0
 */
function weglot_init() {
	// add filter to prevent load weglot if not needed.
	$cancel_init = apply_filters( 'weglot_cancel_init', false );

	if ( $cancel_init ) {
		return;
	}

	/**
	 * WP Engine: prevent Weglot translation layer on cache purge REST endpoint
	 * (Avoid 502 on /wp-json/wpe/cache-plugin/v1/clear_all_caches)
	 */
	add_filter( 'weglot_active_translation', function( $active ) {
		if (
			isset( $_SERVER['REQUEST_URI'] )
			&& strpos( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '/wp-json/wpe/cache-plugin/v1/clear_all_caches' ) !== false
		) {
			return false;
		}

		return $active;
	}, 0 );

	if (version_compare(PHP_VERSION, '7.4', '<')) {
		add_action( 'admin_notices', array( '\WeglotWP\Notices\Php_Weglot', 'admin_notice' ) );
	}

	if (version_compare(PHP_VERSION, '7.4', '<')) {
		add_action('admin_notices', function () {
			if (!get_transient('weglot_php_version_notice')) {
				add_action('admin_notices', array('\WeglotWP\Notices\Php_Weglot', 'admin_notice'));
				set_transient('weglot_php_version_notice', true, DAY_IN_SECONDS);
			}
		});
	}

	if ( ! function_exists( 'curl_version' ) || ! function_exists( 'curl_exec' ) ) {
		add_action( 'admin_notices', array( '\WeglotWP\Notices\Curl_Weglot', 'admin_notice' ) );
	}

	if ( ! function_exists( 'json_last_error' ) ) {
		add_action( 'admin_notices', array( '\WeglotWP\Notices\Json_Function_Weglot', 'admin_notice' ) );
	}

	// Priority 0: the widget translates its name on init:1 (wp_widgets_init).
	add_action( 'init', 'weglot_load_textdomain', 0 );
	add_action( 'change_locale', 'weglot_load_textdomain' );
	Context_Weglot::weglot_get_context()->init_plugin();
}
