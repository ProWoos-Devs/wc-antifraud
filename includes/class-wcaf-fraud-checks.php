<?php
/**
 * Fraud Detection Checks
 *
 * @package WC_Antifraud
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCAF_Fraud_Checks {

	/**
	 * Linked-fraud rule: an IP shared with a fraud order only counts within this
	 * many seconds of it. Carrier-grade NAT (mobile networks) puts thousands of
	 * customers behind one address, so an IP match is only meaningful when the
	 * two orders are minutes apart, a retry after a block.
	 */
	const LINKED_IP_WINDOW = HOUR_IN_SECONDS;

	/** Shortest normalized ship-to key (street + postcode) worth comparing. */
	const LINKED_ADDRESS_MIN_LENGTH = 6;

	/**
	 * Shortest normalized street line, on its own, worth comparing. A shared
	 * postcode alone is a neighbourhood, not a drop address.
	 */
	const LINKED_STREET_MIN_LENGTH = 4;

	/**
	 * Order meta set at checkout when the customer's own request carried proxy
	 * headers. The post-payment analysis often runs in a webhook or an admin
	 * request, whose headers say nothing about the customer (1.12.4).
	 */
	const PROXY_SEEN_META = '_wcaf_proxy_seen';

	/**
	 * Order meta holding the client address as THIS plugin resolved it
	 * (trusted-proxy model) from the customer's own request (1.13.0).
	 * WooCommerce's stored customer IP trusts X-Real-IP / X-Forwarded-For from
	 * anyone, so a bot can choose it; rules that count against an address use
	 * this value only.
	 */
	const CLIENT_IP_META = '_wcaf_client_ip';

	/** WC session key set when the checkout page is rendered for that session. */
	const CHECKOUT_SEEN_SESSION_KEY = 'wcaf_checkout_seen';

	/**
	 * Order meta copied from the session at Store API checkout: the customer's
	 * session rendered the checkout page before the order was placed.
	 */
	const CHECKOUT_SEEN_META = '_wcaf_checkout_seen';

	/** Most recent fraud orders considered as anchors. */
	const LINKED_ANCHOR_LIMIT = 500;

	/**
	 * Reason slug for a successful (paid or on-hold) order whose only link to
	 * known fraud is a shared IP address. Review only: it never changes the
	 * order's status on its own.
	 */
	const LINKED_IP_REVIEW_SLUG = 'linked_fraud_ip';

	private $options;

	public function __construct() {
		$this->options = WCAF_Helpers::get_options();
		add_action( 'woocommerce_check_cart_items', [ $this, 'check_cart_total' ] );

		// Pre-payment checks, classic checkout.
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'check_checkout' ], 20, 2 );

		// Pre-payment checks, Block Checkout / Store API. This action fires
		// against the persisted draft order after billing data is applied and
		// before payment; throwing a RouteException here refuses the checkout
		// with a proper Store API error and no payment attempt is made.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'check_store_api_checkout' ], 5, 2 );

		// Server-side record that the checkout page was rendered in this session,
		// copied onto the order at Store API checkout. The attribution data the
		// Store API bot rule relies on is written by JavaScript and goes missing
		// when a real customer's browser blocks it (ad blocker, strict tracking
		// protection); this marker does not depend on the browser at all.
		add_action( 'template_redirect', [ $this, 'mark_checkout_seen' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'stamp_checkout_seen' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'stamp_checkout_seen' ], 10, 2 );

		// Proxy headers are read from the customer's checkout request and kept on
		// the order, because the paid/failed transitions usually run elsewhere.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'stamp_proxy_signal' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'stamp_proxy_signal' ], 10, 2 );

		// The client address as resolved by the plugin, from the customer's
		// request: when the order is created (covers gateways that create the
		// order in their own endpoint, such as PayPal express buttons) and again
		// at checkout, which is always the customer's request.
		add_action( 'woocommerce_new_order', [ __CLASS__, 'stamp_client_ip_on_create' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'stamp_client_ip' ], 10, 1 );
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'stamp_client_ip' ], 10, 1 );

		add_action( 'woocommerce_thankyou', [ $this, 'analyze_order_after_payment' ], 10, 1 );

		// Server-side post-payment analysis. Carding bots check out via the Store
		// API + PayPal and only ever receive a JSON response, so they never render
		// the thankyou page and woocommerce_thankyou never fires for them. When the
		// stolen card works, the order goes straight to a paid status server-side
		// and would otherwise escape detection. These hooks fire regardless of any
		// browser page load. analyze_order_after_payment() is idempotent (skips
		// orders already marked fraud or already flagged in monitor mode).
		add_action( 'woocommerce_payment_complete', [ $this, 'analyze_order_after_payment' ], 10, 1 );
		add_action( 'woocommerce_order_status_processing', [ $this, 'analyze_order_after_payment' ], 10, 1 );
		add_action( 'woocommerce_order_status_completed', [ $this, 'analyze_order_after_payment' ], 10, 1 );
		add_action( 'woocommerce_order_status_on-hold', [ $this, 'analyze_order_after_payment' ], 10, 1 );

		// Catch failed/cancelled orders too (bot card-testing orders always fail)
		add_action( 'woocommerce_order_status_failed', [ $this, 'analyze_failed_order' ], 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', [ $this, 'analyze_failed_order' ], 10, 1 );
	}

	/**
	 * Block suspicious cart totals
	 */
	public function check_cart_total() {
		if ( ! WC()->cart ) {
			return;
		}
		// Allowlisted IPs bypass every rule, this one included.
		$ip = WCAF_Helpers::get_client_ip();
		if ( $ip && WCAF_Helpers::is_ip_allowed( $ip, $this->options ) ) {
			return;
		}
		$totals     = WC()->cart->get_totals();
		$cart_total = isset( $totals['total'] ) ? floatval( $totals['total'] ) : 0.0;
		if ( WCAF_Helpers::is_amount_suspicious( $cart_total, floatval( $this->options['target_amount'] ), floatval( $this->options['amount_tolerance'] ) ) ) {
			wc_add_notice( __( 'Your order has been restricted due to security concerns. Please contact support.', 'wc-antifraud' ), 'error' );
		}
	}

	/**
	 * Customer-facing message for a refused checkout.
	 *
	 * @return string
	 */
	private function block_message() {
		return apply_filters(
			'wcaf_checkout_block_message',
			__( 'We cannot process your order due to security concerns. Please contact us if you believe this is a mistake.', 'wc-antifraud' )
		);
	}

	/**
	 * Checkout-time validation (classic checkout)
	 *
	 * @param array    $data
	 * @param WP_Error $errors
	 */
	public function check_checkout( $data, $errors ) {
		// Note: Unknown origin is checked post-payment only (in analyze_order_after_payment).
		// Blocking at checkout caused false positives for customers with cookie blockers,
		// Safari ITP, or when WC attribution JS didn't load.
		$email = isset( $data['billing_email'] ) ? $data['billing_email'] : '';
		$phone = isset( $data['billing_phone'] ) ? $data['billing_phone'] : '';

		$reason = $this->pre_payment_block_reason( $email, $phone, WCAF_Helpers::get_client_ip() );
		if ( '' !== $reason ) {
			WCAF_Stats::bump( 'refused:' . $reason );
			$errors->add( 'wcaf_' . $reason, $this->block_message() );
		}
	}

	/**
	 * Checkout-time validation (Block Checkout / Store API)
	 *
	 * @param WC_Order        $order
	 * @param WP_REST_Request $request
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the checkout is refused.
	 */
	public function check_store_api_checkout( $order, $request ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$reason = $this->pre_payment_block_reason( $order->get_billing_email(), $order->get_billing_phone(), WCAF_Helpers::get_client_ip() );
		if ( '' === $reason ) {
			return;
		}
		WCAF_Stats::bump( 'refused:' . $reason );
		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wcaf_' . $reason, $this->block_message(), 403 );
		}
	}

	/**
	 * Record in the WC session that the checkout page was rendered.
	 */
	public function mark_checkout_seen() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		if ( ! WC()->session || ! WC()->session->has_session() ) {
			return;
		}
		if ( ! WC()->session->get( self::CHECKOUT_SEEN_SESSION_KEY ) ) {
			WC()->session->set( self::CHECKOUT_SEEN_SESSION_KEY, time() );
		}
	}

	/**
	 * Copy the checkout-page marker from the session onto the order being
	 * created (Store API and classic checkout).
	 *
	 * @param WC_Order              $order
	 * @param WP_REST_Request|array $request Request or posted data (unused).
	 */
	public function stamp_checkout_seen( $order, $request = null ) {
		if ( ! $order instanceof WC_Order || ! WC()->session ) {
			return;
		}
		$seen = (int) WC()->session->get( self::CHECKOUT_SEEN_SESSION_KEY );
		if ( $seen > 0 ) {
			$order->update_meta_data( self::CHECKOUT_SEEN_META, $seen );
		}
	}

	/**
	 * Record on the order being created that the customer's checkout request
	 * carried proxy headers (Store API and classic checkout).
	 *
	 * @param WC_Order              $order
	 * @param WP_REST_Request|array $request Request or posted data (unused).
	 */
	public function stamp_proxy_signal( $order, $request = null ) {
		if ( $order instanceof WC_Order && WCAF_Helpers::is_proxy_detected() ) {
			$order->update_meta_data( self::PROXY_SEEN_META, 'yes' );
		}
	}

	/**
	 * Record the plugin-resolved client address on an order being placed by
	 * the customer (Store API or classic checkout). The caller saves the order.
	 *
	 * @param WC_Order $order
	 */
	public static function stamp_client_ip( $order ) {
		if ( ! $order instanceof WC_Order || ! self::is_customer_request() ) {
			return;
		}
		$ip = WCAF_Helpers::get_client_ip();
		if ( $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$order->update_meta_data( self::CLIENT_IP_META, $ip );
		}
	}

	/**
	 * Same, when a customer-facing order is first created. Never overwrites an
	 * address already recorded, because WooCommerce also fires this hook when
	 * a draft order leaves the draft status, which is not always the customer's
	 * request.
	 *
	 * @param int           $order_id
	 * @param WC_Order|null $order
	 */
	public static function stamp_client_ip_on_create( $order_id, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order
			|| ! in_array( $order->get_created_via(), [ 'checkout', 'store-api' ], true )
			|| '' !== (string) $order->get_meta( self::CLIENT_IP_META ) ) {
			return;
		}
		self::stamp_client_ip( $order );
		if ( '' !== (string) $order->get_meta( self::CLIENT_IP_META ) ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Whether the current request can be the customer's own (not cron, not
	 * WP-CLI, not a wp-admin screen).
	 *
	 * @return bool
	 */
	private static function is_customer_request() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		return ! is_admin() || wp_doing_ajax();
	}

	/**
	 * The shared pre-payment check set, for both checkout surfaces.
	 *
	 * Order matters: the allowlist exempts everything, a temporary ban comes
	 * before the merchant's lists, and the repeated-failure limit runs last
	 * because it is the only check that can add a ban of its own.
	 *
	 * @param string       $email
	 * @param string       $phone
	 * @param string|false $ip
	 * @return string Reason slug, or '' when nothing blocks.
	 */
	private function pre_payment_block_reason( $email, $phone, $ip ) {
		$opts = $this->options;

		if ( $ip && WCAF_Helpers::is_ip_allowed( $ip, $opts ) ) {
			return '';
		}
		if ( $ip && WCAF_IP_Bans::is_banned( $ip ) ) {
			return 'banned_ip';
		}
		if ( ! empty( $email ) && WCAF_Helpers::is_email_address_blocked( $email, $opts ) ) {
			return 'blocked_email';
		}
		if ( ! empty( $opts['enable_disposable'] ) && ! empty( $email ) && WCAF_Helpers::is_email_blocked( $email, $opts ) ) {
			return 'blocked_domain';
		}
		if ( $ip && WCAF_Helpers::is_ip_blocked( $ip, $opts ) ) {
			return 'blocked_ip';
		}
		if ( ! empty( $phone ) && WCAF_Helpers::is_phone_blocked( $phone, $opts ) ) {
			return 'blocked_phone';
		}
		if ( WCAF_Decline_Clusters::is_over_block_threshold( $ip ) ) {
			// The checkout is refused either way. The address is banned only
			// when the address itself is over the limit: a session that failed
			// many times says nothing about the others behind the same IP.
			if ( $ip && WCAF_Decline_Clusters::is_ip_over_block_threshold( $ip ) && WCAF_IP_Bans::maybe_auto_ban( $ip, $opts, __( 'Repeated payment failures', 'wc-antifraud' ) ) ) {
				do_action( 'wcaf_ip_auto_banned', $ip, 'decline_limit' );
			}
			return 'decline_limit';
		}
		return '';
	}

	/**
	 * Post-payment analysis
	 *
	 * @param int $order_id
	 */
	public function analyze_order_after_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// Skip if already handled (prevents re-processing when several of the
		// post-payment hooks fire for the same order).
		if ( $this->already_handled( $order ) ) {
			return;
		}
		$reasons = $this->detect_fraud_indicators( $order );
		if ( ! empty( $reasons ) ) {
			$this->handle_suspicious_order( $order, $reasons );
		}
	}

	/**
	 * Analyze failed/cancelled orders for fraud indicators
	 *
	 * @param int $order_id
	 */
	public function analyze_failed_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $this->already_handled( $order ) ) {
			return;
		}

		// Store API failed orders are always bots — run the full check set.
		if ( 'store-api' === $order->get_created_via() ) {
			$reasons = $this->detect_fraud_indicators( $order, true );
			if ( ! empty( $reasons ) ) {
				$this->handle_suspicious_order( $order, $reasons );
			}
			return;
		}

		// Classic-checkout failed orders: a legit customer whose card declines (and
		// who may retry) must NEVER be flagged. Their order always carries WC
		// attribution data, so for classic checkout we act ONLY on the unknown-origin
		// signal — an order with no attribution at all, an unambiguous bot. The
		// amount and IP-repeat heuristics are deliberately NOT run here, so a genuine
		// decline+retry can't false-positive.
		$allow_ip = self::order_ip_or_legacy( $order );
		if ( $allow_ip && WCAF_Helpers::is_ip_allowed( $allow_ip, $this->options ) ) {
			return;
		}
		if ( $this->is_unknown_origin_check_enabled() && $this->is_unknown_origin_order( $order ) ) {
			$this->handle_suspicious_order(
				$order,
				[ 'unknown_origin' => __( 'Unknown Origin (no attribution / no checkout session)', 'wc-antifraud' ) ]
			);
			return;
		}

		// A failed order that shares its email, ship-to address, or (minutes
		// apart) its IP with an order already marked fraud is the same actor
		// retrying: a second card, a second gateway, a second name to the same
		// drop address. Nothing was charged, so relabelling it costs a real
		// customer nothing. Gateway verdicts count as anchors here, unlike on
		// the paid path (see detect_fraud_indicators()).
		$linked = $this->linked_fraud_reason( $order, true );
		if ( $linked ) {
			$this->handle_suspicious_order( $order, $linked );
		}
	}

	/**
	 * Whether the order was already marked fraud, already flagged in monitor
	 * mode, or already released from a fraud status by the merchant.
	 *
	 * The persistent fraud flag counts too: WooCommerce fires the new status's
	 * hook (e.g. woocommerce_order_status_processing) BEFORE
	 * woocommerce_order_status_changed, so while a merchant moves an order out
	 * of Auto Cancelled the flag is still set and the release mark is not yet.
	 * Without this the analysis re-ran inside the release and cancelled the
	 * order again in the same second.
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	private function already_handled( $order ) {
		return in_array( $order->get_status(), WCAF_Order_Status::fraud_statuses(), true )
			|| WCAF_Order_Status::is_monitor_flagged( $order )
			|| WCAF_Order_Status::is_released( $order )
			|| 'yes' === $order->get_meta( WCAF_Order_Status::FRAUD_FLAG_META );
	}

	/**
	 * The IP to judge an order by: the address this plugin resolved from the
	 * customer's own request and stored on the order (CLIENT_IP_META).
	 *
	 * Never the current request's address (the post-payment hooks usually run
	 * in a gateway webhook or an admin status change), and since 1.13.0 never
	 * WooCommerce's stored customer IP either, which a bot can choose with a
	 * forged X-Real-IP or X-Forwarded-For header. Every rule that counts
	 * against an address (blacklist, IP repeat, IP link, decline counter,
	 * AbuseIPDB) uses this. Orders placed before 1.13.0 have no stored value
	 * and are not judged by IP (false).
	 *
	 * @param WC_Order $order
	 * @return string|false
	 */
	public static function order_ip( $order ) {
		$ip = (string) $order->get_meta( self::CLIENT_IP_META );
		if ( '' !== $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $ip;
		}
		return false;
	}

	/**
	 * order_ip(), or WooCommerce's stored customer IP on an order placed
	 * before 1.13.0. Only for uses that cannot harm an address: the allowlist
	 * exemption and what is shown to the merchant.
	 *
	 * @param WC_Order $order
	 * @return string|false
	 */
	public static function order_ip_or_legacy( $order ) {
		$ip = self::order_ip( $order );
		if ( $ip ) {
			return $ip;
		}
		if ( '' !== (string) $order->get_meta( self::CLIENT_IP_META ) ) {
			return false; // Recorded but invalid: do not fall back.
		}
		$wc = (string) $order->get_customer_ip_address();
		return ( '' !== $wc && filter_var( $wc, FILTER_VALIDATE_IP ) ) ? $wc : false;
	}

	/**
	 * Run all fraud indicator checks
	 *
	 * @param WC_Order $order
	 * @param bool     $failed Whether the order is being analyzed as a failed/cancelled order (nothing charged).
	 * @return array Fraud reasons, slug => label
	 */
	private function detect_fraud_indicators( $order, $failed = false ) {
		$reasons = [];
		$opts    = $this->options;
		$ip      = self::order_ip( $order );

		// Allowlisted IPs bypass every rule (staging, headless front ends,
		// the merchant's own testing).
		$allow_ip = self::order_ip_or_legacy( $order );
		if ( $allow_ip && WCAF_Helpers::is_ip_allowed( $allow_ip, $opts ) ) {
			return [];
		}

		// Store API bot detection (always on).
		// Orders created via store-api with no WC attribution data AND no
		// server-side record of the checkout page are bots posting directly to
		// the API, bypassing the actual checkout page. Attribution alone is not
		// enough: it is written by JavaScript, and a real customer whose browser
		// blocks it (ad blocker, strict tracking protection) lost a paid order to
		// this rule on a live store (1.12.1). The unknown-origin rule below uses
		// the same marker.
		// Both attribution rules are skipped entirely when the store has WooCommerce's
		// Order Attribution feature turned off: then NO order carries attribution and
		// the rules would cancel every genuine order (seen on a live store, 1.5.1).
		$created_via = $order->get_created_via();
		if ( ! WCAF_Helpers::order_attribution_enabled() ) {
			// no attribution-based signal available on this store
		} elseif ( 'store-api' === $created_via && empty( $order->get_meta( '_wc_order_attribution_source_type' ) ) && ! $order->get_meta( self::CHECKOUT_SEEN_META ) ) {
			$reasons['store_api_bot'] = __( 'Store API Bot Order (no checkout session)', 'wc-antifraud' );
		} elseif ( $this->is_unknown_origin_check_enabled() && $this->is_unknown_origin_order( $order ) ) {
			// Unknown origin (optional toggle) — ANY customer-facing order with no
			// WC attribution data, classic checkout included. Real orders always
			// carry attribution (WC's sourcebuster runs on every checkout page load
			// and JS-requiring gateways force it), so empty attribution means the
			// order never loaded the checkout page. elseif avoids double-counting a
			// store-api bot, which the check above already covers.
			$reasons['unknown_origin'] = __( 'Unknown Origin (no attribution / no checkout session)', 'wc-antifraud' );
		}

		// Suspicious amount
		if ( WCAF_Helpers::is_amount_suspicious( floatval( $order->get_total() ), floatval( $opts['target_amount'] ), floatval( $opts['amount_tolerance'] ) ) ) {
			$reasons['amount'] = sprintf( __( 'Suspicious Amount (%s)', 'wc-antifraud' ), wc_price( $opts['target_amount'] ) );
		}

		// Blacklisted email address
		if ( WCAF_Helpers::is_email_address_blocked( $order->get_billing_email(), $opts ) ) {
			$reasons['blacklist_email'] = __( 'Blacklisted Email Address', 'wc-antifraud' );
		}

		// Blocked email domain (merchant list + bundled disposable list)
		if ( ! empty( $opts['enable_disposable'] ) && WCAF_Helpers::is_email_blocked( $order->get_billing_email(), $opts ) ) {
			$reasons['blocked_domain'] = __( 'Blocked Email Domain', 'wc-antifraud' );
		}

		// Blocked IP
		if ( $ip && WCAF_Helpers::is_ip_blocked( $ip, $opts ) ) {
			$reasons['blacklist_ip'] = __( 'Blacklisted IP Address', 'wc-antifraud' );
		}

		// Blocked phone
		if ( WCAF_Helpers::is_phone_blocked( $order->get_billing_phone(), $opts ) ) {
			$reasons['blacklist_phone'] = __( 'Blacklisted Phone Number', 'wc-antifraud' );
		}

		// Proxy/VPN: the signal captured from the customer's own checkout request,
		// never the headers of the request running this analysis (a gateway
		// webhook or an admin status change). Orders placed before 1.12.4 carry
		// no marker and are not judged on it.
		if ( ! empty( $opts['enable_proxy_check'] ) && 'yes' === $order->get_meta( self::PROXY_SEEN_META ) ) {
			$reasons['proxy'] = __( 'Proxy/VPN Detected', 'wc-antifraud' );
		}

		// IP repeat (suspended while an undeclared proxy hides the real addresses)
		if ( ! empty( $opts['enable_ip_repeat'] ) && $ip && ! WCAF_Client_IP::ip_rules_suspended() ) {
			if ( WCAF_IP_Tracker::track_and_check( $ip, $order->get_id(), $opts ) ) {
				$reasons['ip_repeat'] = __( 'Multiple Orders from Same IP', 'wc-antifraud' );
			}
		}

		// Linked to known fraud. On a PAID order the anchors are the plugin's own
		// detections and manual marks only, never a Stripe verdict: Radar does
		// block real customers now and then, and that customer paying again by
		// another route must not lose the sale. A failed order that was itself
		// only linked to a Stripe verdict carries the Stripe status too (see
		// handle_suspicious_order()), so it cannot anchor a paid order either.
		$reasons += $this->linked_fraud_reason( $order, $failed );

		return $reasons;
	}

	/**
	 * Linked-to-known-fraud rule.
	 *
	 * Looks for an order marked fraud within the configured window that shares
	 * with this one, in order of strength: the billing email, the ship-to street
	 * and postcode (shipping address, or billing when the order has no shipping
	 * address), or the customer IP within LINKED_IP_WINDOW of the anchor's
	 * creation. Returns a one-element reasons array (slug => label naming the
	 * anchor order and the shared datum) or an empty array. The slug is
	 * `linked_fraud` when the anchor is one of the plugin's own detections or a
	 * manual mark, `linked_gateway_fraud` when the anchor is a Stripe verdict
	 * ("Cancelled by Stripe"), so the caller can keep the gateway origin on the
	 * new order instead of turning it into a plugin detection.
	 *
	 * Every anchor is compared, and an email or ship-to match on any of them
	 * comes before an IP match. On a successful order an IP match returns the
	 * slug LINKED_IP_REVIEW_SLUG, which handle_suspicious_order() only flags
	 * for review. Orders that were marked because of a link and nothing else
	 * are never anchors.
	 *
	 * @param WC_Order $order                  Order under analysis.
	 * @param bool     $include_stripe_anchors True on the failed-order paths: "Cancelled by Stripe" orders may
	 *                                         anchor the match and an IP match marks the order. False on the
	 *                                         successful-order path.
	 * @return array
	 */
	private function linked_fraud_reason( $order, $include_stripe_anchors ) {
		if ( empty( $this->options['enable_linked_fraud'] ) ) {
			return [];
		}
		// Customer-facing paths only. An order the merchant keys in by hand, a
		// subscription renewal, or an ERP/POS import is the merchant's decision.
		if ( ! in_array( $order->get_created_via(), [ 'checkout', 'store-api' ], true ) ) {
			return [];
		}
		$days = max( 1, (int) ( $this->options['linked_fraud_days'] ?? 30 ) );

		// The order's own moment: when it was paid, else when it was created.
		// Only fraud orders created up to that moment count, so an order that is
		// analyzed again later (processing to completed, failed to cancelled)
		// cannot be linked to fraud that happened after it.
		$paid    = $order->get_date_paid();
		$created = $order->get_date_created();
		if ( $paid ) {
			$now_ts = $paid->getTimestamp();
		} elseif ( $created ) {
			$now_ts = $created->getTimestamp();
		} else {
			$now_ts = time();
		}
		$since = gmdate( 'Y-m-d H:i:s', $now_ts - $days * DAY_IN_SECONDS );
		$until = gmdate( 'Y-m-d H:i:s', $now_ts );

		$anchors = WCAF_Order_Status::recent_fraud_anchors( $since, $order->get_id(), self::LINKED_ANCHOR_LIMIT, $until );
		if ( empty( $anchors ) ) {
			return [];
		}

		$email   = self::normalize_email( $order->get_billing_email() );
		$address = self::ship_to_key(
			[ $order->get_shipping_address_1(), $order->get_shipping_address_2(), $order->get_shipping_postcode() ],
			[ $order->get_billing_address_1(), $order->get_billing_address_2(), $order->get_billing_postcode() ]
		);
		$ip      = self::order_ip( $order );
		$use_ip  = $ip && WCAF_Helpers::is_public_ip( $ip ) && ! WCAF_Client_IP::ip_rules_suspended();

		$stripe_status = [ WCAF_Order_Status::STRIPE_STATUS_SLUG, 'wc-' . WCAF_Order_Status::STRIPE_STATUS_SLUG ];
		$ip_match      = [];

		foreach ( $anchors as $row ) {
			$source = (string) ( $row['source'] ?? '' );
			// An order that was itself marked ONLY because of a link is not
			// evidence of its own. As an anchor it would pass the suspicion on
			// to the next buyer who shares something with it, and so on.
			if ( in_array( $source, [ WCAF_Order_Status::SOURCE_LINK, WCAF_Order_Status::SOURCE_STRIPE_LINK ], true ) ) {
				continue;
			}
			// A Stripe verdict by its status, or by the recorded source once a
			// refund has replaced the status.
			$is_stripe = in_array( $row['status'], $stripe_status, true ) || WCAF_Order_Status::SOURCE_STRIPE === $source;
			if ( ! $include_stripe_anchors && $is_stripe ) {
				continue;
			}
			$anchor_id = (int) $row['id'];
			$match     = '';
			$by_ip     = false;

			if ( '' !== $email && $email === self::normalize_email( $row['email'] ) ) {
				$match = __( 'same email address', 'wc-antifraud' );
			} elseif ( '' !== $address && $address === self::ship_to_key(
				[ $row['ship_address_1'], $row['ship_address_2'] ?? '', $row['ship_postcode'] ],
				[ $row['bill_address_1'], $row['bill_address_2'] ?? '', $row['bill_postcode'] ]
			) ) {
				$match = __( 'same ship-to address', 'wc-antifraud' );
			} elseif ( $use_ip && $ip === (string) $row['ip'] ) {
				$anchor_ts = strtotime( (string) $row['created_gmt'] . ' UTC' );
				if ( $anchor_ts && abs( $now_ts - $anchor_ts ) <= self::LINKED_IP_WINDOW ) {
					$match = __( 'same IP address minutes apart', 'wc-antifraud' );
					$by_ip = true;
				}
			}

			if ( '' === $match ) {
				continue;
			}
			$label = sprintf(
				/* translators: 1: order number of the earlier fraud order, 2: what the two orders share */
				__( 'Linked to known fraud order #%1$d (%2$s)', 'wc-antifraud' ),
				$anchor_id,
				$match
			);
			if ( ! $by_ip ) {
				return [ ( $is_stripe ? 'linked_gateway_fraud' : 'linked_fraud' ) => $label ];
			}
			// An address is the weakest link (an office, a campus, a mobile
			// carrier). Keep the first one and go on looking, so an email or
			// ship-to match on an older anchor still wins.
			if ( empty( $ip_match ) ) {
				// On a successful order the shared address alone never cancels
				// the sale: its own slug sends the order to review instead.
				if ( ! $include_stripe_anchors ) {
					$slug = self::LINKED_IP_REVIEW_SLUG;
				} else {
					$slug = $is_stripe ? 'linked_gateway_fraud' : 'linked_fraud';
				}
				$ip_match = [ $slug => $label ];
			}
		}

		return $ip_match;
	}

	/**
	 * Lowercased, trimmed email for comparison.
	 *
	 * @param string|null $email
	 * @return string
	 */
	private static function normalize_email( $email ) {
		return strtolower( trim( (string) $email ) );
	}

	/**
	 * Comparable ship-to key: both street lines plus postcode, accents folded,
	 * lowercased, letters, combining marks and digits only (any script), so
	 * "4250 Pittman Grove Church Rd." and "4250 pittman grove church rd" compare
	 * equal, while two different Cyrillic, Devanagari or Thai streets stay
	 * different, and two flats on one street (house or flat number in line 2)
	 * stay different. Falls back to the billing address when the order has no
	 * shipping street. Empty when the first street line on its own, or that line
	 * and the postcode together, are too short to mean anything.
	 *
	 * History: before 1.12.4 a non-Latin street was stripped to nothing and the
	 * postcode alone matched; before 1.13.1 the vowel signs of Indic, Thai and
	 * Arabic script were stripped (so गांधी मार्ग matched गंधी मार्ग) and line 2
	 * was ignored.
	 *
	 * @param array $ship [ address_1, address_2, postcode ]
	 * @param array $bill [ address_1, address_2, postcode ]
	 * @return string
	 */
	private static function ship_to_key( array $ship, array $bill ) {
		$parts = '' !== trim( (string) ( $ship[0] ?? '' ) ) ? $ship : $bill;

		$street = self::address_token( $parts[0] ?? '' );
		if ( self::token_length( $street ) < self::LINKED_STREET_MIN_LENGTH ) {
			return '';
		}
		$line2    = self::address_token( $parts[1] ?? '' );
		$postcode = self::address_token( $parts[2] ?? '' );
		if ( self::token_length( $street . $postcode ) < self::LINKED_ADDRESS_MIN_LENGTH ) {
			return '';
		}
		return $street . '|' . $line2 . '|' . $postcode;
	}

	/**
	 * An address part reduced to lowercase letters, combining marks and digits
	 * of any script, with Latin accents folded (Müller and Muller compare
	 * equal). Combining marks are kept because in Indic, Thai and Arabic script
	 * they are the vowels. The text is NFC-normalized first so the same street
	 * typed in composed or decomposed form gives the same key. The locale is
	 * fixed so the key is the same whatever locale the current request runs in
	 * (a multilingual plugin can change it per request).
	 *
	 * @param string $value
	 * @return string
	 */
	private static function address_token( $value ) {
		$value = (string) $value;
		if ( function_exists( 'normalizer_normalize' ) ) {
			$normalized = normalizer_normalize( $value, Normalizer::FORM_C );
			if ( is_string( $normalized ) ) {
				$value = $normalized;
			}
		}
		$value = remove_accents( $value, 'en_US' );
		$value = preg_replace( '/[^\p{L}\p{M}\p{N}]+/u', '', $value );
		if ( ! is_string( $value ) ) {
			return ''; // Invalid UTF-8.
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Character count of a UTF-8 string (WordPress ships an mb_strlen() fallback).
	 *
	 * @param string $value
	 * @return int
	 */
	private static function token_length( $value ) {
		return (int) mb_strlen( $value, 'UTF-8' );
	}

	/**
	 * Whether the "flag all unknown-origin orders as fraud" rule is enabled.
	 *
	 * @return bool
	 */
	private function is_unknown_origin_check_enabled() {
		return ! empty( $this->options['enable_unknown_origin'] ) && WCAF_Helpers::order_attribution_enabled();
	}

	/**
	 * Check if an order has no WC attribution data ("unknown origin").
	 *
	 * Only the two customer-facing order paths are subject to this rule. Orders
	 * created programmatically — admin/manual (phone) orders, subscription
	 * renewals, REST/ERP/POS integrations — legitimately have no attribution and
	 * must never be flagged. Bots only ever use the classic checkout or the Store
	 * API, so restricting to these loses nothing.
	 *
	 * An order whose session rendered the checkout page (CHECKOUT_SEEN_META) is
	 * not of unknown origin even without attribution: the customer's browser
	 * just blocked the attribution script.
	 *
	 * @param WC_Order $order
	 * @return bool
	 */
	private function is_unknown_origin_order( $order ) {
		$created_via = $order->get_created_via();
		if ( ! in_array( $created_via, [ 'checkout', 'store-api' ], true ) ) {
			return false;
		}
		return empty( $order->get_meta( '_wc_order_attribution_source_type' ) )
			&& ! $order->get_meta( self::CHECKOUT_SEEN_META );
	}

	/**
	 * Act on a suspicious order.
	 *
	 * Block mode: mark as fraud (status change, persistent flag,
	 * AbuseIPDB report), alert, fire the extension hook.
	 * Monitor mode: flag the order and note the reasons WITHOUT changing its
	 * status or reporting the IP, alert, fire the extension hook.
	 * A successful order linked to fraud by a shared IP alone is handled the
	 * Monitor way in both modes.
	 *
	 * @param WC_Order $order
	 * @param array    $reasons slug => label
	 */
	private function handle_suspicious_order( $order, $reasons ) {
		$monitor = WCAF_Helpers::is_monitor_mode( $this->options );
		$labels  = array_values( $reasons );
		// A link to an earlier fraud order is circumstantial (a shared drop
		// address, a shared mobile-carrier IP). Like gateway verdicts it never
		// reports the IP to AbuseIPDB on its own; the anchor already did if it
		// deserved it, and public reports cannot be taken back.
		$link_slugs = [ 'linked_fraud' => true, 'linked_gateway_fraud' => true, self::LINKED_IP_REVIEW_SLUG => true ];
		$link_only  = empty( array_diff_key( $reasons, $link_slugs ) );
		$report_ip  = ! $link_only;
		// A successful order whose only indicator is an IP shared with a fraud
		// order keeps its status in every mode: flagged for the merchant to
		// look at, never cancelled.
		$review_only = [ self::LINKED_IP_REVIEW_SLUG ] === array_keys( $reasons );
		// An order whose ONLY reason is a link to a Stripe verdict inherits the
		// Stripe status ("Cancelled by Stripe"), not "Auto Cancelled". The
		// verdict is still Stripe's, and the paid path skips Stripe anchors; as
		// a plugin status it would anchor the customer's next, paid attempt and
		// cancel a captured sale (seen live: Radar block, failed retry linked to
		// it, paid third attempt linked to the retry).
		$status = [ 'linked_gateway_fraud' ] === array_keys( $reasons )
			? WCAF_Order_Status::STRIPE_STATUS_SLUG
			: WCAF_Order_Status::STATUS_SLUG;
		if ( $monitor || $review_only ) {
			WCAF_Order_Status::flag_for_review( $order, $labels, ! $monitor );
			WCAF_Stats::bump( 'monitor_flagged' );
		} else {
			// $link_only: recorded on the order so it cannot anchor another one.
			WCAF_Order_Status::mark_as_fraud( $order, $labels, $report_ip, $status, $link_only );
		}
		foreach ( array_keys( $reasons ) as $slug ) {
			WCAF_Stats::bump( 'reason:' . $slug );
		}
		WCAF_Email_Alerts::send_alert( $order, $labels, $this->options, $monitor || $review_only );
		do_action( 'wcaf_suspicious_order_detected', $order, $labels, $monitor || $review_only );
	}
}
