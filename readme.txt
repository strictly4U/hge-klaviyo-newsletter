=== HgE Automated Post Campaigns for Klaviyo ===
Contributors: hge321
Tags: klaviyo, campaigns, newsletter, automation, email marketing
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 3.0.17
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatically send a Klaviyo email campaign from a tagged WordPress post. Built-in HTML template, list selection, secure JSON feeds.

== Trademark Notice ==

Klaviyo® is a registered trademark of Klaviyo Inc. This plugin is an independent integration developed by HgE and is not affiliated with, endorsed by, or sponsored by Klaviyo Inc.

== Description ==

When a WordPress post tagged with a configured slug (default: `newsletter`) is published, the plugin queues a background job that creates a Klaviyo campaign and launches a send-job — fully automatic, no manual steps.

**Features**

* **Tag-based newsletter rules** — each rule maps a post tag to the Klaviyo lists and segments that receive the campaign (up to 50 rules; card order = priority)
* Included **and excluded** lists or segments per rule, selectable from the Settings tab (loaded from your Klaviyo account), up to Klaviyo's limit of 15 per campaign
* Optional reply-to override (the from address and from label come from the Klaviyo account default sender — no hardcoding)
* Cooldown between sends, applied **per rule** (default 12h, configurable, 0 to disable)
* Configurable UTM tags on the article link
* Background dispatching through Action Scheduler when it is available (it ships with WooCommerce), WP-Cron otherwise — WooCommerce is **not** required
* Built-in HTML email template (Outlook + dark-mode hardened) with configurable button text, button colours and footer text
* Idempotent — duplicate-send prevention (sent meta, queue dedup, atomic post-meta lock, campaign-id check stored as soon as the campaign exists, dispatch-time re-validation)
* ASCII-safe subject (diacritics stripped, max 60 chars by default)
* Smart Sending OFF for full-list delivery
* Tools page (Tools → Klaviyo Newsletter) with a Settings tab and an optional Status tab (debug mode)
* Per-post meta box on the editor screen ("Send now", status, reset)
* Secure JSON feed endpoints for Klaviyo Web Feeds: `/feed/klaviyo.json` (latest articles, 5-min cache) and `/feed/klaviyo-current.json?name=<feed>` (the article that triggered the latest campaign of a rule) — use them in any Klaviyo template
* Token authentication on feed endpoints (constant-time `hash_equals`)
* Friendly admin notices for Klaviyo API failures (HTTP 401 / 403 / 429 / 5xx / network)
* Low-resource mode: a setting (and the `HGE_KLAVIYO_NL_DISABLE_BACKGROUND` constant) turns off the background cache refresh
* Developer hooks to extend rules, settings, the post meta box and the dispatch (see `docs/HOOKS.md` in the source repository)

== Requirements ==

* WordPress 6.0 or higher
* PHP 8.0 or higher
* WooCommerce is optional. When it (or another plugin bundling Action Scheduler) is active, jobs run through Action Scheduler; otherwise through WP-Cron.
* A Klaviyo account with a Private API key (scopes required: `campaigns:write`, `templates:write`, `lists:read`, `segments:read`)

== Installation ==

1. Upload the `hge-automated-post-campaigns-for-klaviyo` folder to `/wp-content/plugins/` or install via the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** menu.
3. Navigate to **Tools → Klaviyo Newsletter → Settings** and fill in the **General settings** section:
   * **Klaviyo API Key** — the Private API key from your Klaviyo account.
   * The **Feed token** (used by the JSON feeds) is generated automatically on the first save.
   * (Optional) **Reply-to** — override the Klaviyo account default reply-to.
   * **Minimum interval between sends** — cooldown in hours (default 12, 0 to disable), applied per rule.
   * (Optional) **Email appearance** — button text, button colour, button text colour and footer text of the built-in email.
4. In the **Newsletter rules** section, configure at least one rule:
   * **Trigger tag** — tag slug that triggers this rule (default: `newsletter`).
   * **Recipient list(s)** — Klaviyo lists or segments for the campaign audience.
   * **Excluded list(s)** — Klaviyo lists or segments to subtract from the audience (optional).
   * **Web Feed name** — optional; the rule's feed URL to paste into Klaviyo → Settings → Web Feeds.
5. Tag posts with the configured slug to trigger newsletter campaigns automatically. First matching rule wins (rules evaluated in card order). The plugin uses Klaviyo's account default sender for the from address and label.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. If Action Scheduler is available (WooCommerce and several other plugins ship it), campaigns are dispatched through it; otherwise the plugin uses WP-Cron. Tools → Klaviyo Newsletter → Status shows which queue is in use.

= Does this work with DISABLE_WP_CRON? =

With Action Scheduler, yes: it runs through its own loopback queue runner. Without Action Scheduler the plugin uses WP-Cron, so when `DISABLE_WP_CRON` is set your server must call `wp-cron.php` on a schedule (a cron job every 5 minutes is typical) — otherwise campaigns wait until it runs.

= Can I change how the email looks? =

Yes. Settings → General settings → **Email appearance** sets the button text, the button and button text colours, and the footer text shown before the unsubscribe link. The defaults are "Read the article" (empty text field), a red button (`#c8102e`) with white text, and the site name in the footer (empty footer field). For a completely different layout, use your own Klaviyo template through the Pro add-on; developers can also adjust the built-in look through the `hge_klaviyo_nl_email_look` filter.

= Can I preview a campaign before it is sent? =

The campaign is created and sent in Klaviyo, so you can see every sent campaign (and its email) in Klaviyo → Campaigns. To test, create a rule that sends to a Klaviyo list containing only your own address and publish a post with that rule's tag.

= What happens if I edit a post after it was sent? =

Nothing is sent again. Each post is sent at most once; the meta box on the editor screen shows the campaign id and the send time. Use "Reset status" in the meta box only if you really want the post to be sent again.

= Which post types are supported? =

Standard posts (`post`) with tags. Pages and custom post types are not sent.

= Will publishing many posts at once spam my list? =

No. The cooldown chains sends sequentially: 5 quick publications result in sends spaced at the configured interval (default 12h).

= How do I prevent duplicate sends? =

Several protection layers: post meta `_klaviyo_campaign_sent`, queue dedup, atomic post-meta lock, campaign-id check (stored as soon as the campaign exists), re-validation at dispatch.

= Where does the from email and from label come from? =

Klaviyo's account default sender. The plugin no longer hardcodes these; you configure them in your Klaviyo account (Settings → Brand). Override the reply-to address in the plugin's Settings tab if needed.

= Can I migrate from a wp-config-based v1.x setup? =

Yes. On activation the plugin migrates `KLAVIYO_API_PRIVATE_KEY`, `KLAVIYO_NEWSLETTER_LIST_ID`, `KLAVIYO_FEED_TOKEN`, etc. from `wp-config.php` constants into the database options. The constants are kept as a read-only fallback. After confirming Settings shows the migrated values, you may remove them from `wp-config.php` manually.

= Can I send to multiple lists? =

Yes. Each rule can include and exclude several lists or segments — up to 15 combined, Klaviyo's per-campaign limit.

= Can I have multiple rules (different tags → different lists)? =

Yes, up to 50 rules. The first rule (in card order) whose tag is on the post is used, and each rule has its own cooldown.

= Why does my admin show a HTTP 401 / 403 / 429 error blob from Klaviyo? =

Raw Klaviyo API errors are translated into short admin notices with action steps. The full raw error is still recorded in `wp-content/debug.log` if `WP_DEBUG_LOG` is on.

= The campaign was not sent. Where do I look? =

1. The meta box on the post shows the status and the last error.
2. Tools → Klaviyo Newsletter → Status (turn on Debug mode in Settings) shows the configuration, the queue in use and the active rules.
3. With WooCommerce, detailed entries are in WooCommerce → Status → Logs (source `hge-klaviyo`); without it, in the PHP error log.
4. Check that the API key has the scopes `campaigns:write`, `templates:write`, `lists:read`, `segments:read`.

= Is there a Pro version? =

An optional add-on adds retries with back-off, a dispatch log, your own Klaviyo templates, per-post overrides and more. Everything described on this page works without it, with no limits on rules or lists.

== Screenshots ==

1. Settings → General settings: Klaviyo API key, reply-to, cooldown, UTM tags and email appearance.
2. Settings → Newsletter rules: one card per trigger tag with the included and excluded Klaviyo lists or segments.
3. The meta box on the post editor screen: status, campaign id and "Send now".
4. The built-in email as received (title, featured image, excerpt, button, footer with unsubscribe link).
5. Status tab (debug mode): code version, configuration check, queue in use and active rules.

== Privacy ==

The plugin does not collect personal data. Subscribers are managed entirely in your Klaviyo account; the plugin only sends the content of your published posts to Klaviyo (see External services).

== External services ==

This plugin connects to the **Klaviyo API** (`https://a.klaviyo.com`), operated by Klaviyo, Inc. It is required: the plugin's purpose is to create and send Klaviyo email campaigns. Every request is authenticated with the Klaviyo Private API key you enter in Settings (sent in the `Authorization` header over HTTPS).

What is sent, and when:

* **When a post matching a rule is published** (or you click "Send now"): the post title, excerpt, featured image URL and post URL (with UTM tags) inside the generated email template; the campaign name and subject (derived from the post title); the Klaviyo list / segment IDs of the matching rule; the reply-to address, if you set one; and, when the cooldown applies, the scheduled send time. Endpoints: `/api/templates/`, `/api/campaigns/`, `/api/campaign-message-assign-template/`, `/api/campaign-send-jobs/`.
* **When you open the plugin's Settings page**, and in a short background refresh for up to 24 hours afterwards (can be turned off in Settings): read-only requests that load your Klaviyo lists and segments (`/api/lists/`, `/api/segments/`) to fill the rule dropdowns. Only the API key is sent.

No visitor or customer data is sent by the plugin. If you paste a feed URL into Klaviyo → Web Feeds, Klaviyo's servers fetch that URL from your site; the feed contains published post data only and requires the feed token.

Klaviyo terms of service: https://www.klaviyo.com/legal/terms-of-service
Klaviyo privacy notice: https://www.klaviyo.com/legal/privacy-notice

== Changelog ==

= 3.0.17 =
* First release on WordPress.org.
* Tag-based newsletter rules (up to 50), included and excluded Klaviyo lists or segments per rule (up to 15, the Klaviyo per-campaign limit), per-rule cooldown, configurable UTM tags, built-in HTML email template, secure JSON feeds for Klaviyo Web Feeds.
* Duplicate-send protection: the Klaviyo campaign id is stored as soon as the campaign exists, so a timeout on the send call can never lead to a second campaign.
* Fast Settings page: Klaviyo lists and segments are cached and refreshed in the background; "Reload from Klaviyo" refreshes them on demand.
* WooCommerce is optional: jobs run through Action Scheduler when available, WP-Cron otherwise.
* Email appearance settings: button text, button colour, button text colour, footer text.
* Developer hooks for rules, settings, the post meta box and the dispatch (documented in docs/HOOKS.md in the source repository).

= Earlier versions =
Released privately before the first WordPress.org release (3.0.17).
