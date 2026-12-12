# Event catalog

Events the agent (`uamswp-roll-call`) collects today, the WordPress hook behind each one, and the meta it carries. Every hook below was confirmed by reading `~/Herd/<dev-site>`, WordPress **7.1.2** (`wp-includes/version.php`). Line numbers refer to that version.

Every event has the common fields in `docs/api.md` (event_id, blog_id, event, occurred_at, user_id, user_login, user_email_hash, roles, ip, user_agent, request_id, actor_id, object_type, object_id, object_label, meta). `actor_id` is the current user when it differs from the subject user. Logins that look like email addresses are masked (`j***@example.org`) everywhere they appear.

Each handler registers with the smallest `accepted_args` it needs, so handlers never receive plaintext passwords or application password secrets unless the hook passes them before an argument the handler needs (only `wp_set_password`, where the first argument is ignored and unset).

## Authentication (class `authentication`)

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `login.success` | `wp_login` | `wp-includes/user.php:138` `do_action( 'wp_login', $user->user_login, $user )` | `$user` | `session` (HMAC of the session verifier, matches census `token_hash`), `expires_at` |
| `login.success` (XML-RPC) | `authenticate` filter, last priority | `wp-includes/pluggable.php:712` `apply_filters( 'authenticate', null, $username, $password )`, when `XMLRPC_REQUEST` is set (WordPress 7.2) | the `WP_User` the filters return | `via: xmlrpc`. No session: XML-RPC sets no cookie. One per user per request, and none when an application password signed in, which is `app_password.used` |
| (helper, no event) | `set_logged_in_cookie` | `wp-includes/pluggable.php:1171` `do_action( 'set_logged_in_cookie', $logged_in_cookie, $expire, $expiration, $user_id, 'logged_in', $token )` | `$expiration`, `$token` | Captures the new token before `wp_login` fires (`wp_signon` calls `wp_set_auth_cookie` first) |
| `login.failed` | `wp_login_failed` | `wp-includes/pluggable.php:731` `do_action( 'wp_login_failed', $username, $error )` | `$username`, `$error` | `username`, `username_hash` (always null; the hash is no longer sent), `username_exists` (bool), `reason` (WP_Error code, for example `invalid_username`, `incorrect_password`, `rollcall_blocked`). A username that matches an account is sent as its login (masked if email-like). One that matches no account is often a password typed in the wrong box, so it is sent in full only if it is a name attackers commonly try (admin, root, test, and similar); otherwise as `unknown-` plus the first 4 hex characters of the salted hash of the name (keyed with the hub-issued email salt), for example `unknown-3f9c`. The full hash stays on the site, and repeats of the same name still group, on every install. Before the salt arrives there is no hash and the name is sent as `unknown`. A name that matches no account and looks like an email address is treated the same way, because a password can have that shape (DECISIONS.md 130; agent versions up to 0.6.1 masked it as an address). |
| `logout` | `wp_logout` | `wp-includes/pluggable.php:759` `do_action( 'wp_logout', $user_id )` (since 5.5) | `$user_id` | `session`. The token is captured on `clear_auth_cookie` at priority 0 (`wp-includes/pluggable.php:1214`), because plugins such as User Switching unset the logged-in cookie from `$_COOKIE` on that same hook, before `wp_logout` fires. |
| `auth.cookie_expired` (skipped when the cookie names no existing user) | `auth_cookie_expired` | `wp-includes/pluggable.php:829` `do_action( 'auth_cookie_expired', $cookie_elements )` | `username`, `expiration`, `token`, `scheme` | `scheme`, `expired_at`, `session` |
| `auth.cookie_bad_hash` (skipped when the cookie names no existing user) | `auth_cookie_bad_hash` | `wp-includes/pluggable.php:884` `do_action( 'auth_cookie_bad_hash', $cookie_elements )` | same | `scheme`, `expired_at`, `session` |
| `password.reset_requested` | `retrieve_password` | `wp-includes/user.php:3124` `do_action( 'retrieve_password', $user->user_login )` | `$user_login` | none |
| `password.changed` | `wp_set_password` (substitution) | `wp-includes/pluggable.php:3134` `do_action( 'wp_set_password', $password, $user_id, $old_user_data )`; also `wp-includes/user.php:2769` on profile updates | `$user_id` (first arg ignored) | `via`: `reset`, `self`, `admin`, or `system`. Skipped while the `authenticate` filter chain runs (flag set at priority -1000, cleared at `PHP_INT_MAX`), because since 6.8 a successful login calls `wp_set_password()` to rehash an old-format hash (`wp-includes/user.php:224`, `:307`). That is not a change. |
| (flag, no event) | `password_reset` | `wp-includes/user.php:3524` `do_action( 'password_reset', $user, $new_pass )` | `$user` only | Marks the following `wp_set_password` as `via: reset` |
| (flag, no event) | `after_password_reset` | `wp-includes/user.php:3537` `do_action( 'after_password_reset', $user, $new_pass )` | `$user` only | Clears the reset flag |
| `app_password.created` | `wp_create_application_password` | `wp-includes/class-wp-application-passwords.php:150` `do_action( 'wp_create_application_password', $user_id, $new_item, $new_password, $args )` | `$user_id`, `$new_item` (uuid, name) | none; `object_type` `app_password`, `object_id` uuid, `object_label` name |
| `app_password.deleted` | `wp_delete_application_password` | `wp-includes/class-wp-application-passwords.php:394` and `:423` `do_action( 'wp_delete_application_password', $user_id, $item )` | `$user_id`, `$item` | same object fields |
| `app_password.used` | `application_password_did_authenticate` | `wp-includes/user.php:497` `do_action( 'application_password_did_authenticate', $user, $item )` | `$user`, `$item` | same object fields |
| `session.destroyed_others` | `wp_ajax_destroy_sessions` at priority 1 (substitution) | `wp-admin/includes/ajax-actions.php:4022` `wp_ajax_destroy_sessions()` | `$_POST['user_id']`, `$_POST['nonce']` | `scope`: `others` (own sessions except this one) or `all` (an administrator logged another user out everywhere) |
| `session.switched_to` | `switch_to_user` (User Switching, only when active) | `user-switching.php:1674` `do_action( 'switch_to_user', $user_id, $old_user_id, $new_token, $old_token )` (User Switching 1.12.2) | `$user_id`, `$old_user_id`; `$new_token` is always empty here, so the token comes from `set_logged_in_cookie` (`pluggable.php`), which the switch's own `wp_set_auth_cookie()` fires first | `session` (HMAC of the new session's token). Subject is the user switched to, actor the user who switched. User Switching sets the cookie itself, so `wp_login` never fires |
| `session.switched_back` | `switch_back_user` (User Switching, only when active) | `user-switching.php:1689` `do_action( 'switch_back_user', $user_id, $old_user_id, $new_token, $old_token )` | `$user_id`, `$old_user_id` (false after a switch off), `$new_token`, or after a switch off the token `set_logged_in_cookie` carries | `session`. Subject is the user returned to, actor the account left, or none |
| `session.switched_off` | `switch_off_user` (User Switching, only when active) | `user-switching.php:1731` `do_action( 'switch_off_user', $old_user_id, $old_token )` | `$old_user_id`, `$old_token` | `session` (the session switched off). Subject and actor are the user |

## Identity (class `identity`)

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `user.created` | `user_register` | `wp-includes/user.php:2711` `do_action( 'user_register', $user_id, $userdata )` | `$user_id` only (`$userdata` holds the plaintext password and is not accepted) | none; the event's `roles` are the ones the user was created with |
| (flag, no event) | `wp_pre_insert_user_data` filter | `wp-includes/user.php` in `wp_insert_user()` | `$data`, `$update` | While a new user is being created, suppresses the role and `wp_set_password` hooks that creation fires |
| `user.deleted` | `deleted_user` | `wp-admin/includes/user.php:469` `do_action( 'deleted_user', $id, $reassign, $user )`; multisite `wp-admin/includes/ms.php:211` `do_action( 'deleted_user', $id, null, $user )` | `$id`, `$reassign`, `$user` | `reassign_to`. On a network, nothing while the user can still be read: `wp_delete_user()` only removed them from one site, which `user.removed_from_site` records |
| `user.role_changed` | `set_user_role` | `wp-includes/class-wp-user.php:666` `do_action( 'set_user_role', $this->ID, $role, $old_roles )` | all three | `from` (array), `to` (array); skipped when unchanged or during creation |
| `user.role_changed` | `add_user_role` and `remove_user_role` | `wp-includes/class-wp-user.php:580` `do_action( 'add_user_role', $this->ID, $role )` and `:608` `do_action( 'remove_user_role', $this->ID, $role )` (WordPress 7.2) | both | `from`, `to`, as above. Records `WP_User::add_role()` and `remove_role()`, which is how the REST API gives roles. Skipped inside `set_role()`, which fires both before `set_user_role`. On an addition, `from` also lists the roles taken away earlier in the same request, so roles cleared and given back do not read as a promotion |
| `user.email_changed` | `profile_update` | `wp-includes/user.php:2678` `do_action( 'profile_update', $user_id, $old_user_data, $userdata )` | `$user_id`, `$old_user_data` | `old_hash`, `new_hash` (salted hashes, never addresses; null before the agent has the salt) |
| `user.added_to_site` | `add_user_to_blog` | `wp-includes/ms-functions.php:212` `do_action( 'add_user_to_blog', $user_id, $role, $blog_id )` | all three | `role`; event `blog_id` is the target site |
| `user.removed_from_site` | `remove_user_from_blog` | `wp-includes/ms-functions.php:258` `do_action( 'remove_user_from_blog', $user_id, $blog_id, $reassign )` | `$user_id`, `$blog_id` | none; event `blog_id` is the target site |
| `superadmin.granted` | `granted_super_admin` (substitution) | `wp-includes/capabilities.php:1241` `do_action( 'granted_super_admin', $user_id )` | `$user_id` | none |
| `superadmin.revoked` | `revoked_super_admin` (substitution) | `wp-includes/capabilities.php:1291` `do_action( 'revoked_super_admin', $user_id )` | `$user_id` | none |

## Content (class `content`)

Scope: post types registered with `public => true`, plus `page`, plus the six UAMSWP Find-a-Doc types (`provider`, `location`, `expertise`, `condition`, `treatment`, `clinical-resource`, from `wp-content/plugins/UAMSWP-Find-a-Doc/includes/class.fad-custom-post.php:71` to `:441`). Always skipped: `acf-field-group`, `acf-field`, ACF post type and options page types, `wp_block`, `wp_navigation`, `wp_template`, `wp_template_part`, `wp_global_styles`, font types, `revision`, `nav_menu_item`, `customize_changeset`, `oembed_cache`, `user_request`, and `attachment` (media events cover it). Auto-drafts, revisions, and autosaves never produce post events. Filter: `rollcall_tracked_post_types( bool $tracked, string $post_type )`. On the dev site this tracks `post`, `page`, the six Find-a-Doc types, and `logo-list-item` (public, from UAMSWP Logo List).

Taxonomies: public taxonomies except `nav_menu`, `post_format`, `wp_theme`, `wp_template_part_area`, `wp_pattern_category`, and `link_category`. Filter: `rollcall_tracked_taxonomies( bool $tracked, string $taxonomy )`.

Object fields: `object_type` is the post type, taxonomy, `attachment`, or `nav_menu`; `object_id` the ID; `object_label` the title or name only. Content, excerpts, and meta values are never read into an event. The subject user is the current user (null from cron and some WP-CLI paths).

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `post.published` | `transition_post_status` | `wp-includes/post.php:5922` `do_action( 'transition_post_status', $new_status, $old_status, $post )` | all three | `from_status`. Fires for any move into `publish` except from `publish` (a re-save) and inside `wp_untrash_post()` (a restore, which is `post.restored`). A save that sets a trashed post's status to `publish` counts. Scheduled posts going live count, with no user. |
| `post.updated` | `post_updated` | `wp-includes/post.php:5255` `do_action( 'post_updated', $post_id, $post_after, $post_before )` | all three | `changed`: the subset of `title`, `slug`, `status`, `author`, `template` that differs (may be empty: a save that changed only body text still records who saved it). `to_status` when `status` changed (an unpublish). Only when the post was published and in scope before the save, whatever the save turns it into; a move to trash is `post.trashed` instead. |
| (helper) | `pre_post_update` | `wp-includes/post.php:4993` `do_action( 'pre_post_update', $post_id, $data )` | `$post_id` | Reads the old `_wp_page_template` of a published post (one cached meta read), because core writes the new template (`:5169`) before `post_updated` fires. |
| `post.updated` (template only) | `updated_post_meta`, `added_post_meta` for `_wp_page_template` (addition) | `wp-includes/meta.php:353` `do_action( "updated_{$meta_type}_meta", $meta_id, $object_id, $meta_key, $_meta_value )`; `:168` for `added_` | `$post_id`, `$meta_key`, `$meta_value` | `changed: [template]`, `template`. Only outside a `wp_insert_post()` call, which covers the REST API: the block editor saves the post first and the template after. |
| (helper) | `wp_insert_post_data` filter and `wp_insert_post` action | `wp-includes/post.php:4978` and `:5297` | none | A depth counter marks "inside `wp_insert_post()`", so template meta written during a save is not recorded twice. |
| `post.trashed` | `trashed_post` (substitution) | `wp-includes/post.php:4153` `do_action( 'trashed_post', $post_id, $previous_status )` | both | `from_status`. A save that sets a published post's status to `trash` without `wp_trash_post()` never fires this hook and is recorded from `post_updated`. |
| (helper) | `wp_trash_post` and `untrash_post` | `wp-includes/post.php:4317` `do_action( 'wp_trash_post', $post_id, $previous_status )` and `:4398` `do_action( 'untrash_post', $post_id, $previous_status )` (WordPress 7.2) | `$post_id` | Marks the post as being trashed or restored by core, so the save inside it is not recorded a second time. |
| `post.restored` | `untrashed_post` | `wp-includes/post.php:4253` `do_action( 'untrashed_post', $post_id, $previous_status )` | both | `previous_status`, `to_status` (core restores to `draft` by default since 5.6) |
| `post.deleted` | `before_delete_post` | `wp-includes/post.php:3887` `do_action( 'before_delete_post', $post_id, $post )` | both | `status` at deletion. Attachments never reach this hook (`wp_delete_post()` hands them to `wp_delete_attachment()`). |
| `media.uploaded` | `add_attachment` | `wp-includes/post.php:5209` `do_action( 'add_attachment', $post_id )` | `$post_id` | `mime_type`, `parent_id` |
| `media.deleted` | `delete_attachment` | `wp-includes/post.php:6867` `do_action( 'delete_attachment', $post_id, $post )` | both | `mime_type`, `parent_id` |
| `term.created` | `created_term` | `wp-includes/taxonomy.php:2762` `do_action( 'created_term', $term_id, $tt_id, $taxonomy, $args )` | first three | none; label is the term name |
| `term.deleted` | `delete_term` | `wp-includes/taxonomy.php:2235` `do_action( 'delete_term', $term, $tt_id, $taxonomy, $deleted_term, $object_ids )` | first four | none; label from `$deleted_term` |
| `menu.updated` | `wp_update_nav_menu`, plus `wp_create_nav_menu`, `wp_add_nav_menu_item`, `wp_update_nav_menu_item`, `wp_delete_nav_menu` (additions) | `wp-includes/nav-menu.php:399` (update), `:372` (create), `:562` (add item), `:628` (update item), `:295` (delete); also `wp-admin/includes/nav-menu.php:1512`, `wp-includes/rest-api/endpoints/class-wp-rest-menus-controller.php:456` | menu ID, menu data | `action`: `created`, `items`, `saved`, or `deleted`. Once per menu per request, whichever hook fires first. Deleted menus carry no name (the term is gone when the hook fires). The additions were found in the live run: WP-CLI creates, fills, and deletes menus without ever firing `wp_update_nav_menu`. |

## Platform (class `platform`)

Plugin and theme names come from their file headers (`get_plugin_data()` without markup or translation) and are the `object_label`; the basename or stylesheet is the `object_id`.

| Event | Hook | Core location | Args used | Meta |
|---|---|---|---|---|
| `plugin.activated` | `activated_plugin` | `wp-admin/includes/plugin.php:736` `do_action( 'activated_plugin', $plugin, $network_wide )` | both | `network_wide` |
| `plugin.deactivated` | `deactivated_plugin` | `wp-admin/includes/plugin.php:846` `do_action( 'deactivated_plugin', $plugin, $network_deactivating )` | both | `network_wide` |
| (helper) | `activate_plugin`, `deactivate_plugin` | `wp-admin/includes/plugin.php:694`, `:793` | `$plugin` | Remembers plugins announced this request so the matching `active_plugins` change is not reported twice. Silent (de)activations fire no plugin hook and show up as `option.changed` instead. |
| `plugin.deleted` | `deleted_plugin` (plus `delete_plugin` to read the name first) | `wp-admin/includes/plugin.php:1008` `do_action( 'deleted_plugin', $plugin_file, $deleted )`; `:986` `do_action( 'delete_plugin', $plugin_file )` | both | none; only when `$deleted` is true |
| `plugin.installed`, `plugin.updated`, `theme.installed` (addition), `theme.updated` | `upgrader_process_complete` | `wp-admin/includes/class-wp-upgrader.php:988` `do_action( 'upgrader_process_complete', $this, $options['hook_extra'] )` (and the bulk variants in the plugin and theme upgraders) | both | `version` for one item; for a bulk run one event with `object_label` "N plugins" and `items` (basename to new version, up to 20 of 50). Skipped when `$upgrader->result` is an error. Core and translation runs are skipped (core has its own hook). |
| `theme.switched` | `switch_theme` | `wp-includes/theme.php:875` `do_action( 'switch_theme', $new_name, $new_theme, $old_theme )` | all three | `from` (old stylesheet) |
| `core.updated` | `_core_updated_successfully` | `wp-admin/includes/update-core.php:1918` `do_action( '_core_updated_successfully', $wp_version )` | `$wp_version` | `version` |
| `file.edited` | `wp_ajax_edit-theme-plugin-file` at priority 1, decided at `shutdown` (substitution) | Core has no hook after a successful edit: `wp_edit_theme_plugin_file()` (`wp-admin/includes/file.php:380`) writes the file, runs a loopback check, and restores the old contents if the check fails. | `$_POST['file']`, `plugin` or `theme` (path only, never `newcontent`) | `file`. The agent hashes the target file before core runs and again on `shutdown`; the event is recorded only when the contents changed and stayed changed, so rejected and rolled-back edits produce nothing. |
| `option.changed` | `updated_option`, `added_option` | `wp-includes/option.php:1030` `do_action( 'updated_option', $option, $old_value, $value )`; `:1186` `do_action( 'added_option', $option, $value )` | all | See the watchlist below. `object_type` `option`, `object_id` and label the option name. |
| `option.changed` (network) | `update_site_option_active_sitewide_plugins` | `wp-includes/option.php:2482` `do_action( "update_site_option_{$option}", $option, $value, $old_value, $network_id )` | first three | `added`, `removed`, `network: true` |
| `rollcall.classes_changed` (addition) | Multisite: `add_site_option_rollcall_disabled_classes`, `update_site_option_rollcall_disabled_classes`, `pre_delete_site_option_rollcall_disabled_classes` with `delete_site_option_rollcall_disabled_classes`. Single site: `add_option_rollcall_disabled_classes`, `update_option_rollcall_disabled_classes`, `delete_option` with `delete_option_rollcall_disabled_classes` | `wp-includes/option.php:2482` `do_action( "update_site_option_{$option}", $option, $value, $old_value, $network_id )`; `:2247` `do_action( "add_site_option_{$option}", $option, $value, $network_id )`; `:2306` and `:2352` (pre-delete and delete, `$option, $network_id`); `:1019` `do_action( "update_option_{$option}", $old_value, $value, $option )`; `:1176` `do_action( "add_option_{$option}", $option, $value )`; `:1227` `do_action( 'delete_option', $option )` and `:1264` `do_action( "delete_option_{$option}", $option )` | values | `from` and `to`: sorted lists of switched-off classes. `object_type` `option`, `object_id` `rollcall_disabled_classes`, `object_label` `Roll Call event classes`; the user is whoever made the change. See the event class toggles section. |
| `cron.spawned_manually` | `init` at priority 0 (substitution) | `wp-settings.php:779`; `wp-cron.php:42` defines `DOING_CRON` | none | none; `object_label` `wp-cron.php`. Recorded for an HTTP request to `wp-cron.php` while `DISABLE_WP_CRON` is true, which means it did not come from WordPress's own spawn or from the WP-CLI system cron. Other requests pay two constant checks. |

### option.changed watchlist

| Options | What is sent |
|---|---|
| `siteurl`, `home`, `users_can_register`, `default_role`, `options_google_tag_manager_id`, `options_google_tag_manager_disable` | `old` and `new` (scalars, 200 characters max; `old` null when the option is new) |
| uams-2020 site identity from its ACF options page (`wp-content/themes/uams-2020/functions.php:369` to `:390`), an explicit list: `options_uamswp_template`, `options_uamswp_location`, `options_uamswp_institute`, `options_uamswp_regional_campus`, `options_uamswp_uams_subsite`, `options_uamswp_uamshealth_subsite`, `options_uamswp_inside_subsite`; institute departments `options_uamswp_institute_aging_dept`, `_eye_dept`, `_spine_dept`, `_digi-health_dept`, `_pri_dept`, `_tri_dept`, `_cancer_dept`, `_ichi_dept` (each `options_uamswp_institute_` plus the name); college departments `options_uamswp_uams_cohp_dept`, `_com_dept`, `_con_dept`, `_cop_dept`, `_coph_dept`, `_grad-school_dept`, `_other_dept` (each `options_uamswp_uams_` plus the name). Any other `options_uamswp_` option is not watched (DECISIONS.md 163). | `old` and `new` for scalars; `values: not_scalar` for arrays |
| Names added with the `rollcall_watched_options` filter | Same as the row above. Add only options whose values are safe to send. A name in the Gravity Forms row, `admin_email`, or the plugin lists keeps its own rule even if the filter lists it. |
| `admin_email` | `old_hash`, `new_hash` (salted, never the address) |
| `active_plugins`, `active_sitewide_plugins` | `added` and `removed` basenames, minus plugins already reported by `plugin.activated` or `plugin.deactivated` in the same request |
| Gravity Forms: `rg_gforms_key`, `rg_gforms_license`, `rg_gforms_captcha_public_key`, `rg_gforms_captcha_private_key`, `rg_gforms_captcha_type`, `rg_gforms_currency`, `rg_gforms_default_theme`, `rg_gforms_disable_css`, `rg_gforms_enable_akismet`, `gform_enable_logging`, `gform_enable_noconflict`, `gform_enable_background_updates`, `gform_enable_toolbar_menu`, `gform_enable_dashboard_widget`, `gform_enable_async_notifications`, `gravityformsaddon_gravityformswebapi_settings`, `gf_site_key`, `gf_site_secret` | Name only (`values: withheld`). These hold a license key, reCAPTCHA keys, and the site secret. |

The watch check is a few array lookups (the filtered list is built once per request), so the `updated_option` handler costs almost nothing for the thousands of option writes (transients included) it sees.

## Roster (accounts stream, not events)

`wp roll-call backfill` and the daily `rollcall_cron_roster` send every user on the install to `POST /api/v1/accounts` in pages of 1,000 (see `docs/api.md`). Sources, all batched per page with no blog switching:

| Field | Source |
|---|---|
| user list | `SELECT ID FROM {users}` once per roster, so pages never overlap or skip |
| `user_login`, `display_name`, `registered_at`, `user_email_hash` | `{users}` row (login and display name masked when email-like; email hashed with the hub salt) |
| `roles_by_blog` | `{base_prefix}capabilities` and `{base_prefix}{N}_capabilities` user meta. On a single site only known role slugs count; on a multisite every granted key counts, as in the census. |
| `is_super_admin` | `get_super_admins()` |
| `unfiltered_html_blogs` | Follows `map_meta_cap()` for `unfiltered_html` (`wp-includes/capabilities.php:595`): empty when `DISALLOW_UNFILTERED_HTML`; on a multisite only super admins, listed for the subsites where they hold a role (they can use it on every subsite); on a single site when a role or a user-level cap grants it and no user-level cap denies it. A plugin that filters `map_meta_cap` is not detected. |
| `last_login_at` | The `last_login` user meta written by the uams-2020 theme (`wp-content/themes/uams-2020/lib/users.php:49`), unix time |
| `app_passwords` | `_application_passwords` user meta (`wp-includes/class-wp-application-passwords.php:24`): count and newest `last_used` only |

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
| `wp_trash_post` | `trashed_post` | `wp_trash_post` fires before the trash and the update after it can still fail. `trashed_post` fires only after success. |
| `wp_edit_theme_plugin_file` | Hash before `wp_ajax_edit-theme-plugin-file` (priority 1) and compare at `shutdown` | There is no action named `wp_edit_theme_plugin_file`; it is a function with no hook after the write. Comparing hashes records only edits that were written and not rolled back. |
| (none given) for `cron.spawned_manually` | `init` priority 0 check on `wp-cron.php` requests | Core has no "manual cron" hook. With `DISABLE_WP_CRON` set (as on BigScoots), any HTTP hit on `wp-cron.php` came from outside the system cron. With WP-Cron enabled, WordPress spawns `wp-cron.php` itself on page loads, so nothing is recorded. |
| (addition) | `theme.installed` | `upgrader_process_complete` reports theme installs; recording them costs nothing and closes the gap beside `plugin.installed`. |
| (addition) | `updated_post_meta` / `added_post_meta` for `_wp_page_template` | The REST API (block editor) writes the template after `post_updated` has fired. |

## Failed-login block list (enforcement)

The one thing the agent enforces (SPEC section 6, CLAUDE.md rule 4). The list arrives in each health response (`docs/api.md`) and is stored in the network option `rollcall_blocklist`.

| Hook | Location | What the agent does |
|---|---|---|
| `authenticate`, priority 1 | `wp-includes/pluggable.php:706` `apply_filters( 'authenticate', null, $username, $password )` | Decides once whether `REMOTE_ADDR` (through `rollcall_client_ip`) is on an unexpired entry, and returns a `rollcall_blocked` error if so. Receives only the first argument, never the password. |
| `wp_authenticate_user`, priority 1 (substitution) | `wp-includes/user.php:203` | Returns the same error before the password is checked. |
| `authenticate`, priority `PHP_INT_MAX` (substitution) | same as the first row | Returns the error again, whatever other handlers returned. |

Why three hooks: SPEC names `authenticate` priority 1, but core's `wp_authenticate_username_password` (priority 20, `wp-includes/default-filters.php:516`) ignores an earlier error and checks the password anyway, so a priority-1 error alone never blocks a correct password. Verified live: with only the address blocked, a correct password was refused.

| `wp_authenticate_application_password_errors` (addition) | `wp-includes/user.php:478` | Adds the same error for application passwords (REST and XML-RPC), which core checks outside the `authenticate` chain, before the password is recorded as used. Receives only the error object. |

The refusal fires `wp_login_failed`, so it is recorded as `login.failed` with `reason: rollcall_blocked`. Not affected: sessions already open and cookie authentication. Client addresses in the form `::ffff:a.b.c.d` (dual-stack servers) are treated as plain IPv4. Entries the hub sends are checked again on the agent (no range wider than /24 or /64, no private or loopback addresses, expiry at most 31 days), and the `rollcall_blocklist_enabled` filter turns enforcement off for a site in an emergency.

## Integrations (class `integration`, build step 6)

Gravity Forms and Form Marshal events (and the User Switching `session.switched_*` events above, class `authentication`) load only when those plugins are active (`rollcall_load_integrations` on `plugins_loaded`). UAMSWP MCP forwarding always loads and acts only where an MCP audit table exists.

### Gravity Forms (confirmed against Gravity Forms 3.1.2)

| Event | Hook | Location | Meta |
|---|---|---|---|
| `gf.form_saved` | `gform_after_save_form` (form editor), plus `gform_post_update_form_meta` with `display_meta` (GFAPI, imports) | `includes/save-form/class-gf-form-crud-handler.php:183`, `forms_model.php:2181` | `new` (true only from the editor). Once per form per request. |
| `gf.form_deleted` | `gform_after_delete_form` (title read at `gform_before_delete_form`), and `gform_post_form_trashed` | `forms_model.php:1942`, `:1911`, `:1971` | `action`: `deleted` or `trashed` |
| `gf.form_restored` (addition) | `gform_post_form_restored` | `forms_model.php:2000` | none |
| `gf.entries_exported` | `gform_post_export_entries` (fires once, when the export completes) | `export.php:1273` | `start_date`, `end_date`, `field_count`, `export_id` |
| `gf.notification_changed` | `gform_post_update_form_meta` with `notifications` | `forms_model.php:2181` | `count`, `active`, `names` (up to 20). Never recipients, senders, subjects, or bodies. Once per form per request. |

Object fields for all: `gf_form`, form ID, form title. Entry values, field labels, and notification settings are never read.

### UAMSWP MCP (confirmed against UAMSWP MCP 0.4.1)

| Event | Source | Meta |
|---|---|---|
| `mcp.call` | Rows in `{prefix}uamswp_mcp_audit` (one table per site), read by the shipper's cron run and `wp roll-call ship`, not by a request hook | `ability`, `outcome` (ok, error, held, dry_run, attempt), `duration_ms`, `field_count`, `input_hash` (MCP's own), `audit_id` |

- The user is the row's `user_id`; the time is the row's `created_at`. IP and browser are empty (MCP does not record them).
- Object: the post (ID and title) when the call touched one, otherwise `mcp_ability` and the ability name.
- A bookmark per site (`rollcall_mcp_cursor` network option) records the last forwarded row. MCP writes an `attempt` row and fills it in during the same request, so the forwarder stops at a fresh `attempt` row and forwards it once it is finished or 10 minutes old.
- Each row gets a fixed event ID built from the install, site, and row ID, so forwarding a row twice stores it once. The bookmark moves only after a row is queued, and starts over if the table is emptied or recreated.
- `input_hash` is MCP's unsalted SHA-1 re-hashed with the install key, so a short input cannot be guessed from it. `request_id` drops the client's MCP session ID.
- Not sent: MCP's error message text and the names of the fields a call touched.

### Form Marshal (confirmed against Form Marshal 0.3.1 in `~/Herd/form-marshal`)

One hook, `form_marshal/event ( $action, $data )` (`includes/enforcement/Gatekeeper.php:256`, `:270`; `includes/enforcement/Exceptions.php:192`, `:265`, `:396`, `:424`, `:467`; `includes/admin/FormRequestPage.php:135`).

| Form Marshal action | Event |
|---|---|
| `block` | `form_marshal.blocked` (meta `reason`) |
| `exception_approve` | `form_marshal.exception_granted` (meta `exception_id`) |
| `unblock` | `form_marshal.unblocked` (addition) |
| `exception_request`, `exception_deny`, `exception_revoke`, `exception_refer`, `exception_expire` | `form_marshal.exception_requested`, `_denied`, `_revoked`, `_referred`, `_expired` (additions) |
| `form_request` | `form_marshal.form_requested` (object label is the proposed title) |
| `exception_expiring` | not recorded (a reminder, not a change) |
| anything else | `form_marshal.<action>` |

Never sent: exception notes, intended-use text, conditions, or requester details. Form Marshal is not installed on the dev site, so these events are covered by unit tests only.

## Event class toggles

DECISIONS.md 122. Network Admin > Settings > Roll Call (Settings > Roll Call on a single site) has one form under the status rows. It can switch off the `content`, `platform`, and `integration` classes. `authentication` and `identity` are shown as always on and can never be stored as off.

- Stored in the network option `rollcall_disabled_classes` (a list of class names). Only the three classes above are kept, on save and again on read, so a hand-edited option cannot switch off authentication or identity.
- Saved through `network_admin_edit_rollcall_classes` (multisite) or `admin_post_rollcall_classes` (single site), with a nonce and a check for `manage_network_options` (`manage_options` on a single site).
- Read once per request. An event in a class that is off is not queued at all; nothing is kept to send later.
- Every change to the stored list is recorded as `rollcall.classes_changed` (class `platform`, meta `from` and `to`), whether it came from the form, from `wp site option update` or `delete`, or from code (DECISIONS.md 160, 161). The option hooks do the recording, so a form save is recorded once, and a save that changes nothing (or a hand edit that only adds `authentication`, `identity`, or an unknown name, which are dropped on read) records nothing. On a single site `update_site_option()` fires both the option hooks and the network option hooks, so only the option hooks are used there. The event is collected even while `platform` is off; the `rollcall_collect_event` filter still has the final say over it, as over every event.
- UAMSWP MCP forwarding moves its bookmark past rows while `integration` is off, so switching it back on does not send the backlog.
- `wp roll-call status` and the settings screen show "Event classes off". The health ping sends `disabled_classes` (a list); the hub stores the latest list on the install and shows "Event classes off" on Site health and the site page (DECISIONS.md 151).
- On the hub, `rollcall.classes_changed` (meta `from` and `to`, lists of class names) is in the `platform` class by its `rollcall` prefix, shows its from and to in the Activity feed, and raises `platform_change` unless the person is marked Web Services.
- The form holds no credentials. Hub URL and install key stay `wp-config.php` constants.

## Extension hooks

| Hook | Type | Arguments | Notes |
|---|---|---|---|
| `rollcall_collect_event` | filter | `$collect` (bool), `$name`, `$class` | Final say on whether an event is queued. `$collect` arrives as the event class toggle's answer (always true for `rollcall.classes_changed`), so a filter can turn one event back on in a class that is off, or drop any event, authentication included. |
| `rollcall_watched_options` | filter | `$names` (string[]) | Options whose old and new scalar values `option.changed` sends. Starts as the value options and the uams-2020 identity list in the watchlist above; read once per request. A non-array result watches no value options. Gravity Forms names, `admin_email`, and the plugin lists keep their own rules. |
| `rollcall_event_recorded` | action | `$event` (the normalized array as queued), `$class` | Fires once after each successful queue insert; never for a skipped event or a failed insert. The array carries no content or secrets (same fields as the hub receives). It runs inside the collector's re-entry guard: a listener that calls `Rollcall_Collector::record()` gets `false`. Anything a listener throws is caught, so a listener cannot break a request. v1 attaches nothing. Listeners must follow CLAUDE.md rule 1: no network I/O in a request. |
| `rollcall_policy_enabled` | filter | `$enabled` (false), `$policy`, `$blog_id` | Read by `Rollcall_Policy::enabled( $policy, $blog_id = null )`. Known policies: `terminate_older_session`, `force_reauth_days`, `new_device_email`, `blocklist_thresholds` (SPEC 10 Phase 3). Every policy is off; only a boolean `true` turns one on; unknown names are always off. Nothing in v1 calls it. |

These are the extension points for per-site enforcement in Phase 3. v1 observes only; the failed-login block list keeps its own switch (`rollcall_blocklist_enabled`).

## Found in the live run against the dev site

Agent bugs that showed up only against the real multisite, all fixed:

1. **Password rehash on login looked like a password change.** WordPress 6.8+ rehashes `$P$` (phpass) hashes to bcrypt on the first successful login. Every such login produced `password.changed`. Fixed with the authentication flag above. Verified by forcing a phpass hash on a test user, logging in over HTTP, confirming the hash was rewritten, and confirming no `password.changed` was queued. Two false `password.changed` events from before the fix remain in the local hub (events are append-only).
2. **Logout lost its session link.** The User Switching plugin (network-active on the dev site) unsets the logged-in cookie on `clear_auth_cookie`. Fixed by capturing the token at priority 0 on that hook.
3. **A stale auth cookie exhausted memory.** `record()` looked up the current user, which validated the bad cookie, which fired `auth_cookie_bad_hash`, which called `record()` again, until PHP ran out of memory (HTTP 500 on every request carrying that cookie, for example after a password change). Fixed two ways: `record()` has a re-entry guard, and it skips the current-user lookup when the caller supplies `actor_id`. `agent/tests/run.php` has a regression test that fails without the guard.

Found in the step 6 live run: Gravity Forms passes the notifications meta to `gform_post_update_form_meta` as a JSON string, so the first version counted zero notifications. The summary now decodes it; a unit test covers the string form.

## Known limits

- The queue drops activity rows first at 20,000 rows or 7 days. Above 100,000 rows it drops the oldest rows of any class, so a flood cannot grow the table without limit. Repeated `cron.spawned_manually` rows are collapsed to one per 10 minutes. Every drop is counted in `rollcall_dropped`. The cap rules run every minute on the main site even before `wp-config.php` has the hub constants, because hooks queue events from activation on (DECISIONS.md 164); nothing is sent until the agent is configured.
- `file.edited` hashes a file only for users who hold `edit_plugins` or `edit_themes`, and skips files over 2 MB.

- `gf.form_saved` from GFAPI (not the editor) reports `new: false` even for a brand-new form; the editor passes the real value.
- Content: one block editor save records one `post.updated`, a second one where the editor shows classic meta boxes (the block editor saves them in a request of its own, `?meta-box-loader`), and one with `changed: [template]` when the template changed through the REST API. The meta box request is not skipped: whoever saves the post chooses the address, and that request can change the whole post (DECISIONS.md 135).
- Content: `post.updated` fires for any save of a published post, including saves made by plugins through `wp_update_post()`. `changed` tells a reader whether a tracked field moved.
- Content: `term.created` and `term.deleted` record the current user; terms created during an import show whoever ran it.
- Platform: bulk plugin or theme updates are one event (one queue insert per hook call) with the items in `meta.items`.
- Platform: `core.updated` carries only the new version; the old one is on the previous health ping.
- Platform: `file.edited` needs the edited file to be readable by PHP before and after; edits made over SFTP or by deployment are not WordPress events and are not seen.
- Platform: `cron.spawned_manually` cannot tell a person from an external monitor that polls `wp-cron.php`.
- Roster: a user created while a roster is being sent is not in it. If the hub already knew that user from an event, it may mark the account deleted until the next roster (daily).

- `app_password.used` fires once per REST or XML-RPC request authenticated with an application password. Each is one queue insert; a busy integration can produce many rows.
- `auth.cookie_expired` and `auth.cookie_bad_hash` fire on every request carrying such a cookie until the browser drops it.
- WP-CLI's `wp user create` on a multisite calls `wpmu_create_user()` and then `wp_update_user()`, so one creation also records `password.changed` (`via: system`) and `user.role_changed`. The REST API clears a user's roles and adds each one again, so one change records a `user.role_changed` for each step. `wp user set-role` on a multisite calls `add_user_to_blog()` even for existing members, so it records `user.added_to_site` as well as `user.role_changed`. Both reflect what core actually did.
- A session that starts and ends between two censuses never becomes a hub session row. Its `login.success` and `logout` events still arrive. The census runs right after any shipped batch containing a login or logout, so in practice only sessions shorter than about a minute are missed.
- Events recorded from WP-CLI carry whatever `REMOTE_ADDR` WP-CLI sets (127.0.0.1 on Herd) and the user agent `WP CLI <version>`, which the hub labels `WP-CLI`.
- `user.email_changed` hashes are null if the change happens before the first successful health ping delivers the salt. Other events get `user_email_hash` filled at ship time from `user_id` when the user still exists.
