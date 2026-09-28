# Event catalog

Events the agent (`uamswp-roll-call`) collects today, the WordPress hook behind each one, and the meta it carries. Every hook below was confirmed by reading `~/Herd/uamshealth-dev`, WordPress **7.1.2** (`wp-includes/version.php`). Line numbers refer to that version.

Every event has the common fields in `docs/api.md` (event_id, blog_id, event, occurred_at, user_id, user_login, user_email_hash, roles, ip, user_agent, request_id, actor_id, object_type, object_id, object_label, meta). `actor_id` is the current user when it differs from the subject user. Logins that look like email addresses are masked (`j***@example.org`) everywhere they appear.

Each handler registers with the smallest `accepted_args` it needs, so handlers never receive plaintext passwords or application password secrets unless the hook passes them before an argument the handler needs (only `wp_set_password`, where the first argument is ignored and unset).

## Authentication (class `authentication`)

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `login.success` | `wp_login` | `wp-includes/user.php:138` `do_action( 'wp_login', $user->user_login, $user )` | `$user` | `session` (HMAC of the session verifier, matches census `token_hash`), `expires_at` |
| (helper, no event) | `set_logged_in_cookie` | `wp-includes/pluggable.php:1171` `do_action( 'set_logged_in_cookie', $logged_in_cookie, $expire, $expiration, $user_id, 'logged_in', $token )` | `$expiration`, `$token` | Captures the new token before `wp_login` fires (`wp_signon` calls `wp_set_auth_cookie` first) |
| `login.failed` | `wp_login_failed` | `wp-includes/pluggable.php:731` `do_action( 'wp_login_failed', $username, $error )` | `$username`, `$error` | `username` (masked if email-like), `username_exists` (bool), `reason` (WP_Error code, for example `invalid_username`, `incorrect_password`) |
| `logout` | `wp_logout` | `wp-includes/pluggable.php:759` `do_action( 'wp_logout', $user_id )` (since 5.5) | `$user_id` | `session`. The token is captured on `clear_auth_cookie` at priority 0 (`wp-includes/pluggable.php:1214`), because plugins such as User Switching unset the logged-in cookie from `$_COOKIE` on that same hook, before `wp_logout` fires. |
| `auth.cookie_expired` | `auth_cookie_expired` | `wp-includes/pluggable.php:829` `do_action( 'auth_cookie_expired', $cookie_elements )` | `username`, `expiration`, `token`, `scheme` | `scheme`, `expired_at`, `session` |
| `auth.cookie_bad_hash` | `auth_cookie_bad_hash` | `wp-includes/pluggable.php:884` `do_action( 'auth_cookie_bad_hash', $cookie_elements )` | same | `scheme`, `expired_at`, `session` |
| `password.reset_requested` | `retrieve_password` | `wp-includes/user.php:3124` `do_action( 'retrieve_password', $user->user_login )` | `$user_login` | none |
| `password.changed` | `wp_set_password` (substitution) | `wp-includes/pluggable.php:3134` `do_action( 'wp_set_password', $password, $user_id, $old_user_data )`; also `wp-includes/user.php:2769` on profile updates | `$user_id` (first arg ignored) | `via`: `reset`, `self`, `admin`, or `system`. Skipped while the `authenticate` filter chain runs (flag set at priority -1000, cleared at `PHP_INT_MAX`), because since 6.8 a successful login calls `wp_set_password()` to rehash an old-format hash (`wp-includes/user.php:224`, `:307`). That is not a change. |
| (flag, no event) | `password_reset` | `wp-includes/user.php:3524` `do_action( 'password_reset', $user, $new_pass )` | `$user` only | Marks the following `wp_set_password` as `via: reset` |
| (flag, no event) | `after_password_reset` | `wp-includes/user.php:3537` `do_action( 'after_password_reset', $user, $new_pass )` | `$user` only | Clears the reset flag |
| `app_password.created` | `wp_create_application_password` | `wp-includes/class-wp-application-passwords.php:150` `do_action( 'wp_create_application_password', $user_id, $new_item, $new_password, $args )` | `$user_id`, `$new_item` (uuid, name) | none; `object_type` `app_password`, `object_id` uuid, `object_label` name |
| `app_password.deleted` | `wp_delete_application_password` | `wp-includes/class-wp-application-passwords.php:394` and `:423` `do_action( 'wp_delete_application_password', $user_id, $item )` | `$user_id`, `$item` | same object fields |
| `app_password.used` | `application_password_did_authenticate` | `wp-includes/user.php:497` `do_action( 'application_password_did_authenticate', $user, $item )` | `$user`, `$item` | same object fields |
| `session.destroyed_others` | `wp_ajax_destroy_sessions` at priority 1 (substitution) | `wp-admin/includes/ajax-actions.php:4022` `wp_ajax_destroy_sessions()` | `$_POST['user_id']`, `$_POST['nonce']` | `scope`: `others` (own sessions except this one) or `all` (an administrator logged another user out everywhere) |

## Identity (class `identity`)

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `user.created` | `user_register` | `wp-includes/user.php:2711` `do_action( 'user_register', $user_id, $userdata )` | `$user_id` only (`$userdata` holds the plaintext password and is not accepted) | none |
| (flag, no event) | `wp_pre_insert_user_data` filter | `wp-includes/user.php` in `wp_insert_user()` | `$data`, `$update` | While a new user is being created, suppresses the `set_user_role` and `wp_set_password` calls that creation makes |
| `user.deleted` | `deleted_user` | `wp-admin/includes/user.php:469` `do_action( 'deleted_user', $id, $reassign, $user )`; multisite `wp-admin/includes/ms.php:211` `do_action( 'deleted_user', $id, null, $user )` | `$id`, `$reassign`, `$user` | `reassign_to` |
| `user.role_changed` | `set_user_role` | `wp-includes/class-wp-user.php:666` `do_action( 'set_user_role', $this->ID, $role, $old_roles )` | all three | `from` (array), `to` (array); skipped when unchanged or during creation |
| `user.email_changed` | `profile_update` | `wp-includes/user.php:2678` `do_action( 'profile_update', $user_id, $old_user_data, $userdata )` | `$user_id`, `$old_user_data` | `old_hash`, `new_hash` (salted hashes, never addresses; null before the agent has the salt) |
| `user.added_to_site` | `add_user_to_blog` | `wp-includes/ms-functions.php:212` `do_action( 'add_user_to_blog', $user_id, $role, $blog_id )` | all three | `role`; event `blog_id` is the target site |
| `user.removed_from_site` | `remove_user_from_blog` | `wp-includes/ms-functions.php:258` `do_action( 'remove_user_from_blog', $user_id, $blog_id, $reassign )` | `$user_id`, `$blog_id` | none; event `blog_id` is the target site |
| `superadmin.granted` | `granted_super_admin` (substitution) | `wp-includes/capabilities.php:1241` `do_action( 'granted_super_admin', $user_id )` | `$user_id` | none |
| `superadmin.revoked` | `revoked_super_admin` (substitution) | `wp-includes/capabilities.php:1291` `do_action( 'revoked_super_admin', $user_id )` | `$user_id` | none |

## Census and last_seen hooks (not events)

| Purpose | Hook | Core location |
|---|---|---|
| last_seen touch | `admin_init` | `wp-admin/admin.php:180`, `wp-admin/admin-ajax.php:45` (covers Heartbeat, which posts to admin-ajax) |
| last_seen touch | `heartbeat_received` (filter, returns the response unchanged) | `wp-admin/includes/ajax-actions.php:3554` |
| Session verifier | `WP_Session_Tokens::hash_token()` returns `hash( 'sha256', $token )` | `wp-includes/class-wp-session-tokens.php:71` |

## Substitutions

| SPEC.md hook | Used instead | Why |
|---|---|---|
| `wp_destroy_other_sessions` | `wp_ajax_destroy_sessions` action at priority 1 | No such action exists in core. `wp_destroy_other_sessions()` is a function with no hook (`wp-includes/user.php:3725`). The profile screen buttons go through the `destroy_sessions` AJAX action; the agent repeats core's permission and nonce checks (without dying) and records only requests core will honor. Programmatic calls to `wp_destroy_other_sessions()` are not seen; the census still shows the sessions disappear. |
| `after_password_reset`, `password_reset` for `password.changed` | `wp_set_password` (6.2 and later) | The reset hooks fire only for the lost-password flow. `wp_set_password` fires for resets, profile changes, and administrator changes, so one hook covers every path without duplicates. `password_reset` and `after_password_reset` are kept as flags so resets carry `via: reset`. |
| `grant_super_admin`, `revoke_super_admin` | `granted_super_admin`, `revoked_super_admin` | The first pair fires before the change and even when it is a no-op. The `-ed` pair fires only when the change took effect. |

## Not yet collected

| Class | Events | Build step |
|---|---|---|
| Content | `post.published`, `post.updated`, `post.trashed`, `post.restored`, `post.deleted`, `media.uploaded`, `media.deleted`, `term.created`, `term.deleted`, `menu.updated` | Step 4 |
| Platform | `plugin.activated`, `plugin.deactivated`, `plugin.installed`, `plugin.deleted`, `theme.switched`, `core.updated`, `plugin.updated`, `theme.updated`, `file.edited`, `option.changed`, `cron.spawned_manually` | Step 4 |
| Integrations | `gf.form_saved`, `gf.form_deleted`, `gf.entries_exported`, `gf.notification_changed`, `mcp.call`, `form_marshal.blocked`, `form_marshal.exception_granted` | Step 6 |

## Found in the live run against uamshealth-dev

Three agent bugs showed up only against the real multisite, and are fixed:

1. **Password rehash on login looked like a password change.** WordPress 6.8+ rehashes `$P$` (phpass) hashes to bcrypt on the first successful login. Every such login produced `password.changed`. Fixed with the authentication flag above. Verified by forcing a phpass hash on a test user, logging in over HTTP, confirming the hash was rewritten, and confirming no `password.changed` was queued. Two false `password.changed` events from before the fix remain in the local hub (events are append-only).
2. **Logout lost its session link.** The User Switching plugin (network-active on the dev site) unsets the logged-in cookie on `clear_auth_cookie`. Fixed by capturing the token at priority 0 on that hook.
3. **A stale auth cookie exhausted memory.** `record()` looked up the current user, which validated the bad cookie, which fired `auth_cookie_bad_hash`, which called `record()` again, until PHP ran out of memory (HTTP 500 on every request carrying that cookie, for example after a password change). Fixed two ways: `record()` has a re-entry guard, and it skips the current-user lookup when the caller supplies `actor_id`. `agent/tests/run.php` has a regression test that fails without the guard.

## Known limits

- `app_password.used` fires once per REST or XML-RPC request authenticated with an application password. Each is one queue insert; a busy integration can produce many rows.
- `auth.cookie_expired` and `auth.cookie_bad_hash` fire on every request carrying such a cookie until the browser drops it.
- WP-CLI's `wp user create` on a multisite calls `wpmu_create_user()` and then `wp_update_user()`, so one creation also records `password.changed` (`via: system`) and `user.role_changed`. `wp user set-role` on a multisite calls `add_user_to_blog()` even for existing members, so it records `user.added_to_site` as well as `user.role_changed`. Both reflect what core actually did.
- A session that starts and ends between two censuses never becomes a hub session row. Its `login.success` and `logout` events still arrive. The census runs right after any shipped batch containing a login or logout, so in practice only sessions shorter than about a minute are missed.
- Events recorded from WP-CLI carry whatever `REMOTE_ADDR` WP-CLI sets (127.0.0.1 on Herd) and the user agent `WP CLI <version>`, which the hub labels `WP-CLI`.
- `user.email_changed` hashes are null if the change happens before the first successful health ping delivers the salt. Other events get `user_email_hash` filled at ship time from `user_id` when the user still exists.
