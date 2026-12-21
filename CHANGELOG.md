# Changelog

All notable changes to **WC Antifraud** will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.13.3] - 2026-12-21

### Fixed
- Stronger safeguards for the automatic IP rules, especially behind shared networks and proxies.

## [1.13.2] - 2026-12-20

### Fixed
- **A shared IP address alone could cancel a paid order.** The linked-fraud rule took the first fraud order that matched and cancelled on an IP match inside one hour. On a successful order an IP match is now only flagged for review, in both modes, with the status left unchanged. A match by email or ship-to address still cancels, and it now wins over an IP match on a newer fraud order. Failed orders are handled as before.
- **Orders marked only because of a link could link further orders.** Such an order is now recorded with the fraud source `link` (or `stripe-link`) and is never used as the known-fraud side of a later match. Orders marked before this release keep their old source and can still link until they age out of the lookback period.
- **Stripe fraud verdicts ignored Monitor mode.** In Monitor mode a Radar block or issuer fraud decline now records the decline note and panel, flags the order for review once, and leaves the status alone.
- **A late Stripe failure event could cancel a paid order.** When an older failed-payment event arrived after the customer had retried successfully, the order went to Cancelled by Stripe with its paid date intact. The verdict is now applied only to an order that is still unpaid and pending or failed, judged from its stored state. A paid, on-hold, refunded or merchant-released order keeps its status; the decline detail is still recorded, with a note saying the signal was not acted on.
- **The repeated-failure limit could ban an address that was not over the limit.** A session over the limit is still refused, but the IP is banned only when the IP's own count is over the limit.
- **Carrier-grade NAT addresses could be banned or reported.** Temporary bans, AbuseIPDB reports and the "Block this customer" action now share one public-address rule that excludes `100.64.0.0/10`.

### Changed
- **`wcaf_suspicious_order_detected`: the third argument now means "flagged for review, status unchanged".** It is `true` for every Monitor-mode detection, as before, and now also in Block mode for a paid order whose only indicator is a shared IP address. `false` still means the order was moved to a fraud status.
- The Activity Log label "Flagged (monitor)" is now "Flagged for review".

Tests in `wcaf-test-audit.php` (45 checks) and `wcaf-test-monitor.php` (13), on the posts store and under HPOS.

## [1.13.1] - 2026-11-20

### Fixed
- **Different streets in Indic, Thai or Arabic script could match as the same ship-to address.** The address key kept letters and digits but stripped combining marks, which carry the vowels in those scripts, so गांधी मार्ग and गंधी मार्ग, or कमल नगर and कमला नगर, reduced to the same key, and a paid order sharing only the postcode with a fraud order elsewhere could be cancelled. Combining marks are now kept, and the text is NFC-normalized first so the same street typed in composed or decomposed form still matches.
- **Two flats on the same street matched as the same address.** Only address line 1 and the postcode were compared, so where the house or flat number sits in line 2 (common in Russia and Eastern Europe), neighbors matched. Line 2 is now part of the key, in the anchor query too, on both stores.

Tests in section 8c2 of `wcaf-test.php`, on the posts store and under HPOS.

## [1.13.0] - 2026-11-20

### Fixed
- **A bot could choose the IP address its orders were judged and reported by.** Post-payment rules read WooCommerce's stored customer IP, which WooCommerce takes from the `X-Real-IP` or `X-Forwarded-For` header of whoever sends one. A bot could put an innocent address there and have it counted by the decline limit, linked to fraud, or reported to AbuseIPDB. The plugin now records the address its own trusted-proxy resolver derived from the customer's request (order meta `_wcaf_client_ip`, set when a checkout or Store API order is created and again at checkout), the same address the pre-payment checks use, and every rule that counts against an address uses only that: blacklisted IP, IP repeat, IP link, the decline counter, and AbuseIPDB. Orders placed before 1.13.0 carry no recorded address and are not judged or reported by IP; the allowlist exemption and the IP shown to the merchant fall back to WooCommerce's value for them. Alert emails show both addresses when they differ. Verified end to end with a Store API checkout carrying a forged `X-Real-IP`.
- **Headless checkouts with a valid Cart-Token were refused by REST hardening.** WooCommerce accepts a valid Store API `Cart-Token` in place of the nonce, and the token is signed by the store and handed out by `GET /wc/store/v1/cart` exactly like the nonce. A Store API request with a valid token now passes; a tampered token, a token on `/wc/v3/orders`, and a banned IP are still refused.
- **Only the first failed Stripe payment on an order was recorded.** A later attempt on the same order, such as a Radar block after an ordinary decline, was ignored. Each attempt is now recorded once, keyed by its charge (order meta `_wcaf_stripe_decline_attempts`), the panel shows the latest one, and a later fraud signal marks the order. Orders recorded before 1.13.0 keep their stored attempt and are not recorded twice.
- **Shop managers could open the settings but not save them.** The form now saves with `manage_woocommerce`, the capability the menu already required.
- **A failed telemetry deletion could not be retried.** Reports still stop at once, but the install ID is kept as deletion-pending (option `wcaf_telemetry_delete_pending`) and the request is retried by the daily run and from a "Retry the deletion" link under Privacy until the receiver confirms.

Tests in section 8d of `wcaf-test.php`, on the posts store and under HPOS. All test scripts now block `wp_mail`.

## [1.12.4] - 2026-11-20

### Fixed
- **A refunded Stripe verdict could cancel the customer's paid retry.** The Linked to Known Fraud rule recognized a Stripe verdict only by its "Cancelled by Stripe" status, and a refund replaces the status while the fraud flag stays, so the refunded order then anchored paid orders like one of the plugin's own detections. Every fraud mark now records who issued the verdict (order meta `_wcaf_fraud_source`, `stripe` or `plugin`), and an order marked before 1.12.4 gets it at the moment it is refunded. Refunded plugin detections still anchor.
- **A fraud order placed later could cancel an earlier paid order.** The anchor query bounded only the start of the look-back window, and a paid order is analyzed again when it moves to Completed, so it could be linked to fraud from weeks after it. Anchors now have to be created no later than the analyzed order was paid (or created, when unpaid).
- **Two different non-Latin streets with the same postcode matched as the same ship-to address.** The address key kept only `a-z0-9`, so a Cyrillic, Greek or CJK street was stripped to nothing and the postcode alone matched. The key now keeps letters and digits of any script, folds Latin accents (Müller = Muller), and needs at least 4 characters of street on its own.
- **The optional proxy rule judged the wrong request.** It read the proxy headers of whatever request ran the analysis, usually a gateway webhook or an admin status change. The signal is now captured from the customer's checkout request (order meta `_wcaf_proxy_seen`, classic and Block Checkout) and read from the order. Orders placed before 1.12.4 carry no marker and are not judged on it.
- **The suspicious-amount cart rule ignored the IP allowlist.** Allowlisted addresses are now exempt, like every other rule.

Tests in section 8c of `wcaf-test.php`, run on the posts store and under HPOS.

## [1.12.3] - 2026-10-28

### Fixed
- **A customer whose card Stripe Radar blocked lost a paid order two attempts later.** The paid-order path of the Linked to Known Fraud rule skips "Cancelled by Stripe" anchors on purpose, so a real customer blocked by Radar can pay another way. But a failed retry linked to that Stripe verdict was marked "Auto Cancelled", a plugin status, and the customer's third, successful attempt was then linked to the retry and cancelled with the charge captured (live store, 2026-10-27: Radar block at 22:49, failed retry at 22:50, paid order at 22:52 cancelled, 343 EUR). An order whose only reason is a link to a Stripe verdict, directly or through such a chain, now gets the "Cancelled by Stripe" status itself (reason slug `linked_gateway_fraud`, same note text, same no-AbuseIPDB rule), so it can never anchor a paid order. Links to the plugin's own detections and manual marks are unchanged. Tests in section 8b.

### Changed
- The client address is resolved from the five server variables the resolver reads (`WCAF_IP_Resolver::SERVER_KEYS`), each through `sanitize_text_field()`, instead of the whole `$_SERVER`. Same change as Bot Storm Radar's shared copy.
- Client address resolution moved into `WCAF_IP_Resolver`, a class with no WordPress dependency that takes the server variables and a trust configuration (Cloudflare ranges, declared proxies, the forwarding switch). `WCAF_Client_IP::resolve()` calls it with the options, and `WCAF_Client_IP::trust_config()` returns that configuration. It is the same class Bot Storm Radar uses (`BSR_IP_Resolver`), so the shared code now lives in one self-contained file per plugin. Declared proxies are still read one per line. No behavior change.

## [1.12.2] - 2026-09-28

### Fixed
- **Fatal error on the Activity Log and Reports tabs with WooCommerce deactivated.** The Antifraud menu stayed registered when WooCommerce was inactive, and both tabs crashed on `wc_get_order()`. The admin screens and the custom order statuses now load only when WooCommerce is active, the same condition the rest of the plugin already used; the "requires WooCommerce" notice still shows, and updates still arrive. Found during QA by @szczepaniakmateusz59-del. (#13)

## [1.12.1] - 2026-09-25

### Fixed
- **A released order was cancelled again the moment it was released.** Moving an Auto Cancelled order back to Processing (or Completed, or On hold) fired that status's hook, the post-payment analysis ran again, found the same reason, and cancelled the order in the same second. WooCommerce fires the new status's hook before `woocommerce_order_status_changed`, so the analysis now also skips any order that still carries the persistent fraud flag, and the transition out of a fraud status marks the order as released (`_wcaf_released`) so no later status change judges it again. The release also clears the fraud flag, so the order loses its Fraud badge. A refund still keeps the fraud designation, as before.
- **The Store API bot rule cancelled a real, paid order.** The rule treated every Store API order without WooCommerce Order Attribution data as a bot posting straight to the API. Attribution is written by JavaScript in the customer's browser, and a real customer whose browser blocked it (ad blocker, strict tracking protection) came through the checkout page, paid, and was auto-cancelled on a live store, 1 order in over 1,000. The plugin now records server-side, in the WooCommerce session, that the checkout page was rendered, and copies that onto the order at checkout (`_wcaf_checkout_seen`, Store API and classic checkout). "Store API Bot Order (no checkout session)" fires only when the order has no attribution and its session never rendered the checkout page; the optional Unknown Origin rule uses the same test. Orders posted straight to the API are caught exactly as before. A checkout page served from a full-page cache sets no marker, which leaves those orders judged as in 1.12.0.

## [1.12.0] - 2026-09-10

### Added
- **Classic checkout lock.** A store whose checkout page renders the Block Checkout submits every order through the Store API, yet WooCommerce keeps the classic checkout's AJAX endpoints registered. A card-testing bot used exactly that legacy flow against a Block Checkout store on 2026-09-10: find the checkout page, post `wc-ajax=update_order_review`, run the card through the gateway's classic card fields, post `wc-ajax=checkout`, 59 stolen cards in 50 minutes, each from a fresh IP, so no per-IP or per-session rule could see a second attempt. Six days of access logs before it held not one request to those endpoints from a customer. The new rule (Detection Rules > Checkout Surface) answers `wc-ajax=checkout`, `wc-ajax=update_order_review` and their admin-ajax forms with HTTP 403 before any order is created or any gateway contacted, engages only while the Block Checkout is detected (WooCommerce's own `CartCheckoutUtils::is_checkout_block_default()`, so block themes are covered), lets allowlisted IPs pass, counts refusals as `refused:classic_checkout` on the Reports tab, and emails the alert recipients at most once an hour with the number of refusals since the previous mail. Customer-facing text via the `wcaf_classic_lock_message` filter. On by default for new installs; the one-time option upgrade (`wcaf_options_schema_version` = 2) pins it off on existing installs, which keep their behavior until the merchant turns it on.

## [1.11.0] - 2026-09-05

### Changed
- **New installs start in Monitor mode.** The settings screen and README already told new stores to begin there, but activation defaulted to Block, so a fresh install with the default rules could move genuine orders into a fraud status before the merchant had seen a single detection. Existing stores keep the mode they had: a one-time upgrade step (`wcaf_options_schema_version` = 1, run on init and before activation merges defaults) pins `detection_mode` to Block on any install whose stored options never carried the key, because only saving the Detection tab writes it. (#7)

## [1.10.0] - 2026-09-05

First release assembled from reviewed Codex pull requests (#2, #3, #4, #5, #6, #8).

### Fixed
- **Fraud orders were invisible on the HPOS Orders list.** WooCommerce only stores a custom status with the `wc-` prefix when the prefixed name is a registered post status, and the HPOS list only shows statuses that are both in `wc_order_statuses()` and registered, so the plugin's unprefixed registration hid every fraud order there. The statuses are now registered and stored as `wc-fraud-auto` ("Auto Cancelled") and `wc-fraud-stripe` ("Cancelled by Stripe"), within the 20-character status limit. A one-time migration on the first request after updating rewrites the old `fraud-auto-cancelled` / `fraud-stripe` values in `wp_posts` and, when present, the HPOS tables, backfills the persistent fraud flag, and clears the caches; it uses direct SQL, so no status-change hooks, notes, or emails fire. The combined "Fraud" view now exists on the HPOS list as well, the Activity Log and Reports read whichever order store is authoritative, refunded fraud orders count in the Reports totals, and alert emails link to the HPOS-aware edit screen. The usage-report counter key moves from `marked:fraud-auto-cancelled` to `marked:fraud-auto`. (#5)
- **REST hardening no longer trusts credential-like input.** A `consumer_key` parameter or an `Authorization` header used to skip the plugin's gate by mere presence. Only a request WooCommerce has actually authenticated as a user with `manage_woocommerce`, or one carrying a valid Store API nonce, passes now. WooCommerce's own permission check already refused fake credentials, so the change hardens the plugin's layer rather than closing an order-creation hole. API keys owned by users without `manage_woocommerce` are now refused by the gate. (#3)
- **Repeated payment failures are counted over a true rolling 24 hours.** Each failure keeps its own timestamp and drops out on its own; before, the whole cluster lived on as long as the latest failure was under a day old, so one failure every 23 hours accumulated forever. Existing clusters keep their count for one more window from their last failure. (#4)
- **IP repeat tracking no longer grows without bound.** Each IP now has its own expiring transient instead of one ever-growing option that was rewritten on every order; the old `wcaf_ip_store` option is removed on first use. The window and threshold are clamped to the bounds the settings screen already enforces. (#6)
- **Post-payment rules never fall back to the request IP.** An order without a stored customer IP now yields no IP at all instead of the current request's, which inside a gateway webhook or an admin action was the gateway's or the admin's address. (#6)
- **`wcaf_suspicious_order_detected` always receives three arguments.** Stripe verdicts passed two; they now pass `false` as the monitor flag. (#8)

### Changed
- Every outbound request (GitHub release check, Cloudflare range refresh, usage reports, AbuseIPDB) sends a `WC-Antifraud/<version> WordPress/<version>` User-Agent. WordPress's default agent carries the site URL, which contradicted the usage-report promise. The README now separates the two automatic maintenance requests from the two opt-in data-sharing features and calls the usage reports pseudonymous, since the install ID persists. (#2)

## [1.9.0] - 2026-09-04

### Added
- **Linked to known fraud.** A new order is tied to an order already marked fraud in the last 30 days (Detection Rules > Linked to Known Fraud, look-back configurable, on by default) when the two share the billing email, the ship-to street and postcode (compared with spelling and punctuation stripped; the billing address stands in when the order has no shipping address), or the customer IP within an hour of each other. The same actor rarely stops at one attempt: a second card through another gateway seconds after a Radar block, or a new name and card a few hours on, shipping to the same address; without a gateway verdict on the retry, nothing tied those orders together. On a failed order (nothing charged) any fraud order can be the link, a Stripe verdict included. On a paid order only the plugin's own detections and manual marks count, never a Stripe verdict, because Radar occasionally blocks a real customer and that customer paying another way must keep the sale. Customer-facing paths only (classic checkout and Store API); admin, subscription, and imported orders are never linked. Orders marked by this rule alone are not reported to AbuseIPDB (the link is circumstantial and the anchor already reported if it deserved it). The order note names the earlier order and what was shared, reason slug `linked_fraud`.
- `WCAF_Order_Status::recent_fraud_anchors()`: recent fraud orders with the compared fields in one query, on the posts store or the HPOS tables.

## [1.8.0] - 2026-09-02

### Added
- **Opt-in anonymous usage reports.** Nothing is sent until an administrator answers the one-time question (admin notice with "Allow anonymous usage data" and "No thanks", also under Notifications > Privacy). A report goes out once a day from WP cron, never from a customer request, to `https://prowoos.com/wp-json/prowoos-telemetry/v1/report` (filter `wcaf_telemetry_endpoint`). It is keyed by a random install ID created at consent, never the site address, and contains: plugin, WordPress, WooCommerce, and PHP versions and the locale; whether HPOS, the Block Checkout, and Order Attribution are in use; which rules are on and the detection mode; whether Cloudflare or a proxy was detected and whether the legacy proxy mode is on; and the previous day's event counts. Never emails, IP addresses, order details, URLs, or user data. Withdrawing consent stops the reports and deletes the install ID; "Delete my data and stop" also asks the receiver to remove everything it holds for that ID. The Privacy section shows the last report's result and a "Send a report now" link. The full field list is in README.md under Privacy.
- **Daily event counters** (`wcaf_daily_stats`, 30 days, UTC): orders marked as fraud by status and by reason slug, monitor flags, checkouts refused pre-payment by reason, REST hardening blocks, repeated-failure alerts, auto-bans, bans lifted by hand, "Block this customer" uses, manual fraud marks, and fraud orders an admin moved back to a normal status (the false-positive signal). These feed the report and are available to the Reports tab without scanning orders.

### Changed
- Fraud reasons are now carried internally as slug => label pairs (`store_api_bot`, `unknown_origin`, `amount`, `blacklist_email`, `blocked_domain`, `blacklist_ip`, `blacklist_phone`, `proxy`, `ip_repeat`). Order notes, emails, and the `wcaf_suspicious_order_detected` hook still receive the translated labels as before.

## [1.7.0] - 2026-09-02

### Fixed
- **Client IP resolution no longer trusts forwarding headers from anyone.** Before this release the plugin read `CF-Connecting-IP`, `X-Real-IP`, `X-Forwarded-For`, or `Client-IP` from any request, so a bot could invent a fresh address per request to evade the IP blacklist and bans, get innocent addresses auto-banned, and feed fake diversity into the repeated-failure counters. Now the connecting address is the customer unless it belongs to a proxy the plugin trusts: Cloudflare (published ranges fetched daily by WP cron into `wcaf_cloudflare_ips`, with a bundled copy in `assets/data/cloudflare-ips.txt` as the fallback), a proxy on the same host (a private, link-local, loopback, or carrier-grade NAT connecting address cannot be an internet client, so the rightmost public `X-Forwarded-For` entry, then `X-Real-IP`, is the customer), or a proxy declared under Lists > Trusted Proxies. Managed hosts that front PHP with their own nginx or load balancer need no configuration.

### Added
- Lists > Trusted Proxies: declared proxy addresses (IPv4 and IPv6, CIDR), a diagnostic showing how the current request was resolved and by which rule, the Cloudflare range status with a Refresh link, and a clearly marked legacy switch that restores the old trust-everything behavior for a host with a public-address proxy the owner cannot yet identify.
- Detection of an undeclared public-address proxy: when admin requests keep arriving from one public address that carries a forwarding header naming another address, a notice offers one click to trust it or to dismiss it for 30 days. While it stays undeclared, the automatic IP-keyed rules (auto-ban, the repeated-failure IP key, the registration rate limit, IP repeat) are paused, because every customer would otherwise look like that one address and the first trip would lock all of them out. The explicit IP blacklist and allowlist, and every rule not keyed by IP, keep working throughout.
- IPv6 support in every IP list: allowlist, blacklist, trusted proxies, and CIDR matching (`WCAF_Helpers::ip_in_cidr()`).

### Changed
- The order's stored customer IP, which the post-payment rules and AbuseIPDB reporting use, still comes from WooCommerce's own resolution (`WC_Geolocation::get_ip_address()`), which trusts forwarding headers unconditionally. That is WooCommerce's behavior, not this plugin's, and is unchanged.

## [1.6.0] - 2026-09-02

### Added
- **Repeated payment failures (decline clustering).** Failed payments are counted per visitor over a rolling 24 hours, under two keys: the WooCommerce checkout session the order came from and the customer IP stored on the order. From 5 failures a non-dismissible admin notice appears on every admin screen, with a Clear link. Optionally (Detection Rules, "Refuse checkout after"), further checkouts from that visitor are refused before they reach the gateway, on both the classic checkout and the Block Checkout. Failures are counted, never orders: a trade counter placing many successful orders from one browser is not a card tester, a visitor whose cards keep declining is.
- **Temporary auto-ban.** When the failure limit refuses a checkout, the IP can be banned for a configurable number of minutes (default 60). Bans expire on their own, never apply to allowlisted, private, or invalid IPs, are enforced at checkout, on the REST/Store API order routes, and on registration, and are listed on the Lists tab with per-IP Unban and Lift-all links.
- **IP allowlist** (Lists tab, CIDR supported). Allowlisted IPs bypass every check, are never flagged in post-payment analysis, always pass REST hardening, are never banned, and their failed payments are not counted. For staging servers, headless front ends, and the merchant's own testing.
- **Bundled disposable-domain list.** Disposable email blocking now ships with 8,714 known throwaway domains from the public-domain (CC0) [disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains) project (`assets/data/disposable-domains.txt`), matched on the domain and its parent domains, plus the merchant's own additions. Before this release the rule only knew the domains typed into the settings box.
- **Monitor mode** (Detection Rules, "Detection mode"). Suspicious orders are flagged with a persistent `_wcaf_monitor_flag` meta, get an order note with the reasons, appear in the Activity Log and with a gray "Flagged" badge on the Orders list, and trigger the alert email, but their status is never changed and their IP is never reported to AbuseIPDB. For new installs and after rule changes. Pre-payment checks are unaffected.
- **Registration protection** (off by default). Sign-ups through the WordPress and WooCommerce registration forms are refused for banned or blacklisted IPs, for blacklisted or disposable email addresses (the latter when disposable blocking is on), and beyond a per-IP hourly limit (default 10). Allowlisted IPs skip every check.
- **"Block this customer (Antifraud)"** in the order-screen Actions dropdown: appends the order's billing email and public customer IP to the blacklists and notes what was added.
- **REST protection self-test** (Detection Rules, REST API Protection): one button sends a Store API checkout POST with no nonce at the store from the server and reports whether WC Antifraud's REST hardening, WooCommerce's own check, or nothing stopped it. No order is created.
- Pre-payment checks (blacklists, bans, failure limit) now also run on the **Block Checkout** through the Store API, via `woocommerce_store_api_checkout_update_order_from_request` and a `RouteException`. Before this release the blacklists only blocked the classic checkout pre-payment; Block Checkout orders were caught post-payment.
- New hook `wcaf_ip_auto_banned( $ip, $reason )`. `wcaf_suspicious_order_detected` gains a third argument, `$monitor` (bool).

### Changed
- Post-payment analysis now judges an order by the customer IP **stored on the order**, not by the IP of the request that happens to run the analysis. The paid-status and failed-status hooks frequently fire inside a Stripe or PayPal webhook, or an admin status change, where the request IP is the gateway's server or the admin's own address. With IP-repeat enabled that meant every webhook-confirmed order counted against the gateway's IP. The AbuseIPDB reporter already used the order IP; the fraud rules now do the same.
- REST hardening's rejection error code is now `wcaf_rest_forbidden` (was `rest_forbidden`), so the self-test and log readers can tell it apart from core's.
- The "Blacklists" tab is now "Lists" (it holds the allowlist, the blacklists, and the active bans). The IP repeat-order rule's description now says plainly that it counts successful orders too and points at the failure rule as the better card-testing signal.
- Fraud alert emails include the customer IP.

## [1.5.1] - 2026-08-17

### Fixed
- On stores where WooCommerce's Order Attribution feature is turned off, no order carries `_wc_order_attribution_source_type`, so the unknown-origin rule and the Store API bot check flagged every genuine order as fraud (auto-cancelled, downloads revoked). Both rules are now skipped when the feature is off, and the settings screen shows a red note next to "Unknown origin blocking" explaining that the rule is inactive until Order Attribution is enabled (WooCommerce > Settings > Advanced > Features).

## [1.5.0] - 2026-07-22

### Added
- Single **Fraud** view on the Orders list covering every order the plugin treats as fraud, whichever gateway produced the verdict: both fraud statuses plus any order still carrying the persistent fraud flag. That last part matters, because refunding a fraud order relabels it Refunded and it disappears from the status filters, which is exactly when you most want to still see it.

### Changed
- The "Auto Cancelled" and "Cancelled by Stripe" filter links have been removed from the Orders list. Both are now folded into the single Fraud view. The statuses themselves are unchanged: they keep their labels on the order and in the status dropdown, and the badge column still tells the sources apart, red "Fraud" for the plugin's own detections and blurple "Fraud (Stripe)" for gateway verdicts.
- Stores running HPOS keep the two per-status links, since the combined view is built on a `posts_where` clause that the HPOS orders table does not run through.

## [1.4.0] - 2026-07-11

### Added
- Stripe decline intelligence: every failed Stripe payment now gets a structured decline record (`_wcaf_stripe_decline` meta), a plain-English order note, and a prominent "Stripe decline" panel on the order edit screen showing the verdict, risk level, Radar rule, decline code, card details, and a "Review it in the Stripe Dashboard" link to the exact payment.
- New "Cancelled by Stripe" order status (slug `fraud-stripe`): orders whose payment Stripe blocks as fraudulent (Radar block, or issuer decline codes fraudulent / stolen_card / lost_card / pickup_card / merchant_blacklist) are automatically moved to it. Toggle in Detection Rules under Gateway Fraud Signals, on by default; the decline record and panel are written regardless of the toggle.
- Stripe-detected fraud shows a distinct blurple "Fraud (Stripe)" badge in the Fraud column (own detections stay red), and its own filter link on the Orders list.

### Changed
- Status labels renamed: "Fraud — Auto Cancelled" is now "Auto Cancelled" and the new status reads "Cancelled by Stripe". Slugs are unchanged, so existing orders are unaffected; the fraud designation lives in the badge column.
- `mark_as_fraud()` accepts `$report_ip` and `$status` arguments. Stripe-verdict markings never report to AbuseIPDB: a Radar block can false-positive on a real customer, and AbuseIPDB reports are public and irreversible, unlike the order status.

### Fixed
- Documented hard constraint: custom order status slugs must be 20 characters or fewer (`wp_posts.post_status` is varchar(20)); longer slugs fail to persist silently while WooCommerce carries on.

## [1.3.0] - 2026-07-02

### Added
- AbuseIPDB reporting: the IP behind every order marked as fraud (automatic detection or manual bulk action) is reported to the [AbuseIPDB](https://www.abuseipdb.com/) community database with categories Fraud Orders + Web App Attack, so other stores and firewalls consuming AbuseIPDB blocklists can block the same attackers.
- Opt-in via the settings form at the bottom of the Reports tab: enable toggle + API key field (free tier allows 1,000 reports/day). Reports contain only the IP, the detection reasons, and the order timestamp — never customer PII.
- Safety rails per AbuseIPDB API rules: one report per IP per 15 minutes, orders older than two months are skipped (the API rejects older timestamps), private/reserved IPs are never reported, and each order is reported at most once (`_wcaf_abuseipdb_reported` meta). A note with the returned abuse confidence score is added to the order.

## [1.2.0] - 2026-07-01

### Added
- Optional "Flag all unknown-origin orders as fraud" rule (`enable_unknown_origin`): extends empty-attribution detection to classic-checkout orders, not just the Store API. Scoped to customer-facing paths only — admin/manual, subscription, and API-integration orders are never flagged.
- "Change status to Fraud" bulk action on the Orders list (classic + HPOS).
- Persistent fraud flag (`_wcaf_is_fraud`) and a "Fraud" badge column, so an order still shows as fraud after a refund relabels it to Refunded.

### Changed
- Re-wire the previously inert `enable_unknown_origin` setting to control the classic-checkout unknown-origin rule.
- Server-side post-payment detection: also hook `woocommerce_payment_complete` and the `processing`/`completed`/`on-hold` status transitions, so working-stolen-card orders that never render the thank-you page are still screened. `analyze_order_after_payment()` is now idempotent.
- Failed/cancelled analysis is created_via-aware: Store API orders get the full check set; classic-checkout orders are judged only on the unknown-origin signal (never amount/IP-repeat), so a genuine decline+retry can't be false-flagged.

## [1.1.2] - 2026-03-12

### Fixed
- Fix HTML entities in fraud alert emails — `&#36;` now renders as `$` in order total
- Add direct admin link to Order # line in fraud alert emails for quick access

## [1.1.0] - 2026-03-11

### Changed
- Replace unreliable "Unknown Origin" check with precise Store API bot detection
- Detect orders with `_created_via=store-api` and no WC attribution data
- Always-on check (no toggle) — eliminates false positives for legit customers

### Removed
- `enable_unknown_origin` setting dependency — no longer needed

## [1.0.5] - 2026-03-09

### Fixed
- Fix fraud order count showing 0 — custom post status was not being registered (nested `init` hook)
- Fix raw HTML in fraud alert emails — `get_formatted_order_total()` output now stripped to plain text

### Added
- "Fraud" filter link in WooCommerce orders list (works with both CPT and HPOS)

## [1.0.4] - 2026-03-09

### Fixed
- Re-enable strict nonce verification in REST API hardening (bots were sending fake nonces)
- Catch failed/cancelled orders for fraud analysis (bot card-testing orders always fail at payment)

### Added
- REST API hardening toggle in Detection Rules settings tab

## [1.0.3] - 2026-03-09

### Fixed
- Fix PHP 7.4 compatibility: replace str_ends_with() (PHP 8.0+) with substr() in GitHub updater

## [1.0.2] - 2026-03-09

### Added
- Plugin banner (772x250 + retina) and icon (128x128 + retina) for wp-admin update screen
- Banner/icon URLs served via GitHub updater `plugin_info()` and update transient

### Changed
- GitHub updater now includes `banners` and `icons` in plugin API responses

## [1.0.1] - 2026-03-09

### Fixed
- Remove pre-payment unknown origin check from checkout validation (caused false positives with cookie blockers, Safari ITP)
- Relax REST API nonce verification for Block Checkout Store API (WC does its own verification)

### Added
- Declare HPOS (`custom_order_tables`) and Block Checkout (`cart_checkout_blocks`) compatibility via `FeaturesUtil`

## [1.0.0] - 2026-03-09

### Added
- Initial release
- 8 fraud detection rules: unknown origin, suspicious amount, free email, IP repeat orders, proxy detection, email/IP/phone blacklists
- Checkout-time blocking for blacklisted emails, IPs, and phones
- REST API hardening — blocks unauthenticated order creation via WC REST/Store API
- Custom order status: "Fraud — Auto Cancelled"
- Email alerts with order details and fraud indicators
- IP tracking for repeat-order detection with automatic cleanup
- Tabbed settings UI: Detection Rules, Blacklists, Notifications, Activity Log, Reports
- Activity log with filterable order history
- Reports dashboard with fraud summary counts and top offenders
- CIDR notation support for IP blacklists
- Wildcard support for phone blacklists
- Customizable checkout block message via `wcaf_checkout_block_message` filter
- `wcaf_suspicious_order_detected` action hook for extensibility

---

## Version Numbering

This project uses [Semantic Versioning](https://semver.org/):

- **MAJOR** version for incompatible API changes
- **MINOR** version for backwards-compatible functionality additions
- **PATCH** version for backwards-compatible bug fixes
