<?php

/**
 * The content hooks: which posts, media, terms and menus are recorded, and what is sent.
 */
require __DIR__.'/../wp.php';
foreach (['class-settings', 'class-queue', 'class-collector', 'class-content', 'class-policy'] as $file) {
    require __DIR__.'/../../includes/'.$file.'.php';
}

class WP_User
{
    public $ID = 7;

    public $user_login = 'jdoe';

    public $user_email = 'jdoe@example.org';

    public $roles = ['editor'];

    public function exists()
    {
        return true;
    }
}

class WP_Post
{
    public $ID = 0;

    public $post_type = 'page';

    public $post_status = 'publish';

    public $post_title = 'Visiting Hours';

    public $post_name = 'visiting-hours';

    public $post_author = '7';

    public $post_mime_type = '';

    public $post_parent = 0;

    public $post_content = 'body text that is never sent';

    public $kind = '';

    public function __construct($id, array $more = [])
    {
        $this->ID = $id;
        foreach ($more as $key => $value) {
            $this->{$key} = $value;
        }
    }
}

class WP_Term
{
    public $name = '';

    public function __construct($name)
    {
        $this->name = $name;
    }
}

function wp_is_post_revision($post)
{
    return $post->kind === 'revision';
}

function wp_is_post_autosave($post)
{
    return $post->kind === 'autosave';
}

function get_post_type_object($type)
{
    $GLOBALS['type_lookups'][] = $type;
    $public = ['post' => true, 'page' => true, 'private_notes' => false];

    return isset($public[$type]) ? (object) ['public' => $public[$type]] : null;
}

function get_taxonomy($taxonomy)
{
    $public = ['category' => true, 'internal' => false, 'nav_menu' => true];

    return isset($public[$taxonomy]) ? (object) ['public' => $public[$taxonomy]] : false;
}

function get_post($id)
{
    return isset($GLOBALS['posts'][$id]) ? $GLOBALS['posts'][$id] : null;
}

function get_post_status($id)
{
    return isset($GLOBALS['posts'][$id]) ? $GLOBALS['posts'][$id]->post_status : false;
}

function get_post_meta($id, $key, $single = false)
{
    return isset($GLOBALS['templates'][$id]) ? $GLOBALS['templates'][$id] : '';
}

function get_term($id, $taxonomy)
{
    if ($id === 5) {
        return new WP_Term('Cardiology');
    }

    return $id === 6 ? new WP_Error('invalid_term', 'no') : null;
}

function wp_get_nav_menu_object($id)
{
    return $id >= 100 ? false : (object) ['name' => "Menu {$id}"];
}

function post($id, array $more = [])
{
    return $GLOBALS['posts'][$id] = new WP_Post($id, $more);
}

/** Events queued since the last call. */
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

/** The queued events as [name, id, meta]. */
function summary()
{
    return array_map(static function ($e) {
        return [$e['event'], $e['object_id'], $e['meta']];
    }, taken());
}

WP::$current_user = 7;
WP::$users[7] = new WP_User;
$GLOBALS['posts'] = $GLOBALS['templates'] = $GLOBALS['type_lookups'] = [];

Rollcall_Content::init();
check('the hooks, with their arguments', [
    'add_attachment on_add_attachment 10 1',
    'added_post_meta on_post_meta 10 4',
    'before_delete_post on_before_delete 10 2',
    'created_term on_created_term 10 3',
    'delete_attachment on_delete_attachment 10 2',
    'delete_term on_delete_term 10 4',
    'post_updated on_post_updated 10 3',
    'pre_post_update on_pre_post_update 10 1',
    'transition_post_status on_transition 10 3',
    'trashed_post on_trashed 10 2',
    'untrash_post on_untrash_start 10 1',
    'untrashed_post on_untrashed 10 2',
    'updated_post_meta on_post_meta 10 4',
    'wp_add_nav_menu_item on_nav_menu_item 10 1',
    'wp_create_nav_menu on_create_nav_menu 10 2',
    'wp_delete_nav_menu on_delete_nav_menu 10 1',
    'wp_insert_post leave_insert 10 0',
    'wp_insert_post_data enter_insert 10 1',
    'wp_trash_post on_trash_start 10 1',
    'wp_update_nav_menu on_update_nav_menu 10 2',
    'wp_update_nav_menu_item on_nav_menu_item 10 1',
], registered(Rollcall_Content::class));
$hooks = [
    ['transition_post_status', 'on_transition', 3],
    ['wp_insert_post', 'leave_insert', 0],
    ['pre_post_update', 'on_pre_post_update', 1],
    ['post_updated', 'on_post_updated', 3],
    ['updated_post_meta', 'on_post_meta', 4],
    ['added_post_meta', 'on_post_meta', 4],
    ['wp_trash_post', 'on_trash_start', 1],
    ['untrash_post', 'on_untrash_start', 1],
    ['trashed_post', 'on_trashed', 2],
    ['untrashed_post', 'on_untrashed', 2],
    ['before_delete_post', 'on_before_delete', 2],
    ['add_attachment', 'on_add_attachment', 1],
    ['delete_attachment', 'on_delete_attachment', 2],
    ['created_term', 'on_created_term', 3],
    ['delete_term', 'on_delete_term', 4],
    ['wp_update_nav_menu', 'on_update_nav_menu', 2],
    ['wp_create_nav_menu', 'on_create_nav_menu', 2],
    ['wp_add_nav_menu_item', 'on_nav_menu_item', 1],
    ['wp_update_nav_menu_item', 'on_nav_menu_item', 1],
    ['wp_delete_nav_menu', 'on_delete_nav_menu', 1],
    ['wp_insert_post_data', 'enter_insert', 1],
];
foreach ($hooks as [$hook, $method, $args]) {
    $entries = isset(WP::$hooks[$hook][10]) ? WP::$hooks[$hook][10] : [];
    check("{$hook} calls {$method}", true, in_array([[Rollcall_Content::class, $method], $args], $entries, true));
}

// Published.
$page = post(1);
Rollcall_Content::on_transition('publish', 'draft', $page);
$events = taken();
check('one event', 1, count($events));
check('published', ['post.published', 'content', 7, null, 'page', '1', 'Visiting Hours', ['from_status' => 'draft']], [$events[0]['event'], $events[0]['class'], $events[0]['user_id'], $events[0]['actor_id'], $events[0]['object_type'], $events[0]['object_id'], $events[0]['object_label'], $events[0]['meta']]);
check('no content is sent', false, strpos(json_encode($events[0]), 'never sent') !== false);
Rollcall_Content::on_transition('publish', 'publish', $page);
Rollcall_Content::on_transition('publish', 'draft', null);
Rollcall_Content::on_transition('publish', 'draft', post(2, ['post_status' => 'auto-draft']));
Rollcall_Content::on_transition('publish', 'draft', post(2, ['post_status' => 'inherit']));
Rollcall_Content::on_transition('publish', 'draft', post(2, ['kind' => 'revision']));
Rollcall_Content::on_transition('publish', 'draft', post(2, ['kind' => 'autosave']));
Rollcall_Content::on_transition('publish', 'draft', post(2, ['post_type' => 'private_notes']));
Rollcall_Content::on_transition('publish', 'draft', post(2, ['post_type' => 'unregistered']));
check('nothing for out-of-scope posts', [], taken());
$GLOBALS['type_lookups'] = [];
check('a type is looked up once', [false, false, []], [Rollcall_Content::is_tracked_type('unregistered'), Rollcall_Content::is_tracked_type('private_notes'), $GLOBALS['type_lookups']]);
add_filter('rollcall_tracked_post_types', static function ($tracked, $type) {
    return $type === 'filtered_in' ? true : $tracked;
}, 10, 2);
check('the filter can add a type', true, Rollcall_Content::is_tracked_type('filtered_in'));

// Updated.
$GLOBALS['templates'][1] = 'old.php';
Rollcall_Content::on_pre_post_update('1');
$GLOBALS['templates'][1] = 'new.php';
$before = new WP_Post(1);
$after = new WP_Post(1, ['post_title' => 'Visitor Hours']);
Rollcall_Content::on_post_updated('1', $after, $before);
$events = taken();
check('updated', ['post.updated', 'Visitor Hours', ['changed' => ['title', 'template']]], [$events[0]['event'], $events[0]['object_label'], $events[0]['meta']]);
Rollcall_Content::on_post_updated(1, $after, $before);
check('the remembered template is used once', ['title', 'template'], taken()[0]['meta']['changed']);
$GLOBALS['templates'][1] = '';
Rollcall_Content::on_post_updated(1, new WP_Post(1, ['post_status' => 'draft']), $before);
check('a move out of publish names the status', [['post.updated', '1', ['changed' => ['status'], 'to_status' => 'draft']]], summary());
Rollcall_Content::on_post_updated(1, $after, new WP_Post(1, ['post_status' => 'draft']));
Rollcall_Content::on_post_updated(1, $after, null);
Rollcall_Content::on_post_updated(1, $after, new WP_Post(1, ['kind' => 'revision']));
Rollcall_Content::on_post_updated(1, $after, new WP_Post(1, ['post_type' => 'private_notes']));
check('drafts, revisions and out-of-scope posts record nothing', [], taken());

// Anyone who can edit a page chooses the address and the status of the save.
$_GET['meta-box-loader'] = '1';
Rollcall_Content::on_post_updated(1, $after, $before);
Rollcall_Content::on_post_updated(1, $before, $before);
unset($_GET['meta-box-loader']);
check('a save that calls itself the meta box request is recorded', [['post.updated', '1', ['changed' => ['title']]], ['post.updated', '1', ['changed' => []]]], summary());
Rollcall_Content::on_post_updated(1, new WP_Post(1, ['post_status' => 'inherit']), $before);
Rollcall_Content::on_post_updated(1, new WP_Post(1, ['post_status' => 'auto-draft']), $before);
Rollcall_Content::on_post_updated(1, new WP_Post(1, ['post_type' => 'private_notes']), $before);
check('a published page that leaves the scope is recorded', [
    ['post.updated', '1', ['changed' => ['status'], 'to_status' => 'inherit']],
    ['post.updated', '1', ['changed' => ['status'], 'to_status' => 'auto-draft']],
    ['post.updated', '1', ['changed' => []]],
], summary());
Rollcall_Content::on_post_updated('1', new WP_Post(1, ['post_status' => 'trash']), $before);
check('a save that sets the status to trash is recorded', [['post.trashed', '1', ['from_status' => 'publish']]], summary());
$GLOBALS['templates'][3] = 'kept.php';
post(3, ['post_status' => 'draft']);
Rollcall_Content::on_pre_post_update(3);
Rollcall_Content::on_post_updated(3, new WP_Post(3), new WP_Post(3));
check('a template is remembered only for published posts', ['template'], taken()[0]['meta']['changed']);

// Template meta written on its own.
post(1);
Rollcall_Content::on_post_meta(9, '1', '_wp_page_template', str_repeat('t', 120));
check('template meta', [['post.updated', '1', ['changed' => ['template'], 'template' => str_repeat('t', 100)]]], summary());
Rollcall_Content::on_post_meta(9, 1, '_wp_page_template', ['not scalar']);
check('a template that is not text', '', taken()[0]['meta']['template']);
Rollcall_Content::on_post_meta(9, 1, '_edit_lock', 'x');
Rollcall_Content::on_post_meta(9, 404, '_wp_page_template', 'x');
post(4, ['post_status' => 'draft']);
Rollcall_Content::on_post_meta(9, 4, '_wp_page_template', 'x');
check('other keys, missing posts and drafts record nothing', [], taken());
check('post data passes through', ['d'], Rollcall_Content::enter_insert(['d']));
Rollcall_Content::on_post_meta(9, 1, '_wp_page_template', 'x');
check('inside a save, template meta belongs to the save', [], taken());
Rollcall_Content::leave_insert();
Rollcall_Content::leave_insert();
Rollcall_Content::enter_insert([]);
Rollcall_Content::leave_insert();
Rollcall_Content::on_post_meta(9, 1, '_wp_page_template', 'x');
check('the depth never goes below zero', 1, count(taken()));

// Trash, restore, delete.
post(5, ['post_status' => 'trash']);
Rollcall_Content::on_trashed('5', 'publish');
check('trashed', [['post.trashed', '5', ['from_status' => 'publish']]], summary());
$trashed = new WP_Post(5, ['post_status' => 'trash']);
Rollcall_Content::on_trash_start('5');
Rollcall_Content::on_post_updated('5', $trashed, new WP_Post(5));
Rollcall_Content::on_post_updated(6, new WP_Post(6, ['post_status' => 'trash']), new WP_Post(6));
check('the save inside a trashing is not a second event, and another page is still recorded', [['post.trashed', '6', ['from_status' => 'publish']]], summary());
Rollcall_Content::on_trashed('5', 'publish');
Rollcall_Content::on_post_updated(5, $trashed, new WP_Post(5));
check('after the trashing, a save counts again', 2, count(taken()));
post(5, ['post_status' => 'draft']);
Rollcall_Content::on_untrashed(5, 'publish');
check('restored', [['post.restored', '5', ['previous_status' => 'publish', 'to_status' => 'draft']]], summary());
Rollcall_Content::on_transition('publish', 'trash', new WP_Post(5));
check('a save that publishes from trash is recorded', [['post.published', '5', ['from_status' => 'trash']]], summary());
Rollcall_Content::on_untrash_start('5');
Rollcall_Content::on_transition('publish', 'trash', new WP_Post('5'));
Rollcall_Content::on_transition('publish', 'trash', new WP_Post(6));
Rollcall_Content::on_transition('publish', 'draft', new WP_Post(5));
check('the save inside a restore is not a second event, and any other publish is recorded', [['post.published', '6', ['from_status' => 'trash']], ['post.published', '5', ['from_status' => 'draft']]], summary());
Rollcall_Content::on_untrashed('5', 'publish');
Rollcall_Content::on_transition('publish', 'trash', new WP_Post(5));
check('after the restore, a save counts again', 2, count(taken()));
// A trashing of something out of scope still ends.
Rollcall_Content::on_trash_start(404);
Rollcall_Content::on_trashed(404);
Rollcall_Content::on_untrash_start(404);
Rollcall_Content::on_untrashed(404);
Rollcall_Content::on_post_updated(404, new WP_Post(404, ['post_status' => 'trash']), new WP_Post(404));
Rollcall_Content::on_transition('publish', 'trash', new WP_Post(404));
check('an out-of-scope trashing and restore leave nothing behind', 2, count(taken()));
Rollcall_Content::on_before_delete(5, null);
check('deleted, looked up', [['post.deleted', '5', ['status' => 'draft']]], summary());
Rollcall_Content::on_before_delete(6, new WP_Post(6, ['post_status' => 'trash']));
check('deleted, as passed', [['post.deleted', '6', ['status' => 'trash']]], summary());
Rollcall_Content::on_trashed(404);
Rollcall_Content::on_untrashed(404);
Rollcall_Content::on_before_delete(404);
Rollcall_Content::on_trashed(post(7, ['post_status' => 'auto-draft'])->ID);
Rollcall_Content::on_trashed(post(7, ['kind' => 'revision'])->ID);
Rollcall_Content::on_untrashed(post(7, ['kind' => 'autosave'])->ID);
Rollcall_Content::on_before_delete(post(7, ['post_type' => 'attachment'])->ID);
check('nothing for missing or out-of-scope posts', [], taken());

// Media.
post(8, ['post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Map', 'post_mime_type' => 'image/png', 'post_parent' => '1']);
Rollcall_Content::on_add_attachment('8');
$events = taken();
check('uploaded', ['media.uploaded', 'attachment', '8', 'Map', ['mime_type' => 'image/png', 'parent_id' => 1]], [$events[0]['event'], $events[0]['object_type'], $events[0]['object_id'], $events[0]['object_label'], $events[0]['meta']]);
Rollcall_Content::on_delete_attachment(8);
Rollcall_Content::on_delete_attachment(8, get_post(8));
check('deleted media', ['media.deleted', 'media.deleted'], array_column(taken(), 'event'));
Rollcall_Content::on_add_attachment(404);
Rollcall_Content::on_delete_attachment(404);
check('nothing for a missing attachment', [], taken());

// Terms.
Rollcall_Content::on_created_term(5, 0, 'category');
$events = taken();
check('term created', ['term.created', 'category', '5', 'Cardiology', []], [$events[0]['event'], $events[0]['object_type'], $events[0]['object_id'], $events[0]['object_label'], $events[0]['meta']]);
Rollcall_Content::on_created_term(6, 0, 'category');
Rollcall_Content::on_created_term(7, 0, 'category');
check('a term that cannot be read has an empty label', ['', ''], array_column(taken(), 'object_label'));
Rollcall_Content::on_delete_term(5, 0, 'category', new WP_Term('Gone'));
Rollcall_Content::on_delete_term(5, 0, 'category');
check('term deleted', [['term.deleted', 'Gone'], ['term.deleted', '']], array_map(static function ($e) {
    return [$e['event'], $e['object_label']];
}, taken()));
Rollcall_Content::on_created_term(5, 0, 'internal');
Rollcall_Content::on_created_term(5, 0, 'nav_menu');
Rollcall_Content::on_delete_term(5, 0, 'unregistered');
check('private, skipped and unknown taxonomies record nothing', [], taken());
add_filter('rollcall_tracked_taxonomies', static function ($tracked, $taxonomy) {
    return $taxonomy === 'internal' ? true : $tracked;
}, 10, 2);
Rollcall_Content::on_created_term(5, 0, 'internal');
check('the filter can add a taxonomy', 1, count(taken()));

// Menus: one event per menu per request.
Rollcall_Content::on_update_nav_menu('1', ['menu-name' => 'Main']);
Rollcall_Content::on_update_nav_menu(1);
Rollcall_Content::on_nav_menu_item(1);
check('menu saved once', [['menu.updated', '1', ['action' => 'saved']]], summary());
Rollcall_Content::on_create_nav_menu(2, ['menu-name' => 'Footer']);
Rollcall_Content::on_nav_menu_item(3);
Rollcall_Content::on_update_nav_menu(100);
$events = taken();
check('actions', ['created', 'items', 'saved'], array_map(static function ($e) {
    return $e['meta']['action'];
}, $events));
check('labels come from the data, then the menu, else null', ['Footer', 'Menu 3', null], array_column($events, 'object_label'));
Rollcall_Content::on_delete_nav_menu('1');
$events = taken();
check('a deletion is recorded even after a save, without a name', ['deleted', 'nav_menu', null], [$events[0]['meta']['action'], $events[0]['object_type'], $events[0]['object_label']]);
Rollcall_Content::on_nav_menu_item(0);
check('no menu id, no event', [], taken());

// Policies: every one is off unless a filter says exactly true.
WP::$blog_id = 4;
check('off by default', false, Rollcall_Policy::enabled(Rollcall_Policy::NEW_DEVICE_EMAIL));
$asked = [];
add_filter('rollcall_policy_enabled', static function ($on, $policy, $blog_id) use (&$asked) {
    $asked[] = [$policy, $blog_id];

    return $blog_id === 4 ? true : 1;
}, 10, 3);
check('on for the current site', true, Rollcall_Policy::enabled(Rollcall_Policy::NEW_DEVICE_EMAIL));
check('a truthy value that is not true is off', false, Rollcall_Policy::enabled(Rollcall_Policy::FORCE_REAUTH_DAYS, '9'));
check('an unknown name is off and never asked', [false, [['new_device_email', 4], ['force_reauth_days', 9]]], [Rollcall_Policy::enabled('typo'), $asked]);

finish();
