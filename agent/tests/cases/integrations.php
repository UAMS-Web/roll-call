<?php

/**
 * Gravity Forms, Form Marshal and the UAMSWP MCP audit forwarder.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-queue', 'class-collector', 'integrations/gravity-forms', 'integrations/form-marshal', 'integrations/uamswp-mcp'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}
define('ROLLCALL_INSTALL_KEY', 'exampleinstall01.not-a-real-secret');

function sanitize_key($key)
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function get_the_title($post_id)
{
    return $post_id === 12 ? 'Visiting Hours' : '';
}

function switch_to_blog($blog_id)
{
    $GLOBALS['switches'][] = $blog_id;
    WP::$blog_id = $blog_id;
}

function restore_current_blog()
{
    $GLOBALS['switches'][] = 'restore';
    WP::$blog_id = 1;
}

function taken()
{
    $db = $GLOBALS['wpdb'];
    $events = [];
    foreach ($db->inserts as [, $data]) {
        $events[] = json_decode($data['payload'], true) + ['class' => $data['event_class']];
    }
    $db->inserts = [];

    return $events;
}

/** The queued events as [name, id, label, meta]. */
function summary()
{
    return array_map(static function ($e) {
        return [$e['event'], $e['object_id'], $e['object_label'], $e['meta']];
    }, taken());
}

$GLOBALS['switches'] = [];

// Gravity Forms, while GFAPI is not there.
Rollcall_Gravity_Forms::init();
check('the Gravity Forms hooks, with their arguments', [
    'gform_after_delete_form on_after_delete_form 10 1',
    'gform_after_save_form on_after_save_form 10 2',
    'gform_before_delete_form remember_title 10 1',
    'gform_post_export_entries on_export 10 5',
    'gform_post_form_restored on_restored 10 1',
    'gform_post_form_trashed on_trashed 10 1',
    'gform_post_update_form_meta on_update_form_meta 10 3',
], registered(Rollcall_Gravity_Forms::class));
foreach ([['gform_after_save_form', 'on_after_save_form'], ['gform_post_update_form_meta', 'on_update_form_meta'], ['gform_before_delete_form', 'remember_title'], ['gform_after_delete_form', 'on_after_delete_form'], ['gform_post_form_trashed', 'on_trashed'], ['gform_post_form_restored', 'on_restored'], ['gform_post_export_entries', 'on_export']] as [$hook, $method]) {
    check("{$hook} calls {$method}", true, hooked($hook, [Rollcall_Gravity_Forms::class, $method]));
}
Rollcall_Gravity_Forms::on_trashed(1);
$events = taken();
check('without GFAPI there is no title', ['gf.form_deleted', 'integration', 'gf_form', '1', null, ['action' => 'trashed']], [$events[0]['event'], $events[0]['class'], $events[0]['object_type'], $events[0]['object_id'], $events[0]['object_label'], $events[0]['meta']]);

// Form Marshal, while GFAPI is not there: a proposed title is used.
Rollcall_Form_Marshal::init();
check('the Form Marshal hook, with its arguments', [
    'form_marshal/event on_event 10 2',
], registered(Rollcall_Form_Marshal::class));
check('the Form Marshal hook', true, hooked('form_marshal/event', [Rollcall_Form_Marshal::class, 'on_event']));
Rollcall_Form_Marshal::on_event('form_request', ['title' => 'Volunteer Signup', 'reason' => 'New Form!', 'note' => 'never read']);
check('a form request', [['form_marshal.form_requested', null, 'Volunteer Signup', ['reason' => 'newform']]], summary());
Rollcall_Form_Marshal::on_event('exception_expiring', []);
Rollcall_Form_Marshal::on_event('');
check('warnings and empty actions are skipped', [], taken());
Rollcall_Form_Marshal::on_event('block', 'not data');
check('no data', [['form_marshal.blocked', null, null, []]], summary());

// Declared inside a function, so that it does not exist for the checks above.
(static function () {
    class GFAPI
    {
        public static function get_form($id)
        {
            return $id < 100 ? ['id' => $id, 'title' => "Form {$id}"] : false;
        }
    }
})();

Rollcall_Form_Marshal::on_event('exception_approve', ['form_id' => '4', 'exception_id' => '9', 'expires_at' => '2026-12-31T00:00:00+00:00', 'reason' => '', 'title' => 'ignored']);
check('an exception', [['form_marshal.exception_granted', '4', 'Form 4', ['exception_id' => 9, 'expires_at' => '2026-12-31T00:00:00+']]], summary());
Rollcall_Form_Marshal::on_event('block', ['form_id' => 404, 'title' => 'ignored']);
check('a form that cannot be read has no label', [['form_marshal.blocked', '404', null, []]], summary());

// Gravity Forms saves.
Rollcall_Gravity_Forms::on_after_save_form(['id' => '2', 'title' => 'Contact'], 1);
Rollcall_Gravity_Forms::on_after_save_form(['id' => 2, 'title' => 'Contact']);
Rollcall_Gravity_Forms::on_update_form_meta(['title' => 'Contact'], 2, 'display_meta');
check('a form is saved once per request', [['gf.form_saved', '2', 'Contact', ['new' => true]]], summary());
Rollcall_Gravity_Forms::on_update_form_meta('not a form', '3', 'display_meta');
check('a title is read when not given', [['gf.form_saved', '3', 'Form 3', ['new' => false]]], summary());
Rollcall_Gravity_Forms::on_after_save_form('not a form');
Rollcall_Gravity_Forms::on_update_form_meta([], 0, 'display_meta');
Rollcall_Gravity_Forms::on_update_form_meta([], 5, 'confirmations');
Rollcall_Gravity_Forms::on_update_form_meta([], 0, 'notifications');
Rollcall_Gravity_Forms::on_trashed(0);
check('no form id, or another meta: nothing', [], taken());
$notifications = [['name' => '<b>Admin</b>', 'to' => 'jdoe@example.org'], ['name' => str_repeat('n', 100), 'isActive' => false], 'junk'];
Rollcall_Gravity_Forms::on_update_form_meta($notifications, '5', 'notifications');
Rollcall_Gravity_Forms::on_update_form_meta($notifications, 5, 'notifications');
check('notifications once, names only', [['gf.notification_changed', '5', 'Form 5', ['count' => 2, 'active' => 1, 'names' => ['Admin', str_repeat('n', 80)]]]], summary());
check('at most 20 names', [25, 20], [Rollcall_Gravity_Forms::notification_summary(array_fill(0, 25, ['name' => 'a']))['count'], count(Rollcall_Gravity_Forms::notification_summary(array_fill(0, 25, ['name' => 'a']))['names'])]);

Rollcall_Gravity_Forms::remember_title('6');
Rollcall_Gravity_Forms::on_after_delete_form(6);
Rollcall_Gravity_Forms::on_after_delete_form(7);
Rollcall_Gravity_Forms::on_restored('8');
check('delete and restore', [['gf.form_deleted', '6', 'Form 6', ['action' => 'deleted']], ['gf.form_deleted', '7', null, ['action' => 'deleted']], ['gf.form_restored', '8', 'Form 8', []]], summary());
Rollcall_Gravity_Forms::on_export(['id' => 9, 'title' => 'Intake'], '2026-01-01', '', ['1', '2'], 'export-1');
Rollcall_Gravity_Forms::on_export(['id' => 9], '', str_repeat('d', 30), '1,2,,3', '');
Rollcall_Gravity_Forms::on_export('not a form');
check('exports', [
    ['gf.entries_exported', '9', 'Intake', ['start_date' => '2026-01-01', 'end_date' => null, 'field_count' => 2, 'export_id' => 'export-1']],
    ['gf.entries_exported', '9', null, ['start_date' => null, 'end_date' => str_repeat('d', 20), 'field_count' => 3, 'export_id' => '']],
], summary());

// The MCP audit forwarder.
function audit($id, array $more = [])
{
    return (object) ($more + ['id' => (string) $id, 'created_at' => '2026-09-28 17:00:00', 'user_id' => '7', 'ability' => 'example/read', 'post_id' => '0', 'outcome' => 'ok', 'input_hash' => 'abc', 'fields' => 'title,content', 'duration_ms' => '15', 'request_id' => 'session-secret:req-1']);
}

WP::reset();
Rollcall_Settings::reset_classes_cache();
$db = $GLOBALS['wpdb'];
check('no audit table, nothing queued', 0, Rollcall_Mcp_Forwarder::collect());
check('the bookmark is saved empty', [], WP::$options['rollcall_mcp_cursor']);

$db->answer('SHOW TABLES', 'wp_uamswp_mcp_audit');
$db->answer('SELECT MAX(id)', '20');
$db->answer('SELECT id, created_at', [audit(11), audit(12, ['post_id' => '12', 'input_hash' => '', 'fields' => null]), audit(13, ['outcome' => 'attempt', 'created_at' => gmdate('Y-m-d H:i:s')]), audit(14)]);
WP::$options['rollcall_mcp_cursor'] = [1 => 10];
check('rows up to the first unfinished one', 2, Rollcall_Mcp_Forwarder::collect());
check('the bookmark stops before it', [1 => 12], WP::$options['rollcall_mcp_cursor']);
check('rows are read after the bookmark, 500 at a time', true, strpos($db->matching('SELECT id, created_at')[0], 'FROM wp_uamswp_mcp_audit WHERE id > 10 ORDER BY id ASC LIMIT 500') !== false);
$events = taken();
check('one forwarded call', [
    'event_id' => Rollcall_Mcp_Forwarder::event_id(1, 11),
    'blog_id' => 1,
    'event' => 'mcp.call',
    'occurred_at' => '2026-09-28T17:00:00.000000Z',
    'ip' => null,
    'user_agent' => null,
    'request_id' => 'req-1',
    'actor_id' => null,
    'object_type' => 'mcp_ability',
    'object_id' => 'example/read',
    'object_label' => null,
    'meta' => ['ability' => 'example/read', 'outcome' => 'ok', 'duration_ms' => 15, 'field_count' => 2, 'input_hash' => substr(hash_hmac('sha256', 'abc', ROLLCALL_INSTALL_KEY), 0, 40), 'audit_id' => 11],
], array_diff_key($events[0], array_flip(['user_id', 'user_login', 'user_email_hash', 'roles', 'class'])));
check('a call on a post', ['post', '12', 'Visiting Hours', null, 0], [$events[1]['object_type'], $events[1]['object_id'], $events[1]['object_label'], $events[1]['meta']['input_hash'], $events[1]['meta']['field_count']]);

WP::$options['rollcall_mcp_cursor'] = 'junk';
$db->answer('SELECT id, created_at', [audit(1, ['post_id' => '99'])]);
Rollcall_Mcp_Forwarder::collect();
check('a bad bookmark starts at zero', true, strpos($db->log[count($db->log) - 1], 'id > 0 ') !== false);
check('a post with no title has no label', null, taken()[0]['object_label']);

WP::$options['rollcall_mcp_cursor'] = [1 => 50];
$db->log = [];
Rollcall_Mcp_Forwarder::collect();
check('a bookmark past the end of the table starts over', true, strpos($db->matching('SELECT id, created_at')[0], 'id > 0 ') !== false);
taken();

WP::$options['rollcall_mcp_cursor'] = [];
$db->answer('SELECT id, created_at', [audit(1), audit(2)]);
$db->insert_result = false;
check('a failed insert stops at that row', [0, [1 => 0]], [Rollcall_Mcp_Forwarder::collect(), WP::$options['rollcall_mcp_cursor']]);
$db->insert_result = 1;
taken();
WP::$options['rollcall_disabled_classes'] = ['integration'];
Rollcall_Settings::reset_classes_cache();
check('switched off, rows are passed by', [0, [1 => 2], []], [Rollcall_Mcp_Forwarder::collect(), WP::$options['rollcall_mcp_cursor'], taken()]);

// Multisite: one table per subsite.
WP::reset();
Rollcall_Settings::reset_classes_cache();
$db = $GLOBALS['wpdb'];
WP::$multisite = true;
$db->answer('SHOW TABLES', ['wp_uamswp_mcp_audit', 'wp_3_uamswp_mcp_audit', 'wp_old_uamswp_mcp_audit']);
$db->answer('SELECT MAX(id)', '1');
$db->answer('SELECT id, created_at', [audit(1, ['post_id' => '12'])]);
check('the main site and numbered subsites', 2, Rollcall_Mcp_Forwarder::collect());
check('a bookmark per site', [1 => 1, 3 => 1], WP::$options['rollcall_mcp_cursor']);
check('titles are read on the right site', [3, 'restore'], $GLOBALS['switches']);
check('events carry their site', [1, 3], array_column(taken(), 'blog_id'));

finish();
