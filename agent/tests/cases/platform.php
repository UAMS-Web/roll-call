<?php

/**
 * The platform hooks: plugins, themes, core, the file editor, watched options and cron hits.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-queue', 'class-collector', 'class-platform'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}

$root = sys_get_temp_dir().'/rollcall-platform-'.getmypid();
foreach (['/plugins/example', '/themes/clinic'] as $dir) {
    mkdir($root.$dir, 0777, true);
}
file_put_contents($root.'/plugins/example/example.php', '<?php // one');
file_put_contents($root.'/plugins/example/bare.php', '<?php');
file_put_contents($root.'/plugins/example/large.php', str_repeat('x', 2097153));
file_put_contents($root.'/themes/clinic/style.css', 'one');
file_put_contents($root.'/outside.txt', 'one');
define('WP_PLUGIN_DIR', $root.'/plugins');
register_shutdown_function(static function () use ($root) {
    foreach (['/plugins/example/example.php', '/plugins/example/bare.php', '/plugins/example/large.php', '/themes/clinic/style.css', '/outside.txt'] as $file) {
        @unlink($root.$file);
    }
    foreach (['/plugins/example', '/plugins', '/themes/clinic', '/themes', ''] as $dir) {
        @rmdir($root.$dir);
    }
});

class WP_Theme
{
    public function __construct(private $stylesheet = '', private $data = null) {}

    public function get_stylesheet()
    {
        return $this->stylesheet;
    }

    public function exists()
    {
        return $this->data !== null;
    }

    public function get($key)
    {
        return isset($this->data[$key]) ? $this->data[$key] : '';
    }
}

function validate_file($file)
{
    return ! empty($GLOBALS['lax_validate']) || strpos($file, '..') === false ? 0 : 1;
}

function get_plugin_data($path, $markup = true, $translate = true)
{
    return basename($path) === 'example.php' ? ['Name' => 'Example Plugin', 'Version' => '2.1'] : ['Name' => ''];
}

function wp_get_theme($stylesheet = null)
{
    return $stylesheet === 'clinic' ? new WP_Theme('clinic', ['Name' => 'Clinic', 'Version' => '3.0']) : new WP_Theme($stylesheet);
}

function get_theme_root($theme = '')
{
    return str_replace('/plugins', '/themes', WP_PLUGIN_DIR);
}

function sanitize_text_field($value)
{
    return trim(strip_tags((string) $value));
}

function current_user_can($cap)
{
    return in_array($cap, $GLOBALS['caps'], true);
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

/** The queued events as [name, type, id, label, meta]. */
function summary()
{
    return array_map(static function ($e) {
        return [$e['event'], $e['object_type'], $e['object_id'], $e['object_label'], $e['meta']];
    }, taken());
}

Rollcall_Platform::init();
check('the hooks, with their arguments', [
    '_core_updated_successfully on_core_updated 10 1',
    'activate_plugin announce_plugin 10 1',
    'activated_plugin on_activated_plugin 10 2',
    'added_option on_added_option 10 2',
    'deactivate_plugin announce_plugin 10 1',
    'deactivated_plugin on_deactivated_plugin 10 2',
    'delete_plugin on_delete_plugin 10 1',
    'deleted_plugin on_deleted_plugin 10 2',
    'init check_cron_request 0 0',
    'switch_theme on_switch_theme 10 3',
    'update_site_option_active_sitewide_plugins on_sitewide_plugins 10 3',
    'updated_option on_updated_option 10 3',
    'upgrader_process_complete on_upgrader_complete 10 2',
    'wp_ajax_edit-theme-plugin-file before_file_edit 1 0',
], registered(Rollcall_Platform::class));
$hooks = [
    ['activate_plugin', 'announce_plugin', 10],
    ['deactivate_plugin', 'announce_plugin', 10],
    ['activated_plugin', 'on_activated_plugin', 10],
    ['deactivated_plugin', 'on_deactivated_plugin', 10],
    ['delete_plugin', 'on_delete_plugin', 10],
    ['deleted_plugin', 'on_deleted_plugin', 10],
    ['upgrader_process_complete', 'on_upgrader_complete', 10],
    ['switch_theme', 'on_switch_theme', 10],
    ['_core_updated_successfully', 'on_core_updated', 10],
    ['wp_ajax_edit-theme-plugin-file', 'before_file_edit', 1],
    ['updated_option', 'on_updated_option', 10],
    ['added_option', 'on_added_option', 10],
    ['update_site_option_active_sitewide_plugins', 'on_sitewide_plugins', 10],
    ['init', 'check_cron_request', 0],
];
foreach ($hooks as [$hook, $method, $priority]) {
    check("{$hook} calls {$method}", true, hooked($hook, [Rollcall_Platform::class, $method], $priority));
}

// Plugins.
Rollcall_Platform::on_activated_plugin('example/example.php', 1);
$events = taken();
check('activated', ['plugin.activated', 'platform', 'plugin', 'example/example.php', 'Example Plugin', ['network_wide' => true]], [$events[0]['event'], $events[0]['class'], $events[0]['object_type'], $events[0]['object_id'], $events[0]['object_label'], $events[0]['meta']]);
Rollcall_Platform::on_deactivated_plugin('example/bare.php');
Rollcall_Platform::on_deactivated_plugin('gone/gone.php');
Rollcall_Platform::on_deactivated_plugin('../outside.txt');
check('without a readable name, the basename', ['example/bare.php', 'gone/gone.php', '../outside.txt'], array_column(taken(), 'object_label'));
Rollcall_Platform::on_delete_plugin('example/example.php');
Rollcall_Platform::on_deleted_plugin('example/example.php', true);
check('deleted keeps the name read before', [['plugin.deleted', 'plugin', 'example/example.php', 'Example Plugin', []]], summary());
Rollcall_Platform::on_delete_plugin('example/example.php');
Rollcall_Platform::on_deleted_plugin('example/example.php', false);
check('a failed deletion records nothing', [], taken());
Rollcall_Platform::on_deleted_plugin('gone/gone.php', true);
check('without the earlier hook, the basename', 'gone/gone.php', taken()[0]['object_label']);

// The upgrader.
$ok = new stdClass;
foreach ([null, ['type' => 'core'], ['type' => 'translation'], ['type' => 'plugin', 'action' => 'delete', 'plugin' => 'a'], ['type' => 'plugin'], ['type' => 'theme']] as $extra) {
    Rollcall_Platform::on_upgrader_complete($ok, $extra);
}
Rollcall_Platform::on_upgrader_complete((object) ['result' => false], ['type' => 'plugin', 'plugin' => 'a']);
Rollcall_Platform::on_upgrader_complete((object) ['result' => new WP_Error('x', 'y')], ['type' => 'plugin', 'plugin' => 'a']);
check('other types, actions, failures and empty runs record nothing', [], taken());
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'plugin', 'plugin' => 'example/example.php']);
check('one plugin, update by default', [['plugin.updated', 'plugin', 'example/example.php', 'Example Plugin', ['version' => '2.1']]], summary());
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'plugin', 'action' => 'install', 'plugins' => ['gone/gone.php']]);
check('one in a list, installed, no version', [['plugin.installed', 'plugin', 'gone/gone.php', 'gone/gone.php', ['version' => '']]], summary());
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'plugin', 'plugins' => ['example/example.php', 'example/bare.php']]);
check('a bulk update', [['plugin.updated', 'plugin', null, '2 plugins', ['items' => ['example/example.php' => '2.1', 'example/bare.php' => '']]]], summary());
$many = array_map(static function ($i) {
    return "p{$i}";
}, range(1, 60));
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'plugin', 'plugins' => $many]);
$events = taken();
check('at most 50 items, 20 with versions', ['50 plugins', 20], [$events[0]['object_label'], count($events[0]['meta']['items'])]);
$installer = new class
{
    public $info = 'example/example.php';

    public function plugin_info()
    {
        return $this->info;
    }

    public function theme_info()
    {
        return $this->info === '' ? false : new WP_Theme('clinic');
    }
};
Rollcall_Platform::on_upgrader_complete($installer, ['type' => 'plugin', 'action' => 'install']);
Rollcall_Platform::on_upgrader_complete($installer, ['type' => 'theme', 'action' => 'install']);
check('an install is read from the upgrader', [['plugin.installed', 'plugin', 'example/example.php', 'Example Plugin', ['version' => '2.1']], ['theme.installed', 'theme', 'clinic', 'Clinic', ['version' => '3.0']]], summary());
$installer->info = '';
Rollcall_Platform::on_upgrader_complete($installer, ['type' => 'plugin', 'action' => 'install']);
Rollcall_Platform::on_upgrader_complete($installer, ['type' => 'theme', 'action' => 'install']);
check('an upgrader with nothing to say', [], taken());
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'theme', 'theme' => 'missing']);
check('a missing theme is labeled by its folder', [['theme.updated', 'theme', 'missing', 'missing', ['version' => '']]], summary());
Rollcall_Platform::on_upgrader_complete($ok, ['type' => 'theme', 'themes' => ['clinic', 'missing']]);
check('two themes', [['theme.updated', 'theme', null, '2 themes', ['items' => ['clinic' => '3.0', 'missing' => '']]]], summary());

// Theme switch and core.
Rollcall_Platform::on_switch_theme('Clinic', new WP_Theme('clinic'), new WP_Theme('old'));
Rollcall_Platform::on_switch_theme('Clinic');
check('theme switched', [['theme.switched', 'theme', 'clinic', 'Clinic', ['from' => 'old']], ['theme.switched', 'theme', '', 'Clinic', ['from' => '']]], summary());
Rollcall_Platform::on_core_updated('6.8.1');
check('core updated', [['core.updated', 'core', '6.8.1', 'WordPress 6.8.1', ['version' => '6.8.1']]], summary());

// The file editor.
$plugin_file = $root.'/plugins/example/example.php';
$edit = static function (array $post) {
    $_POST = $post;
    unset(WP::$hooks['shutdown']);
    Rollcall_Platform::before_file_edit();

    return isset(WP::$hooks['shutdown']);
};
$GLOBALS['caps'] = [];
check('no capability, no hash', false, $edit(['file' => 'example/example.php', 'plugin' => 'example/example.php']));
check('themes need their own capability', false, $edit(['file' => 'style.css', 'theme' => 'clinic']));
$GLOBALS['caps'] = ['edit_plugins', 'edit_themes'];
foreach ([[], ['file' => '../outside.txt', 'theme' => 'clinic'], ['file' => 'style.css'], ['file' => 'style.css', 'theme' => '..'], ['file' => 'missing.php', 'plugin' => 'example/example.php'], ['file' => 'example/large.php', 'plugin' => 'example/example.php'], ['file' => 'example', 'plugin' => 'example/example.php']] as $i => $post) {
    check("request {$i} is not watched", false, $edit($post));
}
// Were validate_file() to pass a path that climbs out, the resolved path is still refused.
$GLOBALS['lax_validate'] = true;
check('a path that resolves outside the plugin folder is not watched', false, $edit(['file' => '../outside.txt', 'plugin' => 'example/example.php']));
$GLOBALS['lax_validate'] = false;
Rollcall_Platform::after_file_edit();
check('nothing watched, nothing recorded', [], taken());
check('an edit is watched until shutdown', true, $edit(['file' => 'example/example.php', 'plugin' => 'example/example.php']));
Rollcall_Platform::after_file_edit();
check('an unchanged file records nothing', [], taken());
$edit(['file' => 'example/example.php', 'plugin' => 'example/example.php']);
file_put_contents($plugin_file, '<?php // two');
Rollcall_Platform::after_file_edit();
check('a changed plugin file', [['file.edited', 'plugin', 'example/example.php', 'example/example.php', ['file' => 'example/example.php']]], summary());
Rollcall_Platform::after_file_edit();
check('once', [], taken());
$edit(['file' => 'style.css', 'theme' => 'clinic']);
file_put_contents($root.'/themes/clinic/style.css', 'two');
Rollcall_Platform::after_file_edit();
check('a changed theme file', [['file.edited', 'theme', 'clinic', 'style.css', ['file' => 'style.css']]], summary());
$edit(['file' => 'style.css', 'theme' => 'clinic']);
rename($root.'/themes/clinic/style.css', $root.'/themes/clinic/moved');
Rollcall_Platform::after_file_edit();
rename($root.'/themes/clinic/moved', $root.'/themes/clinic/style.css');
check('a file that is gone records nothing', [], taken());

// Options.
Rollcall_Platform::on_updated_option('blogname', 'a', 'b');
Rollcall_Platform::on_added_option('blogname', 'a');
check('an unwatched option', [], taken());
Rollcall_Platform::on_updated_option('default_role', 'subscriber', 'editor');
Rollcall_Platform::on_added_option('users_can_register', 1);
check('watched options', [['option.changed', 'option', 'default_role', 'default_role', ['old' => 'subscriber', 'new' => 'editor']], ['option.changed', 'option', 'users_can_register', 'users_can_register', ['old' => null, 'new' => '1']]], summary());
Rollcall_Platform::announce_plugin('announced/a.php');
Rollcall_Platform::on_updated_option('active_plugins', [], ['announced/a.php']);
check('an announced plugin is not an option change', [], taken());
Rollcall_Platform::on_sitewide_plugins('active_sitewide_plugins', ['announced/a.php' => 1], []);
check('nor a network one', [], taken());
Rollcall_Platform::on_sitewide_plugins('active_sitewide_plugins', ['b/b.php' => 1], ['announced/a.php' => 1, 'c/c.php' => 1]);
check('a silent network change', [['option.changed', 'option', 'active_sitewide_plugins', 'active_sitewide_plugins', ['added' => ['b/b.php'], 'removed' => ['c/c.php'], 'network' => true]]], summary());

// A direct hit on wp-cron.php.
Rollcall_Platform::check_cron_request();
define('DOING_CRON', true);
$_SERVER['REQUEST_URI'] = '/wp-cron.php';
Rollcall_Platform::check_cron_request();
check('with WP-Cron enabled, a cron request is normal', [], taken());
define('DISABLE_WP_CRON', true);
unset($_SERVER['REQUEST_URI']);
Rollcall_Platform::check_cron_request();
check('no request URI, no event', [], taken());
$_SERVER['REQUEST_URI'] = '/wp-cron.php?doing_wp_cron=1';
Rollcall_Platform::check_cron_request();
check('a manual hit', [['cron.spawned_manually', 'cron', null, 'wp-cron.php', []]], summary());

// admin_email through the option hook: the addresses are hashed with the stored salt.
$GLOBALS['wpdb']->inserts = [];
WP::$options['rollcall_email_salt'] = 'salt-salt-salt-salt';
Rollcall_Platform::on_updated_option('admin_email', 'old@example.org', 'new@example.org');
$payload = $GLOBALS['wpdb']->inserts[0][1]['payload'];
check('both hashes are sent, and neither address', [true, true, false], [
    strpos($payload, hash_hmac('sha256', 'old@example.org', 'salt-salt-salt-salt')) !== false,
    strpos($payload, hash_hmac('sha256', 'new@example.org', 'salt-salt-salt-salt')) !== false,
    strpos($payload, 'old@example.org') !== false || strpos($payload, 'new@example.org') !== false,
]);

finish();
