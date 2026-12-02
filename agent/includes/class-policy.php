<?php

/**
 * Per-site policy switches: the extension point for SPEC 10 Phase 3.
 *
 * v1 observes only (CLAUDE.md rule 4). Every policy here is off, nothing in
 * the plugin calls enabled() to enforce anything, and no setting turns one on.
 * A later, per-site opt-in can use the rollcall_policy_enabled filter, together
 * with the rollcall_event_recorded action the collector fires after each queued
 * event, to add enforcement without changing how events are recorded.
 *
 * The failed-login block list is not a policy here: it is the one v1 exception
 * and has its own switch (rollcall_blocklist_enabled).
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Policy reader.
 */
class Rollcall_Policy
{
    /**
     * End the older session when the same person logs in from a different IP class.
     */
    const TERMINATE_OLDER_SESSION = 'terminate_older_session';

    /**
     * Require a fresh login after N days.
     */
    const FORCE_REAUTH_DAYS = 'force_reauth_days';

    /**
     * Email the user when a new device logs in.
     */
    const NEW_DEVICE_EMAIL = 'new_device_email';

    /**
     * Add addresses to the block list automatically after N failed logins.
     */
    const BLOCKLIST_THRESHOLDS = 'blocklist_thresholds';

    /**
     * Every known Phase 3 policy.
     *
     * @var string[]
     */
    const KNOWN = [
        self::TERMINATE_OLDER_SESSION,
        self::FORCE_REAUTH_DAYS,
        self::NEW_DEVICE_EMAIL,
        self::BLOCKLIST_THRESHOLDS,
    ];

    /**
     * Whether a policy is on for a site. Off by default for every policy; an
     * unknown name is always off and never reaches the filter, so a typo cannot
     * look like an enabled policy.
     *
     * @param  string  $policy  One of the KNOWN names.
     * @param  int|null  $blog_id  Site ID; null means the current site.
     * @return bool
     */
    public static function enabled($policy, $blog_id = null)
    {
        if (! in_array($policy, self::KNOWN, true)) {
            return false;
        }
        $blog_id = $blog_id === null ? (int) get_current_blog_id() : (int) $blog_id;

        return apply_filters('rollcall_policy_enabled', false, $policy, $blog_id) === true;
    }
}
