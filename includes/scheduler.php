<?php
/**
 * Background queue wrapper: Action Scheduler when available, WP-Cron otherwise.
 *
 * Action Scheduler ships with WooCommerce (and several other plugins). Since
 * 3.0.17 WooCommerce is optional: on a site without Action Scheduler the same
 * jobs run through WP-Cron single events. Both back-ends call the hook with
 * the args array spread as parameters (do_action_ref_array), so handlers are
 * identical. All jobs use the 'hge-klaviyo' Action Scheduler group.
 *
 * @package HgE\KlaviyoNewsletter
 * @since   3.0.17
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'HGE_KLAVIYO_NL_AS_GROUP' ) ) {
    define( 'HGE_KLAVIYO_NL_AS_GROUP', 'hge-klaviyo' );
}

if ( ! function_exists( 'hge_klaviyo_nl_uses_action_scheduler' ) ) {
    /** True when Action Scheduler is loaded (WooCommerce or another plugin ships it). */
    function hge_klaviyo_nl_uses_action_scheduler() {
        return function_exists( 'as_enqueue_async_action' )
            && function_exists( 'as_schedule_single_action' )
            && function_exists( 'as_has_scheduled_action' );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_queue_backend_label' ) ) {
    /** Human label of the active queue back-end (admin status displays). */
    function hge_klaviyo_nl_queue_backend_label() {
        return hge_klaviyo_nl_uses_action_scheduler() ? 'Action Scheduler' : 'WP-Cron';
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_queue_async' ) ) {
    /**
     * Run $hook with $args in the background as soon as possible.
     *
     * Action Scheduler runs async actions after the current request ends. A
     * WP-Cron event can be picked up by a parallel request at once, so the
     * WP-Cron fallback waits $cron_delay seconds (the dispatch passes 30, so
     * the post save — tags, featured image — finishes first). WP-Cron itself
     * starts the event on a later page load; no explicit spawn.
     *
     * @return bool Whether a job was queued.
     */
    function hge_klaviyo_nl_queue_async( $hook, array $args = array(), $cron_delay = 0 ) {
        if ( hge_klaviyo_nl_uses_action_scheduler() ) {
            return (bool) as_enqueue_async_action( $hook, $args, HGE_KLAVIYO_NL_AS_GROUP );
        }
        return true === wp_schedule_single_event( time() + max( 0, (int) $cron_delay ), $hook, $args );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_queue_at' ) ) {
    /**
     * Run $hook with $args at the Unix timestamp $timestamp.
     *
     * @return bool Whether a job was queued.
     */
    function hge_klaviyo_nl_queue_at( $timestamp, $hook, array $args = array() ) {
        $timestamp = (int) $timestamp;
        if ( hge_klaviyo_nl_uses_action_scheduler() ) {
            return (bool) as_schedule_single_action( $timestamp, $hook, $args, HGE_KLAVIYO_NL_AS_GROUP );
        }
        return true === wp_schedule_single_event( $timestamp, $hook, $args );
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_queue_has' ) ) {
    /**
     * Whether a job for $hook is pending.
     *
     * @param string     $hook Hook name.
     * @param array|null $args Exact args, or null for "any args".
     */
    function hge_klaviyo_nl_queue_has( $hook, $args = null ) {
        if ( hge_klaviyo_nl_uses_action_scheduler() ) {
            return (bool) as_has_scheduled_action( $hook, $args, HGE_KLAVIYO_NL_AS_GROUP );
        }
        if ( is_array( $args ) ) {
            return false !== wp_next_scheduled( $hook, $args );
        }
        $crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
        foreach ( (array) $crons as $events ) {
            if ( isset( $events[ $hook ] ) ) {
                return true;
            }
        }
        return false;
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_queue_clear' ) ) {
    /**
     * Cancel every pending job for $hook, in both back-ends (a site may have
     * switched between them, e.g. WooCommerce activated or removed).
     */
    function hge_klaviyo_nl_queue_clear( $hook ) {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( $hook, array(), HGE_KLAVIYO_NL_AS_GROUP );
        }
        if ( function_exists( 'wp_unschedule_hook' ) ) {
            wp_unschedule_hook( $hook );
        }
    }
}

if ( ! function_exists( 'hge_klaviyo_nl_post_has_pending_dispatch' ) ) {
    /**
     * Whether a campaign dispatch is pending for $post_id. Dispatch jobs carry
     * (post_id, rule tag_slug), so any args whose first element is the post id
     * match. (Before 3.0.17 the meta box checked the args (post_id) only and
     * never saw a queued dispatch.)
     */
    function hge_klaviyo_nl_post_has_pending_dispatch( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id <= 0 || ! defined( 'HGE_KLAVIYO_NL_HOOK' ) ) {
            return false;
        }
        if ( hge_klaviyo_nl_uses_action_scheduler() && function_exists( 'as_get_scheduled_actions' ) ) {
            $actions = as_get_scheduled_actions( array(
                'hook'     => HGE_KLAVIYO_NL_HOOK,
                'group'    => HGE_KLAVIYO_NL_AS_GROUP,
                'status'   => 'pending',
                'per_page' => 100,
            ) );
            foreach ( (array) $actions as $action ) {
                $args = ( is_object( $action ) && method_exists( $action, 'get_args' ) ) ? (array) $action->get_args() : array();
                if ( isset( $args[0] ) && (int) $args[0] === $post_id ) {
                    return true;
                }
            }
            return false;
        }
        $crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
        foreach ( (array) $crons as $events ) {
            if ( empty( $events[ HGE_KLAVIYO_NL_HOOK ] ) ) {
                continue;
            }
            foreach ( $events[ HGE_KLAVIYO_NL_HOOK ] as $event ) {
                if ( isset( $event['args'][0] ) && (int) $event['args'][0] === $post_id ) {
                    return true;
                }
            }
        }
        return false;
    }
}
