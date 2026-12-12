<?php

/**
 * User Switching events (class authentication). Loaded only when User Switching is active.
 *
 * User Switching signs a person in as someone else with wp_set_auth_cookie(), so wp_login never
 * fires and the switch would otherwise leave no event. Confirmed against User Switching 1.12.2:
 * switch_to_user ( $user_id, $old_user_id, $new_token, $old_token ), switch_back_user ( $user_id,
 * $old_user_id, $new_token, $old_token ), switch_off_user ( $old_user_id, $old_token ). On a switch
 * to another user $new_token is always an empty string, because User Switching lets
 * wp_set_auth_cookie() create the session, so the token comes from the cookie the switch just set
 * (set_logged_in_cookie, captured by the collector). Tokens are hashed as a login's are; the
 * plaintext never leaves the plugin.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * User Switching integration.
 */
class Rollcall_User_Switching
{
    /**
     * Registers the hooks.
     */
    public static function init()
    {
        add_action('switch_to_user', [__CLASS__, 'on_switch_to'], 10, 3);
        add_action('switch_back_user', [__CLASS__, 'on_switch_back'], 10, 3);
        add_action('switch_off_user', [__CLASS__, 'on_switch_off'], 10, 2);
    }

    /**
     * session.switched_to: the person switched to is the subject, the person who switched is the actor.
     *
     * @param  int  $user_id  User switched to.
     * @param  int  $old_user_id  User who switched.
     * @param  string  $new_token  Always empty from User Switching 1.12.2; the cookie's token is used.
     */
    public static function on_switch_to($user_id, $old_user_id, $new_token = '')
    {
        self::switched('session.switched_to', $user_id, $old_user_id, self::new_session_token($new_token));
    }

    /**
     * session.switched_back: the person returned to is the subject, the account left is the actor.
     *
     * @param  int  $user_id  User switched back to.
     * @param  int|false  $old_user_id  User switched back from, or false after a switch off.
     * @param  string  $new_token  Token of the original session, or empty after a switch off.
     */
    public static function on_switch_back($user_id, $old_user_id, $new_token = '')
    {
        self::switched('session.switched_back', $user_id, $old_user_id, self::new_session_token($new_token));
    }

    /**
     * The token User Switching passed, or else the token of the cookie the switch just set.
     * The cookie's token is taken either way, so a later wp_login cannot reuse it.
     *
     * @param  string  $passed  Token passed with the action.
     * @return string Token, or an empty string when neither exists.
     */
    private static function new_session_token($passed)
    {
        $cookie = Rollcall_Collector::take_cookie_token();

        return (string) $passed !== '' ? (string) $passed : $cookie;
    }

    /**
     * session.switched_off: the person signed out to browse as a visitor, keeping a way back in.
     *
     * @param  int  $old_user_id  User switching off.
     * @param  string  $old_token  Token of the session switched off.
     */
    public static function on_switch_off($old_user_id, $old_token = '')
    {
        self::switched('session.switched_off', $old_user_id, $old_user_id, $old_token);
    }

    /**
     * @param  string  $name  Event name.
     * @param  int  $user_id  Subject.
     * @param  int|false  $actor_id  Actor, or false for none.
     * @param  string  $token  Session token to hash.
     */
    private static function switched($name, $user_id, $actor_id, $token)
    {
        $hash = Rollcall_Collector::session_hash((string) $token, Rollcall_Settings::install_key());
        Rollcall_Collector::record(
            $name,
            'authentication',
            (int) $user_id,
            [
                'actor_id' => $actor_id ? (int) $actor_id : null,
                'meta' => $hash ? ['session' => $hash] : [],
            ]
        );
    }
}
