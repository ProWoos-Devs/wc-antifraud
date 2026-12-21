<?php
/**
 * Main Plugin Class
 *
 * @package WC_Antifraud
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class — orchestrator and lifecycle manager
 */
class WC_Antifraud {

	const OPTION_KEY = 'wcaf_options';

	/**
	 * Singleton instance
	 *
	 * @var WC_Antifraud|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance
	 *
	 * @return WC_Antifraud
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->load_dependencies();
		$this->init_hooks();
	}

	/**
	 * Load required files
	 */
	private function load_dependencies() {
		$dir = WCAF_PLUGIN_DIR . 'includes/';
		require_once $dir . 'class-wcaf-ip-resolver.php';
		require_once $dir . 'class-wcaf-helpers.php';
		require_once $dir . 'class-wcaf-client-ip.php';
		require_once $dir . 'class-wcaf-stats.php';
		require_once $dir . 'class-wcaf-telemetry.php';
		require_once $dir . 'class-wcaf-ip-tracker.php';
		require_once $dir . 'class-wcaf-ip-bans.php';
		require_once $dir . 'class-wcaf-decline-clusters.php';
		require_once $dir . 'class-wcaf-email-alerts.php';
		require_once $dir . 'class-wcaf-abuseipdb.php';
		require_once $dir . 'class-wcaf-order-status.php';
		require_once $dir . 'class-wcaf-fraud-checks.php';
		require_once $dir . 'class-wcaf-stripe-decline.php';
		require_once $dir . 'class-wcaf-rest-hardening.php';
		require_once $dir . 'class-wcaf-checkout-surface.php';
		require_once $dir . 'class-wcaf-registration.php';
		require_once $dir . 'class-wcaf-settings.php';
		require_once $dir . 'class-wcaf-github-updater.php';
	}

	/**
	 * Register hooks
	 */
	private function init_hooks() {
		add_action( 'init', [ $this, 'init' ] );
		add_action( 'plugins_loaded', [ $this, 'on_plugins_loaded' ] );
		register_activation_hook( WCAF_PLUGIN_FILE, [ $this, 'activate' ] );
		register_deactivation_hook( WCAF_PLUGIN_FILE, [ $this, 'deactivate' ] );
	}

	/**
	 * Init callback
	 */
	public function init() {
		load_plugin_textdomain( 'wc-antifraud', false, dirname( WCAF_PLUGIN_BASENAME ) . '/languages' );
		self::upgrade_options();

		if ( is_admin() ) {
			// The updater keeps working without WooCommerce, so a fix can still arrive.
			new WCAF_GitHub_Updater();
		}

		// Everything below calls WooCommerce functions. Without WooCommerce the
		// admin notice from on_plugins_loaded() is all the plugin shows; the
		// Activity Log and Reports tabs used to fatal on wc_get_order().
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		WCAF_Order_Status::init();

		if ( is_admin() ) {
			WCAF_Settings::init();
		}
	}

	/**
	 * Plugins loaded callback
	 */
	public function on_plugins_loaded() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', function () {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'WC Antifraud requires WooCommerce to be installed and active.', 'wc-antifraud' )
				);
			} );
			return;
		}

		// Trusted-proxy IP resolution: cron refresh of Cloudflare ranges and
		// detection of an undeclared public-address proxy (admin only).
		WCAF_Client_IP::init();

		// Opt-in anonymous usage reports (nothing sent without consent).
		WCAF_Telemetry::init();

		new WCAF_Fraud_Checks();

		// Record Stripe decline detail on failed orders (no-op if the Stripe
		// gateway is not active — its webhook action simply never fires)
		WCAF_Stripe_Decline::init();

		WCAF_REST_Hardening::init();

		// Refuse the classic checkout's AJAX endpoints on a Block Checkout store
		// (no customer uses them there, card-testing toolkits do).
		WCAF_Checkout_Surface::init();

		// Count failed payments per visitor (feeds the admin notice, the optional
		// checkout block, and auto-ban).
		WCAF_Decline_Clusters::init();

		// Registration form protection (no-op unless enabled).
		WCAF_Registration::init();
	}

	/**
	 * Plugin activation
	 */
	public function activate() {
		// Runs before the defaults are merged, so re-activating an older install
		// keeps the behavior it had rather than picking up a changed default.
		self::upgrade_options();
		$defaults = self::get_default_options();
		$existing = get_option( self::OPTION_KEY, [] );
		update_option( self::OPTION_KEY, wp_parse_args( $existing, $defaults ) );
		WCAF_IP_Tracker::initialize();
		WCAF_Client_IP::ensure_cron();
		WCAF_Client_IP::refresh_cloudflare_ranges();
		WCAF_Telemetry::ensure_cron();
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation
	 */
	public function deactivate() {
		WCAF_IP_Tracker::cleanup_old_data();
		WCAF_Client_IP::unschedule();
		WCAF_Telemetry::unschedule();
		flush_rewrite_rules();
	}

	/**
	 * Option key recording which one-time option upgrades have run.
	 */
	const OPTIONS_SCHEMA_OPTION = 'wcaf_options_schema_version';

	/**
	 * Bump when a default changes in a way that must not reach existing stores.
	 */
	const OPTIONS_SCHEMA_VERSION = 3;

	/**
	 * One-time option upgrades.
	 *
	 * The stored option is merged with get_default_options() on every read and a
	 * key is only written when its settings tab is saved, so changing a default
	 * would silently change behavior on every store that never saved that tab.
	 * Each step pins the previous default on installs that predate the change.
	 *
	 * Version 1: detection_mode defaulted to "block" through 1.10.0 and defaults
	 * to "monitor" from the next release; existing stores stay in Block.
	 *
	 * Version 2: enable_classic_checkout_lock is new in 1.12.0 and defaults to on
	 * for new installs; stores that predate it keep the classic endpoints open
	 * until the merchant turns the lock on.
	 *
	 * Version 3: the proxy check counts only store managers' admin visits from
	 * 1.13.3; a suspected-proxy record kept from before is dropped and counted
	 * afresh.
	 */
	public static function upgrade_options() {
		if ( (int) get_option( self::OPTIONS_SCHEMA_OPTION, 0 ) >= self::OPTIONS_SCHEMA_VERSION ) {
			return;
		}
		$from   = (int) get_option( self::OPTIONS_SCHEMA_OPTION, 0 );
		$stored = get_option( self::OPTION_KEY, null );
		if ( is_array( $stored ) ) {
			$changed = false;
			if ( $from < 1 && ! isset( $stored['detection_mode'] ) ) {
				$stored['detection_mode'] = 'block';
				$changed                  = true;
			}
			if ( $from < 2 && ! isset( $stored['enable_classic_checkout_lock'] ) ) {
				$stored['enable_classic_checkout_lock'] = 0;
				$changed                                = true;
			}
			if ( $changed ) {
				update_option( self::OPTION_KEY, $stored );
			}
		}
		if ( $from < 3 ) {
			delete_option( WCAF_Client_IP::SUSPECT_OPTION );
		}
		update_option( self::OPTIONS_SCHEMA_OPTION, self::OPTIONS_SCHEMA_VERSION, false );
	}

	/**
	 * Default plugin options
	 *
	 * @return array
	 */
	public static function get_default_options() {
		return [
			'detection_mode'            => 'monitor',
			'target_amount'             => 0,
			'amount_tolerance'          => 0.01,
			'email_recipients'          => get_option( 'admin_email' ),
			'enable_unknown_origin'     => 1,
			'enable_stripe_decline'     => 1,
			'enable_linked_fraud'       => 1,
			'linked_fraud_days'         => 30,
			'enable_disposable'         => 0,
			'disposable_domains'        => '',
			'enable_proxy_check'        => 0,
			'enable_ip_repeat'          => 0,
			'ip_repeat_threshold'       => 3,
			'ip_repeat_window'          => 3600,
			'decline_block_threshold'   => 0,
			'enable_auto_ban'           => 0,
			'auto_ban_minutes'          => 60,
			'enable_registration_limit' => 0,
			'registration_max_per_hour' => 10,
			'enable_rest_hardening'     => 1,
			'enable_classic_checkout_lock' => 1,
			'enable_abuseipdb'          => 0,
			'abuseipdb_api_key'         => '',
			'allowed_ips'               => '',
			'trusted_proxies'           => '',
			'trust_all_proxy_headers'   => 0,
			'telemetry_consent'         => '',
			'telemetry_install_id'      => '',
			'blocked_emails'            => '',
			'blocked_ips'               => '',
			'blocked_phones'            => '',
		];
	}
}

/**
 * Return the plugin singleton
 *
 * @return WC_Antifraud
 */
function wc_antifraud() {
	return WC_Antifraud::get_instance();
}
