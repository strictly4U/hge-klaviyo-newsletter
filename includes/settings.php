<?php
/**
 * Settings DB schema, sanitization, tag-rule helpers.
 *
 * Single option key: `hge_klaviyo_nl_settings` (autoload=false).
 *
 * Top-level shape:
 *   array(
 *     'api_key'             => string  (Klaviyo Private API key)
 *     'feed_token'          => string  (token for /feed/klaviyo*.json endpoints)
 *     'reply_to_email'      => string|''
 *     'min_interval_hours'  => int     (default: 12) — cooldown duration applied PER RULE
 *     'debug_mode'          => bool    (gates the Status tab visibility)
 *     'email_button_text'   => string  (built-in template button; '' = translated default)
 *     'email_button_color'  => string  (#rrggbb, default #c8102e)
 *     'email_button_text_color' => string (#rrggbb, default #ffffff)
 *     'email_footer_text'   => string  (footer label before the unsubscribe link; '' = site name)
 *     'tag_rules'           => array<int, array{
 *         tag_slug:          string,   // WordPress tag slug that triggers the rule
 *         included_list_ids: array,    // Klaviyo list / segment IDs
 *         excluded_list_ids: array,
 *         web_feed_name:     string,   // ?name= of /feed/klaviyo-current.json
 *         feed_filters:      array,
 *     }>
 *
 * Keys added by extensions (through the hge_klaviyo_nl_settings_defaults /
 * hge_klaviyo_nl_default_rule filters) are kept as stored when the extension
 * is not active, so its configuration survives a deactivation.
 *   )
 *
 * Per-rule cooldown timestamps are stored in a separate option `hge_klaviyo_last_send_at_by_slug`
 * keyed by the rule's tag_slug — independent timers per rule survive reorder.
 *
 * Limits (enforced by the sanitiser): up to HGE_KLAVIYO_NL_MAX_RULES rules and the
 * Klaviyo per-campaign limit of 15 included + excluded audiences per rule.
 *
 * @package HgE\KlaviyoNewsletter
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'HGE_KLAVIYO_NL_OPT_SETTINGS' ) ) {
    define( 'HGE_KLAVIYO_NL_OPT_SETTINGS',          'hge_klaviyo_nl_settings' );
    define( 'HGE_KLAVIYO_NL_OPT_LAST_SEND_BY_SLUG', 'hge_klaviyo_last_send_at_by_slug' );
}
if ( ! defined( 'HGE_KLAVIYO_NL_MAX_RULES' ) ) {
    define( 'HGE_KLAVIYO_NL_MAX_RULES', 50 );
}

if ( ! defined( 'HGE_KLAVIYO_NL_DEFAULT_BUTTON_COLOR' ) ) {
    define( 'HGE_KLAVIYO_NL_DEFAULT_BUTTON_COLOR', '#c8102e' );
    define( 'HGE_KLAVIYO_NL_DEFAULT_BUTTON_TEXT_COLOR', '#ffffff' );
}

// Pre-3.0 top-level keys (moved into tag_rules in 3.0.0) — dropped at read time.
const HGE_KLAVIYO_NL_LEGACY_KEYS = array( 'included_list_ids', 'excluded_list_ids', 'template_id', 'use_web_feed', 'web_feed_name' );

if ( ! function_exists( 'hge_klaviyo_nl_default_rule' ) ) {
    /**
     * Skeleton for a fresh empty rule.
     */
    function hge_klaviyo_nl_default_rule() {
        /**
         * @since 3.0.17 Filterable so extensions can add their own per-rule keys.
         */
        return apply_filters( 'hge_klaviyo_nl_default_rule', array(
            'tag_slug'          => '',
            'included_list_ids' => array(),
            'excluded_list_ids' => array(),
            // Default Web Feed name on fresh installs. Customers usually rename
            // this to match what's configured in Klaviyo → Settings → Web Feeds.
            'web_feed_name'     => 'newsletter_feed',
            // Per-feed content filters (since 3.0.14 / FcRapid1923-dvs).
            // Empty = no filter applied (matches the pre-3.0.14 behaviour).
            'feed_filters'      => array(
                'include_category_ids' => array(), // term IDs from 'category'
                'exclude_category_ids' => array(),
                'include_tag_ids'      => array(), // term IDs from 'post_tag'
                'exclude_tag_ids'      => array(),
                // Future-proofed: custom taxonomies addressed by taxonomy slug.
                //   'include_custom' => [ taxonomy_slug => [ term_id, ... ] ]
                //   'exclude_custom' => [ taxonomy_slug => [ term_id, ... ] ]
                'include_custom'       => array(),
                'exclude_custom'       => array(),
            ),
        ) );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_settings_defaults' ) ) {
    /**
     * @since 2.2.0  Filterable.
     * @since 3.0.0  Top-level list / template / web-feed keys removed (moved into tag_rules).
     */
    function hge_klaviyo_nl_settings_defaults() {
        $default_rule = hge_klaviyo_nl_default_rule();
        $default_rule['tag_slug'] = defined( 'HGE_KLAVIYO_NL_TAG_SLUG' ) ? HGE_KLAVIYO_NL_TAG_SLUG : 'newsletter';

        return apply_filters( 'hge_klaviyo_nl_settings_defaults', array(
            'api_key'            => '',
            'feed_token'         => '',
            'reply_to_email'     => '',
            'min_interval_hours' => 12,
            'debug_mode'         => false,
            // Dynamic UTM (since 3.0.15 / FcRapid1923-5a3).
            'utm_source'              => 'klaviyo',
            'utm_medium'              => 'email',
            'utm_campaign_use_slug'   => true,  // true = post slug; false = stable post-<id> token
            'utm_content_use_post_id' => false, // true = post id; false = "newsletter"
            // Kill switch (since 3.0.16 / FcRapid1923-lxe). Turns off
            // ALL non-dispatch background activity (API cache warmup). Campaign
            // dispatch + its retries keep working. Hosts can force it via the
            // HGE_KLAVIYO_NL_DISABLE_BACKGROUND constant in wp-config.php.
            'disable_background_jobs'  => false,
            // Built-in email template look (since 3.0.17). Empty text = default.
            'email_button_text'        => '',
            'email_button_color'       => HGE_KLAVIYO_NL_DEFAULT_BUTTON_COLOR,
            'email_button_text_color'  => HGE_KLAVIYO_NL_DEFAULT_BUTTON_TEXT_COLOR,
            'email_footer_text'        => '',
            'tag_rules'          => array( $default_rule ),
        ) );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_get_settings' ) ) {
    /**
     * @since 3.0.0  Legacy top-level keys from v2.x are dropped at read time.
     * @since 3.0.17 Keys that are not in the defaults (added by an extension) are
     *               kept, so an extension's configuration survives its deactivation.
     */
    function hge_klaviyo_nl_get_settings() {
        $stored = get_option( HGE_KLAVIYO_NL_OPT_SETTINGS, array() );
        if ( ! is_array( $stored ) ) {
            $stored = array();
        }
        $defaults = hge_klaviyo_nl_settings_defaults();
        $merged   = wp_parse_args( $stored, $defaults );

        // Drop legacy v2.x top-level keys (moved into tag_rules in 3.0.0).
        $merged = array_diff_key( $merged, array_flip( HGE_KLAVIYO_NL_LEGACY_KEYS ) );

        // Ensure `tag_rules` is always an array of fully-shaped rules
        if ( ! is_array( $merged['tag_rules'] ) || empty( $merged['tag_rules'] ) ) {
            $merged['tag_rules'] = $defaults['tag_rules'];
        } else {
            $skeleton = hge_klaviyo_nl_default_rule();
            $merged['tag_rules'] = array_map( static function ( $rule ) use ( $skeleton ) {
                if ( ! is_array( $rule ) ) {
                    return $skeleton;
                }
                return array_merge( $skeleton, $rule );
            }, array_values( $merged['tag_rules'] ) );
        }

        return $merged;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_get_setting' ) ) {
    function hge_klaviyo_nl_get_setting( $key, $fallback = null ) {
        $s = hge_klaviyo_nl_get_settings();
        return array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
    }
}

// =============================================================================
// Rules system helpers
// =============================================================================

if ( ! function_exists( 'hge_klaviyo_nl_max_rules' ) ) {
    /**
     * Maximum number of tag rules (a UI / sanity bound, not a plan limit).
     *
     * @since 3.0.0
     * @since 3.0.17 Same bound for every install (HGE_KLAVIYO_NL_MAX_RULES, default 50).
     * @return int
     */
    function hge_klaviyo_nl_max_rules() {
        return max( 1, (int) apply_filters( 'hge_klaviyo_nl_max_rules', HGE_KLAVIYO_NL_MAX_RULES ) );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_get_matching_rule' ) ) {
    /**
     * Find the first rule that matches a post, by priority (array order): the post
     * must carry the rule's tag and satisfy the rule's feed_filters.
     *
     * The resolved match passes through the `hge_klaviyo_nl_matching_rule` filter
     * before returning, so extensions / theme code can override the default
     * first-tag-wins behaviour (e.g., AND semantics, custom scoring, taxonomy
     * other than `post_tag`).
     *
     * @since 3.0.0
     * @param WP_Post $post
     * @return array|null  The matched rule (with `_rule_idx` and `_rule_tag_matched` keys appended) or null.
     */
    function hge_klaviyo_nl_get_matching_rule( $post ) {
        if ( ! ( $post instanceof WP_Post ) ) {
            return null;
        }
        $settings = hge_klaviyo_nl_get_settings();
        $rules    = is_array( $settings['tag_rules'] ?? null ) ? $settings['tag_rules'] : array();

        $matched = null;
        foreach ( $rules as $idx => $rule ) {
            $slug = (string) ( $rule['tag_slug'] ?? '' );
            if ( '' === $slug ) {
                continue;
            }
            $tags = array( trim( $slug ) );
            foreach ( $tags as $t ) {
                if ( has_tag( $t, $post ) ) {
                    // Per-feed content filters check (since 3.0.14 / FcRapid1923-dvs).
                    // A rule "matches" only when the post ALSO satisfies the rule's
                    // include/exclude category, tag, and custom-taxonomy filters.
                    // Empty filters = no constraint (legacy behaviour).
                    if ( ! hge_klaviyo_nl_post_matches_feed_filters( $post, $rule['feed_filters'] ?? array() ) ) {
                        if ( class_exists( 'HgE_Klaviyo_Logger' ) ) {
                            HgE_Klaviyo_Logger::log( 'Rule tag matched but feed_filters rejected the post', array(
                                'post_id'  => (int) $post->ID,
                                'rule_idx' => $idx,
                                'tag_slug' => $slug,
                                'matched_tag' => $t,
                            ) );
                        }
                        continue 2; // skip this rule entirely; try the next one
                    }
                    $rule['_rule_idx']         = $idx;
                    $rule['_rule_tag_matched'] = $t;
                    $matched                   = $rule;
                    break 2;
                }
            }
        }

        /**
         * Filter the resolved rule for a given post.
         *
         * @since 3.0.0
         * @param array|null $matched The matched rule array (with `_rule_idx`,
         *                            `_rule_tag_matched`) or null when no rule fires.
         * @param WP_Post    $post    The post being evaluated.
         * @param array      $rules   All configured rules (in priority order).
         */
        return apply_filters( 'hge_klaviyo_nl_matching_rule', $matched, $post, $rules );
    }
}

// =============================================================================
// Per-rule cooldown helpers
// =============================================================================

if ( ! function_exists( 'hge_klaviyo_nl_get_last_send_for_slug' ) ) {
    /**
     * Get the last-send timestamp for a given rule's tag_slug.
     * Returns 0 when no send was ever recorded for this slug.
     */
    function hge_klaviyo_nl_get_last_send_for_slug( $tag_slug ) {
        $by_slug = get_option( HGE_KLAVIYO_NL_OPT_LAST_SEND_BY_SLUG, array() );
        if ( ! is_array( $by_slug ) ) {
            return 0;
        }
        return isset( $by_slug[ $tag_slug ] ) ? (int) $by_slug[ $tag_slug ] : 0;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_set_last_send_for_slug' ) ) {
    /**
     * Persist the last-send timestamp for a given rule's tag_slug.
     */
    function hge_klaviyo_nl_set_last_send_for_slug( $tag_slug, $ts ) {
        $by_slug = get_option( HGE_KLAVIYO_NL_OPT_LAST_SEND_BY_SLUG, array() );
        if ( ! is_array( $by_slug ) ) {
            $by_slug = array();
        }
        $by_slug[ $tag_slug ] = (int) $ts;
        update_option( HGE_KLAVIYO_NL_OPT_LAST_SEND_BY_SLUG, $by_slug, false );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_compute_send_time_for_slug' ) ) {
    /**
     * Compute the next allowed send time for a given tag slug (per-rule cooldown).
     *
     * @return array{ mode: 'immediate'|'static_time', time: int }
     */
    function hge_klaviyo_nl_compute_send_time_for_slug( $tag_slug ) {
        $last     = hge_klaviyo_nl_get_last_send_for_slug( $tag_slug );
        $now      = time();
        $earliest = $last + hge_klaviyo_min_interval_seconds();

        if ( $earliest <= $now ) {
            return array( 'mode' => 'immediate', 'time' => $now );
        }
        // Klaviyo's `static` send strategy requires a datetime at least a few minutes in the future.
        // Note: `static_time` here is an INTERNAL plan-mode sentinel; the API value emitted by
        // the dispatcher is `method = static`.
        $time = max( $earliest, $now + 15 * MINUTE_IN_SECONDS );
        return array( 'mode' => 'static_time', 'time' => $time );
    }
}

// =============================================================================
// Sanitiser
// =============================================================================

if ( ! function_exists( 'hge_klaviyo_nl_sanitize_settings' ) ) {
    function hge_klaviyo_nl_sanitize_settings( $input ) {
        $out = hge_klaviyo_nl_settings_defaults();

        if ( isset( $input['api_key'] ) ) {
            $out['api_key'] = trim( sanitize_text_field( (string) $input['api_key'] ) );
        }
        if ( isset( $input['feed_token'] ) ) {
            $out['feed_token'] = trim( sanitize_text_field( (string) $input['feed_token'] ) );
        }
        // Auto-generate the feed token on first save when empty (since 3.0.8).
        // The token only ever needed to be user-supplied during the v1.x
        // wp-config era; with the Setări UI it's purely internal — used by
        // /feed/klaviyo*.json endpoints. Producing one automatically removes
        // a setup step and lets us hide the field behind debug_mode.
        if ( '' === ( $out['feed_token'] ?? '' ) ) {
            $out['feed_token'] = function_exists( 'wp_generate_password' )
                ? wp_generate_password( 64, false, false )
                : bin2hex( random_bytes( 32 ) );
        }
        if ( isset( $input['reply_to_email'] ) ) {
            $email = sanitize_email( (string) $input['reply_to_email'] );
            $out['reply_to_email'] = is_email( $email ) ? $email : '';
        }
        if ( isset( $input['min_interval_hours'] ) ) {
            $h = (int) $input['min_interval_hours'];
            $out['min_interval_hours'] = max( 0, min( 168, $h ) );
        }
        if ( isset( $input['debug_mode'] ) ) {
            $out['debug_mode'] = (bool) $input['debug_mode'];
        }
        // Kill switch (since 3.0.16 / FcRapid1923-lxe). Unchecked
        // checkbox is absent from POST → falls back to the default (false),
        // same semantics as debug_mode.
        if ( isset( $input['disable_background_jobs'] ) ) {
            $out['disable_background_jobs'] = (bool) $input['disable_background_jobs'];
        }

        // Dynamic UTM (since 3.0.15 / FcRapid1923-5a3).
        if ( isset( $input['utm_source'] ) ) {
            $v = trim( sanitize_text_field( (string) $input['utm_source'] ) );
            $out['utm_source'] = '' !== $v ? $v : 'klaviyo';
        }
        if ( isset( $input['utm_medium'] ) ) {
            $v = trim( sanitize_text_field( (string) $input['utm_medium'] ) );
            $out['utm_medium'] = '' !== $v ? $v : 'email';
        }
        $out['utm_campaign_use_slug']   = ! empty( $input['utm_campaign_use_slug'] );
        // Built-in email template look (since 3.0.17).
        if ( isset( $input['email_button_text'] ) ) {
            $out['email_button_text'] = mb_substr( trim( sanitize_text_field( (string) $input['email_button_text'] ) ), 0, 60 );
        }
        if ( isset( $input['email_footer_text'] ) ) {
            $out['email_footer_text'] = mb_substr( trim( sanitize_text_field( (string) $input['email_footer_text'] ) ), 0, 200 );
        }
        foreach ( array( 'email_button_color' => HGE_KLAVIYO_NL_DEFAULT_BUTTON_COLOR, 'email_button_text_color' => HGE_KLAVIYO_NL_DEFAULT_BUTTON_TEXT_COLOR ) as $hge_color_key => $hge_color_default ) {
            if ( isset( $input[ $hge_color_key ] ) ) {
                $hge_color = sanitize_hex_color( trim( (string) $input[ $hge_color_key ] ) );
                $out[ $hge_color_key ] = $hge_color ? strtolower( $hge_color ) : $hge_color_default;
            }
        }
        $out['utm_content_use_post_id'] = ! empty( $input['utm_content_use_post_id'] );

        if ( isset( $input['tag_rules'] ) && is_array( $input['tag_rules'] ) ) {
            $out['tag_rules'] = hge_klaviyo_nl_sanitize_rules( $input['tag_rules'] );
        }

        // If after sanitising we have zero rules, seed one with the default tag slug
        // so the UI never shows an empty rules list.
        if ( empty( $out['tag_rules'] ) ) {
            $out['tag_rules'] = hge_klaviyo_nl_settings_defaults()['tag_rules'];
        }

        // Keys that are not part of the defaults belong to an extension: keep the
        // stored value (since 3.0.17), so deactivating the extension and saving
        // the settings does not wipe its configuration. An active extension
        // re-sanitises its keys from $input through the filter below.
        $stored_raw = get_option( HGE_KLAVIYO_NL_OPT_SETTINGS, array() );
        if ( is_array( $stored_raw ) ) {
            foreach ( array_diff_key( $stored_raw, $out, array_flip( HGE_KLAVIYO_NL_LEGACY_KEYS ) ) as $key => $value ) {
                $out[ $key ] = $value;
            }
        }

        /**
         * Filter sanitised settings — extensions use this to add their fields.
         *
         * @since 2.2.0
         */
        return apply_filters( 'hge_klaviyo_nl_sanitize_settings', $out, $input );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_sanitize_rules' ) ) {
    /**
     * Sanitise an array of rule dicts:
     *   - rule count ≤ hge_klaviyo_nl_max_rules()
     *   - tag_slug: a single slug
     *   - Klaviyo per-campaign limit: included + excluded ≤ 15
     *   - keys that are not part of the default rule (added by an extension) keep
     *     their stored value; an active extension re-sanitises them through the
     *     hge_klaviyo_nl_sanitize_rule filter.
     *
     * @since 3.0.0
     * @since 3.0.17 No plan-based caps; extension keys preserved.
     */
    function hge_klaviyo_nl_sanitize_rules( $raw_rules ) {
        $max_rules = hge_klaviyo_nl_max_rules();
        $skeleton  = hge_klaviyo_nl_default_rule();
        $clean     = array();

        // Pre-save snapshot of the stored rules (get_settings reads the stored
        // option, which update_option has not overwritten yet), matched by row
        // position: source of the values the form does not carry.
        $stored_settings = function_exists( 'hge_klaviyo_nl_get_settings' ) ? hge_klaviyo_nl_get_settings() : array();
        $stored_rules    = ( isset( $stored_settings['tag_rules'] ) && is_array( $stored_settings['tag_rules'] ) )
            ? array_values( $stored_settings['tag_rules'] )
            : array();

        foreach ( $raw_rules as $raw_index => $raw ) {
            if ( count( $clean ) >= $max_rules ) {
                break;
            }
            if ( ! is_array( $raw ) ) {
                continue;
            }
            $prior = ( isset( $stored_rules[ $raw_index ] ) && is_array( $stored_rules[ $raw_index ] ) ) ? $stored_rules[ $raw_index ] : array();

            $tag_slug = isset( $raw['tag_slug'] ) ? (string) $raw['tag_slug'] : '';
            // A comma-separated value can only come from an extension; when the form
            // sends it back unchanged, keep it as stored rather than truncating it.
            $keep_stored_slug = false !== strpos( $tag_slug, ',' ) && isset( $prior['tag_slug'] ) && $tag_slug === (string) $prior['tag_slug'];
            $tag_slug = $keep_stored_slug ? (string) $prior['tag_slug'] : hge_klaviyo_nl_sanitize_tag_slug( $tag_slug, false );
            if ( '' === $tag_slug ) {
                continue;
            }

            // Lists / segments — alphanumeric/dash whitelist on each ID
            $included = array();
            if ( isset( $raw['included_list_ids'] ) && is_array( $raw['included_list_ids'] ) ) {
                $included = array_values( array_filter( array_map( static function ( $id ) {
                    return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $id );
                }, $raw['included_list_ids'] ), 'strlen' ) );
            }
            $excluded = array();
            if ( isset( $raw['excluded_list_ids'] ) && is_array( $raw['excluded_list_ids'] ) ) {
                $excluded = array_values( array_filter( array_map( static function ( $id ) {
                    return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $id );
                }, $raw['excluded_list_ids'] ), 'strlen' ) );
            }

            // Cross-exclude fail-safe (since 3.0.3): the same audience ID
            // cannot legitimately appear in both included and excluded — Klaviyo
            // would reject the campaign payload. Included wins by convention.
            if ( ! empty( $included ) && ! empty( $excluded ) ) {
                $excluded = array_values( array_diff( $excluded, $included ) );
            }

            // Klaviyo per-campaign hard limit: included + excluded ≤ 15.
            $included = array_slice( $included, 0, 15 );
            $excluded = array_slice( $excluded, 0, max( 0, 15 - count( $included ) ) );

            $web_feed_name = 'newsletter_feed';
            if ( isset( $raw['web_feed_name'] ) ) {
                $name = sanitize_key( (string) $raw['web_feed_name'] );
                if ( '' !== $name ) {
                    $web_feed_name = $name;
                }
            }

            // Per-feed content filters (since 3.0.14 / FcRapid1923-dvs). Only from the
            // submitted rule (same as 3.0.16): matching stored filters by row position
            // would move them onto the wrong rule after a rule is deleted.
            $feed_filters = hge_klaviyo_nl_sanitize_feed_filters(
                isset( $raw['feed_filters'] ) && is_array( $raw['feed_filters'] ) ? $raw['feed_filters'] : array()
            );

            $rule = array(
                'tag_slug'          => $tag_slug,
                'included_list_ids' => $included,
                'excluded_list_ids' => $excluded,
                'web_feed_name'     => $web_feed_name,
                'feed_filters'      => $feed_filters,
            );

            // Extension-owned keys: keep the stored value.
            foreach ( array_diff_key( $prior, $rule, array( '_rule_idx' => 1, '_rule_tag_matched' => 1 ) ) as $key => $value ) {
                $rule[ $key ] = $value;
            }
            // Extension defaults for keys never stored yet.
            $rule = array_merge( $skeleton, $rule );

            /**
             * Filter one sanitised rule — extensions sanitise their own keys here.
             *
             * @since 3.0.17
             * @param array $rule  Sanitised rule.
             * @param array $raw   Raw rule from the form.
             * @param array $prior Stored rule at the same position (may be empty).
             */
            $clean[] = apply_filters( 'hge_klaviyo_nl_sanitize_rule', $rule, $raw, $prior );
        }
        return $clean;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_sanitize_feed_filters' ) ) {
    /**
     * Sanitise per-rule feed filters: include / exclude lists for
     * categories, tags, and custom taxonomies.
     *
     * Term IDs are validated against term_exists() so deleted terms drop
     * silently. Custom taxonomies must be registered AND public (skipping
     * Categories/post_tag — those have dedicated buckets above for clarity).
     *
     * @since 3.0.14 (FcRapid1923-dvs)
     */
    function hge_klaviyo_nl_sanitize_feed_filters( $raw ) {
        $defaults = array(
            'include_category_ids' => array(),
            'exclude_category_ids' => array(),
            'include_tag_ids'      => array(),
            'exclude_tag_ids'      => array(),
            'include_custom'       => array(),
            'exclude_custom'       => array(),
        );

        // Validate flat term-id lists against their taxonomy.
        $clean_terms = static function ( $value, $taxonomy ) {
            if ( ! is_array( $value ) ) {
                return array();
            }
            $out = array();
            foreach ( $value as $term_id ) {
                $term_id = (int) $term_id;
                if ( $term_id > 0 && term_exists( $term_id, $taxonomy ) ) {
                    $out[] = $term_id;
                }
            }
            return array_values( array_unique( $out ) );
        };

        $clean = array(
            'include_category_ids' => $clean_terms( $raw['include_category_ids'] ?? array(), 'category' ),
            'exclude_category_ids' => $clean_terms( $raw['exclude_category_ids'] ?? array(), 'category' ),
            'include_tag_ids'      => $clean_terms( $raw['include_tag_ids']      ?? array(), 'post_tag' ),
            'exclude_tag_ids'      => $clean_terms( $raw['exclude_tag_ids']      ?? array(), 'post_tag' ),
            'include_custom'       => array(),
            'exclude_custom'       => array(),
        );

        // Custom taxonomies — keyed on taxonomy slug. Skip the two built-in
        // ones (covered above) and anything not registered as public.
        foreach ( array( 'include_custom', 'exclude_custom' ) as $bucket ) {
            $raw_bucket = isset( $raw[ $bucket ] ) && is_array( $raw[ $bucket ] ) ? $raw[ $bucket ] : array();
            foreach ( $raw_bucket as $tax_slug => $term_ids ) {
                $tax_slug = sanitize_key( (string) $tax_slug );
                if ( '' === $tax_slug || in_array( $tax_slug, array( 'category', 'post_tag' ), true ) ) {
                    continue;
                }
                if ( ! taxonomy_exists( $tax_slug ) ) {
                    continue;
                }
                $tax_obj = get_taxonomy( $tax_slug );
                if ( ! $tax_obj || empty( $tax_obj->public ) ) {
                    continue;
                }
                $cleaned = $clean_terms( $term_ids, $tax_slug );
                if ( ! empty( $cleaned ) ) {
                    $clean[ $bucket ][ $tax_slug ] = $cleaned;
                }
            }
        }

        return wp_parse_args( $clean, $defaults );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_post_matches_feed_filters' ) ) {
    /**
     * Per-post check for whether a published post satisfies the rule's
     * include/exclude category/tag/taxonomy filters. Called by the rule
     * matcher so that a tagged-but-wrong-category post does not trigger
     * a Klaviyo campaign.
     *
     * Empty filters = pass-through (back-compat with rules saved before
     * 3.0.14 that have no feed_filters at all).
     *
     * @since 3.0.14 (FcRapid1923-dvs)
     *
     * @param WP_Post $post
     * @param array   $feed_filters As stored on the rule.
     * @return bool   true when post matches (or no filters set); false when rejected.
     */
    function hge_klaviyo_nl_post_matches_feed_filters( $post, $feed_filters ) {
        if ( ! ( $post instanceof WP_Post ) ) {
            return false;
        }
        if ( ! is_array( $feed_filters ) || empty( $feed_filters ) ) {
            return true;
        }

        $check = static function ( $taxonomy, $include_ids, $exclude_ids, $post_id ) {
            // Convert IDs to ints once.
            $include_ids = array_map( 'intval', (array) $include_ids );
            $exclude_ids = array_map( 'intval', (array) $exclude_ids );
            if ( empty( $include_ids ) && empty( $exclude_ids ) ) {
                return true;
            }
            $post_term_ids = wp_get_post_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
            if ( is_wp_error( $post_term_ids ) ) {
                $post_term_ids = array();
            }
            if ( ! empty( $include_ids ) && empty( array_intersect( $post_term_ids, $include_ids ) ) ) {
                return false; // must have at least one of the included terms
            }
            if ( ! empty( $exclude_ids ) && ! empty( array_intersect( $post_term_ids, $exclude_ids ) ) ) {
                return false; // must NOT have any of the excluded terms
            }
            return true;
        };

        if ( ! $check( 'category', $feed_filters['include_category_ids'] ?? array(), $feed_filters['exclude_category_ids'] ?? array(), $post->ID ) ) {
            return false;
        }
        if ( ! $check( 'post_tag', $feed_filters['include_tag_ids'] ?? array(), $feed_filters['exclude_tag_ids'] ?? array(), $post->ID ) ) {
            return false;
        }

        // Custom taxonomies: include + exclude each addressed by taxonomy slug.
        $include_custom = isset( $feed_filters['include_custom'] ) && is_array( $feed_filters['include_custom'] ) ? $feed_filters['include_custom'] : array();
        $exclude_custom = isset( $feed_filters['exclude_custom'] ) && is_array( $feed_filters['exclude_custom'] ) ? $feed_filters['exclude_custom'] : array();
        $custom_taxonomies = array_unique( array_merge( array_keys( $include_custom ), array_keys( $exclude_custom ) ) );
        foreach ( $custom_taxonomies as $tax_slug ) {
            $tax_slug = (string) $tax_slug;
            if ( ! taxonomy_exists( $tax_slug ) ) {
                continue;
            }
            $inc = $include_custom[ $tax_slug ] ?? array();
            $exc = $exclude_custom[ $tax_slug ] ?? array();
            if ( ! $check( $tax_slug, $inc, $exc, $post->ID ) ) {
                return false;
            }
        }

        return true;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_feed_filters_to_tax_query' ) ) {
    /**
     * Convert a rule's `feed_filters` array into a WP_Query `tax_query`.
     *
     * Returned tax_query uses relation=AND between include/exclude buckets
     * (within the same taxonomy AND across different taxonomies). Empty
     * buckets are omitted entirely so the result is back-compatible with
     * rules saved before 3.0.14 (no filter applied).
     *
     * @since 3.0.14 (FcRapid1923-dvs)
     *
     * @param array $feed_filters As returned by hge_klaviyo_nl_sanitize_feed_filters().
     * @return array|null tax_query argument array, or null when no filters set.
     */
    function hge_klaviyo_nl_feed_filters_to_tax_query( $feed_filters ) {
        if ( ! is_array( $feed_filters ) ) {
            return null;
        }
        $clauses = array();

        $append = static function ( $taxonomy, $ids, $operator ) use ( &$clauses ) {
            if ( empty( $ids ) ) {
                return;
            }
            $clauses[] = array(
                'taxonomy' => $taxonomy,
                'field'    => 'term_id',
                'terms'    => array_map( 'intval', $ids ),
                'operator' => $operator,
            );
        };

        $append( 'category', $feed_filters['include_category_ids'] ?? array(), 'IN' );
        $append( 'category', $feed_filters['exclude_category_ids'] ?? array(), 'NOT IN' );
        $append( 'post_tag', $feed_filters['include_tag_ids']      ?? array(), 'IN' );
        $append( 'post_tag', $feed_filters['exclude_tag_ids']      ?? array(), 'NOT IN' );

        // Guard custom taxonomies with taxonomy_exists() (mirrors
        // post_matches_feed_filters) — an unregistered taxonomy would otherwise
        // produce an invalid tax_query clause.
        foreach ( ( $feed_filters['include_custom'] ?? array() ) as $tax => $ids ) {
            if ( taxonomy_exists( (string) $tax ) ) {
                $append( (string) $tax, $ids, 'IN' );
            }
        }
        foreach ( ( $feed_filters['exclude_custom'] ?? array() ) as $tax => $ids ) {
            if ( taxonomy_exists( (string) $tax ) ) {
                $append( (string) $tax, $ids, 'NOT IN' );
            }
        }

        if ( empty( $clauses ) ) {
            return null;
        }
        return array_merge( array( 'relation' => 'AND' ), $clauses );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_sanitize_tag_slug' ) ) {
    /**
     * Sanitise a tag_slug field: a single slug, or a comma-separated list when $allow_multi.
     */
    function hge_klaviyo_nl_sanitize_tag_slug( $raw, $allow_multi ) {
        $raw = (string) $raw;
        if ( $allow_multi ) {
            $parts = array_filter( array_map( static function ( $p ) {
                return sanitize_title( trim( $p ) );
            }, explode( ',', $raw ) ), 'strlen' );
            $parts = array_values( array_unique( $parts ) );
            return implode( ',', $parts );
        }
        // Single slug. If the user typed a comma-separated value
        // we silently keep only the first non-empty token (UX safer than
        // collapsing the comma into a dash and producing a non-existent slug).
        if ( false !== strpos( $raw, ',' ) ) {
            $first = '';
            foreach ( explode( ',', $raw ) as $p ) {
                $first = sanitize_title( trim( $p ) );
                if ( '' !== $first ) {
                    break;
                }
            }
            return $first;
        }
        return sanitize_title( $raw );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_update_settings' ) ) {
    /**
     * Merge + sanitize + persist. Pass full array or partial.
     *
     * `tag_rules` is wholesale-replaced when present in the partial (not merged
     * by key), so removing a rule card in the UI actually drops it from the DB.
     * Array_replace_recursive would otherwise keep orphan rules at higher indices.
     */
    function hge_klaviyo_nl_update_settings( array $partial ) {
        $current = hge_klaviyo_nl_get_settings();
        $merged  = array_replace_recursive( $current, $partial );

        if ( array_key_exists( 'tag_rules', $partial ) ) {
            $merged['tag_rules'] = is_array( $partial['tag_rules'] )
                ? array_values( $partial['tag_rules'] )
                : array();
        }

        $clean   = hge_klaviyo_nl_sanitize_settings( $merged );
        update_option( HGE_KLAVIYO_NL_OPT_SETTINGS, $clean, false );
        return $clean;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_settings_complete' ) ) {
    /**
     * True when the bare-minimum config is present so dispatch can run.
     * Requires API key, feed token, and at least one rule with a tag_slug + included list.
     */
    function hge_klaviyo_nl_settings_complete() {
        $s = hge_klaviyo_nl_get_settings();

        $api_key_ok    = '' !== $s['api_key'];
        $feed_token_ok = '' !== $s['feed_token'];
        $rules_count   = is_array( $s['tag_rules'] ?? null ) ? count( $s['tag_rules'] ) : 0;
        $rule_ok       = false;
        $rule_diag     = array(); // per-rule reason for failure, for the log
        if ( is_array( $s['tag_rules'] ?? null ) ) {
            foreach ( $s['tag_rules'] as $idx => $rule ) {
                $has_slug  = ! empty( $rule['tag_slug'] );
                $has_lists = ! empty( $rule['included_list_ids'] );
                $rule_diag[] = array(
                    'idx'                       => $idx,
                    'tag_slug'                  => $rule['tag_slug'] ?? '',
                    'has_tag_slug'              => $has_slug,
                    'included_list_ids_count'   => is_array( $rule['included_list_ids'] ?? null ) ? count( $rule['included_list_ids'] ) : 0,
                );
                if ( $has_slug && $has_lists ) {
                    $rule_ok = true;
                }
            }
        }

        $complete = $api_key_ok && $feed_token_ok && $rule_ok;

        // Diagnostic log — fires every time the admin notice or dispatch
        // gate is evaluated. Tells us exactly which of the three checks
        // failed (api_key / feed_token / no rule with both tag_slug +
        // list). Always-on (warning level) because the "config incomplete"
        // notice is one of the most common support tickets.
        if ( ! $complete && class_exists( 'HgE_Klaviyo_Logger' ) ) {
            HgE_Klaviyo_Logger::warning( 'settings_complete() = false', array(
                'api_key_ok'    => $api_key_ok,
                'feed_token_ok' => $feed_token_ok,
                'rules_count'   => $rules_count,
                'rule_ok'       => $rule_ok,
                'rules_diag'    => $rule_diag,
            ) );
        }

        return $complete;
    }
}

// =============================================================================
// Resolver helpers (read-only convenience for parts of the codebase that don't
// need the full settings array)
// =============================================================================

if ( ! function_exists( 'hge_klaviyo_nl_resolve_api_key' ) ) {
    function hge_klaviyo_nl_resolve_api_key() {
        $s = hge_klaviyo_nl_get_setting( 'api_key', '' );
        if ( '' !== $s ) {
            return $s;
        }
        if ( defined( 'KLAVIYO_API_PRIVATE_KEY' ) ) {
            return (string) KLAVIYO_API_PRIVATE_KEY;
        }
        return '';
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_resolve_feed_token' ) ) {
    function hge_klaviyo_nl_resolve_feed_token() {
        $s = hge_klaviyo_nl_get_setting( 'feed_token', '' );
        if ( '' !== $s ) {
            return $s;
        }
        if ( defined( 'KLAVIYO_FEED_TOKEN' ) ) {
            return (string) KLAVIYO_FEED_TOKEN;
        }
        return '';
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_resolve_reply_to' ) ) {
    function hge_klaviyo_nl_resolve_reply_to() {
        $s = hge_klaviyo_nl_get_setting( 'reply_to_email', '' );
        if ( '' !== $s ) {
            return $s;
        }
        if ( defined( 'KLAVIYO_NEWSLETTER_REPLY_TO' ) && KLAVIYO_NEWSLETTER_REPLY_TO ) {
            return (string) KLAVIYO_NEWSLETTER_REPLY_TO;
        }
        return '';
    }
}
