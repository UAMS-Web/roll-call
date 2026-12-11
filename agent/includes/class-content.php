<?php

/**
 * Content events: posts, media, terms, and menus. Titles and IDs only,
 * never content, excerpts, or meta values. Every handler makes at most one
 * queue insert through Rollcall_Collector::record() and returns.
 *
 * Hook list with file and line in core: docs/event-catalog.md.
 */
if (! defined('ABSPATH')) {
    exit;
}

/**
 * Content collector.
 */
class Rollcall_Content
{
    /**
     * Post types that are never tracked, public or not.
     *
     * @var string[]
     */
    const SKIP_POST_TYPES = ['acf-field-group', 'acf-field', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_font_family', 'wp_font_face', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'attachment'];

    /**
     * Post types registered by UAMSWP Find-a-Doc
     * (includes/class.fad-custom-post.php). Tracked even if not public.
     *
     * @var string[]
     */
    const FIND_A_DOC_POST_TYPES = ['provider', 'location', 'expertise', 'condition', 'treatment', 'clinical-resource'];

    /**
     * Taxonomies never tracked.
     *
     * @var string[]
     */
    const SKIP_TAXONOMIES = ['nav_menu', 'post_format', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category', 'link_category'];

    /**
     * Fields compared for post.updated.
     *
     * @var string[]
     */
    const CHANGED_FIELDS = ['title', 'slug', 'status', 'author', 'template'];

    /**
     * Template of published posts captured on pre_post_update, keyed by ID.
     *
     * @var array<int, string>
     */
    private static $template_before = [];

    /**
     * Posts that wp_trash_post() is trashing, keyed by ID. The save inside it
     * belongs to post.trashed, which trashed_post records when it succeeds.
     *
     * @var array<int, bool>
     */
    private static $trashing = [];

    /**
     * Posts that wp_untrash_post() is restoring, keyed by ID. The save inside
     * it belongs to post.restored.
     *
     * @var array<int, bool>
     */
    private static $untrashing = [];

    /**
     * Depth of wp_insert_post() calls in progress (wp_insert_post_data
     * filter up to the wp_insert_post action). Template meta written inside
     * one belongs to that save and is covered by post.updated or
     * post.published.
     *
     * @var int
     */
    private static $insert_depth = 0;

    /**
     * Menus already recorded in this request. Saving a menu fires
     * wp_update_nav_menu twice (menu object, then items).
     *
     * @var array<int, bool>
     */
    private static $menus_done = [];

    /**
     * Per-request cache of post type decisions.
     *
     * @var array<string, bool>
     */
    private static $type_cache = [];

    /**
     * Registers hooks.
     */
    public static function init()
    {
        add_action('transition_post_status', [__CLASS__, 'on_transition'], 10, 3);
        add_filter('wp_insert_post_data', [__CLASS__, 'enter_insert'], 10, 1);
        add_action('wp_insert_post', [__CLASS__, 'leave_insert'], 10, 0);
        add_action('pre_post_update', [__CLASS__, 'on_pre_post_update'], 10, 1);
        add_action('post_updated', [__CLASS__, 'on_post_updated'], 10, 3);
        add_action('updated_post_meta', [__CLASS__, 'on_post_meta'], 10, 4);
        add_action('added_post_meta', [__CLASS__, 'on_post_meta'], 10, 4);
        add_action('wp_trash_post', [__CLASS__, 'on_trash_start'], 10, 1);
        add_action('untrash_post', [__CLASS__, 'on_untrash_start'], 10, 1);
        add_action('trashed_post', [__CLASS__, 'on_trashed'], 10, 2);
        add_action('untrashed_post', [__CLASS__, 'on_untrashed'], 10, 2);
        add_action('before_delete_post', [__CLASS__, 'on_before_delete'], 10, 2);
        add_action('add_attachment', [__CLASS__, 'on_add_attachment'], 10, 1);
        add_action('delete_attachment', [__CLASS__, 'on_delete_attachment'], 10, 2);
        add_action('created_term', [__CLASS__, 'on_created_term'], 10, 3);
        add_action('delete_term', [__CLASS__, 'on_delete_term'], 10, 4);
        add_action('wp_update_nav_menu', [__CLASS__, 'on_update_nav_menu'], 10, 2);
        // Menus changed through WP-CLI, the REST API, or the Customizer never fire
        // wp_update_nav_menu, so creation, item changes, and deletion are hooked too.
        add_action('wp_create_nav_menu', [__CLASS__, 'on_create_nav_menu'], 10, 2);
        add_action('wp_add_nav_menu_item', [__CLASS__, 'on_nav_menu_item'], 10, 1);
        add_action('wp_update_nav_menu_item', [__CLASS__, 'on_nav_menu_item'], 10, 1);
        add_action('wp_delete_nav_menu', [__CLASS__, 'on_delete_nav_menu'], 10, 1);
    }

    /* ------------------------------------------------------------------
     * Pure helpers (unit tested in agent/tests/run.php)
     * ------------------------------------------------------------------ */

    /**
     * Whether a post type is in scope, before the filter.
     *
     * @param  string  $post_type  Post type.
     * @param  bool  $is_public  Whether it was registered with public => true.
     * @return bool
     */
    public static function type_in_scope($post_type, $is_public)
    {
        $post_type = (string) $post_type;
        if ($post_type === '' || in_array($post_type, self::SKIP_POST_TYPES, true)) {
            return false;
        }
        if ($post_type === 'page' || in_array($post_type, self::FIND_A_DOC_POST_TYPES, true)) {
            return true;
        }

        return (bool) $is_public;
    }

    /**
     * Which tracked fields differ between two post snapshots.
     *
     * @param  array  $before  Keys: title, slug, status, author, template.
     * @param  array  $after  Same keys.
     * @return string[]
     */
    public static function changed_fields(array $before, array $after)
    {
        $changed = [];
        foreach (self::CHANGED_FIELDS as $field) {
            $old = isset($before[$field]) ? (string) $before[$field] : '';
            $new = isset($after[$field]) ? (string) $after[$field] : '';
            if ($old !== $new) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    /**
     * Whether a status transition is a publish, and not a re-save of a
     * published post.
     *
     * @param  string  $new_status  New status.
     * @param  string  $old_status  Old status.
     * @return bool
     */
    public static function is_publish_transition($new_status, $old_status)
    {
        return $new_status === 'publish' && $old_status !== 'publish';
    }

    /* ------------------------------------------------------------------
     * Scope
     * ------------------------------------------------------------------ */

    /**
     * Whether events are recorded for a post type. Filter:
     * rollcall_tracked_post_types( bool $tracked, string $post_type ).
     *
     * @param  string  $post_type  Post type.
     * @return bool
     */
    public static function is_tracked_type($post_type)
    {
        $post_type = (string) $post_type;
        if (! isset(self::$type_cache[$post_type])) {
            $object = get_post_type_object($post_type);
            $tracked = self::type_in_scope($post_type, $object && ! empty($object->public));
            self::$type_cache[$post_type] = (bool) apply_filters('rollcall_tracked_post_types', $tracked, $post_type);
        }

        return self::$type_cache[$post_type];
    }

    /**
     * Whether a post is in scope.
     *
     * @param  WP_Post|null  $post  Post.
     * @return bool
     */
    private static function is_tracked_post($post)
    {
        if (! ($post instanceof WP_Post)) {
            return false;
        }
        if (in_array($post->post_status, ['auto-draft', 'inherit'], true)) {
            return false;
        }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return false;
        }

        return self::is_tracked_type($post->post_type);
    }

    /**
     * Whether a taxonomy is in scope. Filter:
     * rollcall_tracked_taxonomies( bool $tracked, string $taxonomy ).
     *
     * @param  string  $taxonomy  Taxonomy.
     * @return bool
     */
    private static function is_tracked_taxonomy($taxonomy)
    {
        $taxonomy = (string) $taxonomy;
        $tracked = false;
        if (! in_array($taxonomy, self::SKIP_TAXONOMIES, true)) {
            $object = get_taxonomy($taxonomy);
            $tracked = $object && ! empty($object->public);
        }

        return (bool) apply_filters('rollcall_tracked_taxonomies', $tracked, $taxonomy);
    }

    /**
     * Snapshot of the tracked fields of a post.
     *
     * @param  WP_Post  $post  Post.
     * @param  string  $template  Template file.
     * @return array
     */
    private static function snapshot($post, $template)
    {
        return [
            'title' => (string) $post->post_title,
            'slug' => (string) $post->post_name,
            'status' => (string) $post->post_status,
            'author' => (string) $post->post_author,
            'template' => (string) $template,
        ];
    }

    /**
     * Records a post event with title and ID only.
     *
     * @param  string  $name  Event name.
     * @param  WP_Post  $post  Post.
     * @param  array  $meta  Meta.
     */
    private static function record_post($name, $post, array $meta = [])
    {
        Rollcall_Collector::record(
            $name,
            'content',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => $post->post_type,
                'object_id' => (int) $post->ID,
                'object_label' => (string) $post->post_title,
                'meta' => $meta,
            ]
        );
    }

    /* ------------------------------------------------------------------
     * Post handlers
     * ------------------------------------------------------------------ */

    /**
     * post.published on any move into publish except a restore, which
     * post.restored covers. A save that sets a trashed post's status is not a
     * restore: untrashed_post never fires for it.
     *
     * @param  string  $new_status  New status.
     * @param  string  $old_status  Old status.
     * @param  WP_Post  $post  Post.
     */
    public static function on_transition($new_status, $old_status, $post)
    {
        if (! self::is_publish_transition($new_status, $old_status) || ! self::is_tracked_post($post)) {
            return;
        }
        if ($old_status === 'trash' && isset(self::$untrashing[(int) $post->ID])) {
            return;
        }
        self::record_post('post.published', $post, ['from_status' => (string) $old_status]);
    }

    /**
     * Marks the start of a wp_insert_post() call. Returns the data unchanged.
     *
     * @param  array  $data  Post data.
     * @return array
     */
    public static function enter_insert($data)
    {
        self::$insert_depth++;

        return $data;
    }

    /**
     * Marks the end of a wp_insert_post() call (also fired by
     * wp_publish_post(), which has no matching filter, hence the floor).
     */
    public static function leave_insert()
    {
        self::$insert_depth = max(0, self::$insert_depth - 1);
    }

    /**
     * Remembers the template of a published post before it is updated.
     * One cached meta read; no write.
     *
     * @param  int  $post_id  Post ID.
     */
    public static function on_pre_post_update($post_id)
    {
        $post_id = (int) $post_id;
        if (get_post_status($post_id) === 'publish') {
            self::$template_before[$post_id] = (string) get_post_meta($post_id, '_wp_page_template', true);
        }
    }

    /**
     * post.updated for posts that were published before the save. Moves to
     * trash are post.trashed. A move out of publish lists `status`.
     *
     * Whoever saves the post chooses the request's address and the post's new
     * status, so neither may decide that nothing is recorded: the scope is
     * the post's before the save, and the block editor's second request (for
     * classic meta boxes) is recorded like any other.
     *
     * @param  int  $post_id  Post ID.
     * @param  WP_Post  $post_after  Post after.
     * @param  WP_Post  $post_before  Post before.
     */
    public static function on_post_updated($post_id, $post_after, $post_before)
    {
        $post_id = (int) $post_id;
        $template_before = isset(self::$template_before[$post_id]) ? self::$template_before[$post_id] : '';
        unset(self::$template_before[$post_id]);

        if (! ($post_before instanceof WP_Post) || $post_before->post_status !== 'publish' || ! self::is_tracked_post($post_before)) {
            return;
        }
        if ($post_after->post_status === 'trash') {
            // A save that sets the status never reaches trashed_post.
            if (! isset(self::$trashing[$post_id])) {
                self::record_post('post.trashed', $post_after, ['from_status' => 'publish']);
            }

            return;
        }
        $template_after = (string) get_post_meta($post_id, '_wp_page_template', true);
        $changed = self::changed_fields(
            self::snapshot($post_before, $template_before),
            self::snapshot($post_after, $template_after)
        );
        $meta = ['changed' => $changed];
        if (in_array('status', $changed, true)) {
            $meta['to_status'] = (string) $post_after->post_status;
        }
        self::record_post('post.updated', $post_after, $meta);
    }

    /**
     * Template changes saved outside wp_insert_post() (the REST API writes
     * the template after the post). Recorded as post.updated with
     * changed = [template].
     *
     * @param  int  $meta_id  Meta ID (unused).
     * @param  int  $post_id  Post ID.
     * @param  string  $meta_key  Meta key.
     * @param  mixed  $meta_value  Meta value.
     */
    public static function on_post_meta($meta_id, $post_id, $meta_key, $meta_value)
    {
        if ($meta_key !== '_wp_page_template') {
            return;
        }
        if (self::$insert_depth > 0) {
            return;
        }
        $post = get_post((int) $post_id);
        if (! $post || $post->post_status !== 'publish' || ! self::is_tracked_post($post)) {
            return;
        }
        self::record_post(
            'post.updated',
            $post,
            [
                'changed' => ['template'],
                'template' => Rollcall_Collector::truncate(is_scalar($meta_value) ? (string) $meta_value : '', 100),
            ]
        );
    }

    /**
     * Marks the start of wp_trash_post().
     *
     * @param  int  $post_id  Post ID.
     */
    public static function on_trash_start($post_id)
    {
        self::$trashing[(int) $post_id] = true;
    }

    /**
     * Marks the start of wp_untrash_post().
     *
     * @param  int  $post_id  Post ID.
     */
    public static function on_untrash_start($post_id)
    {
        self::$untrashing[(int) $post_id] = true;
    }

    /**
     * post.trashed, after the trash succeeded.
     *
     * @param  int  $post_id  Post ID.
     * @param  string  $previous_status  Status before trashing.
     */
    public static function on_trashed($post_id, $previous_status = '')
    {
        unset(self::$trashing[(int) $post_id]);
        $post = get_post((int) $post_id);
        if (! self::is_tracked_post_any_status($post)) {
            return;
        }
        self::record_post('post.trashed', $post, ['from_status' => (string) $previous_status]);
    }

    /**
     * post.restored.
     *
     * @param  int  $post_id  Post ID.
     * @param  string  $previous_status  Status when it was trashed.
     */
    public static function on_untrashed($post_id, $previous_status = '')
    {
        unset(self::$untrashing[(int) $post_id]);
        $post = get_post((int) $post_id);
        if (! self::is_tracked_post_any_status($post)) {
            return;
        }
        self::record_post(
            'post.restored',
            $post,
            [
                'previous_status' => (string) $previous_status,
                'to_status' => (string) $post->post_status,
            ]
        );
    }

    /**
     * post.deleted (permanent). Attachments go through delete_attachment.
     *
     * @param  int  $post_id  Post ID.
     * @param  WP_Post  $post  Post.
     */
    public static function on_before_delete($post_id, $post = null)
    {
        if (! ($post instanceof WP_Post)) {
            $post = get_post((int) $post_id);
        }
        if (! self::is_tracked_post_any_status($post)) {
            return;
        }
        self::record_post('post.deleted', $post, ['status' => (string) $post->post_status]);
    }

    /**
     * Scope check that also accepts trash and draft statuses.
     *
     * @param  WP_Post|null  $post  Post.
     * @return bool
     */
    private static function is_tracked_post_any_status($post)
    {
        if (! ($post instanceof WP_Post) || $post->post_status === 'auto-draft') {
            return false;
        }
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return false;
        }

        return self::is_tracked_type($post->post_type);
    }

    /* ------------------------------------------------------------------
     * Media, terms, menus
     * ------------------------------------------------------------------ */

    /**
     * media.uploaded.
     *
     * @param  int  $post_id  Attachment ID.
     */
    public static function on_add_attachment($post_id)
    {
        $post = get_post((int) $post_id);
        if (! $post) {
            return;
        }
        self::record_media('media.uploaded', $post);
    }

    /**
     * media.deleted.
     *
     * @param  int  $post_id  Attachment ID.
     * @param  WP_Post  $post  Attachment.
     */
    public static function on_delete_attachment($post_id, $post = null)
    {
        if (! ($post instanceof WP_Post)) {
            $post = get_post((int) $post_id);
        }
        if (! $post) {
            return;
        }
        self::record_media('media.deleted', $post);
    }

    /**
     * Records a media event: title and MIME type only.
     *
     * @param  string  $name  Event name.
     * @param  WP_Post  $post  Attachment.
     */
    private static function record_media($name, $post)
    {
        Rollcall_Collector::record(
            $name,
            'content',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'attachment',
                'object_id' => (int) $post->ID,
                'object_label' => (string) $post->post_title,
                'meta' => [
                    'mime_type' => Rollcall_Collector::truncate((string) $post->post_mime_type, 100),
                    'parent_id' => (int) $post->post_parent,
                ],
            ]
        );
    }

    /**
     * term.created.
     *
     * @param  int  $term_id  Term ID.
     * @param  int  $tt_id  Term taxonomy ID (unused).
     * @param  string  $taxonomy  Taxonomy.
     */
    public static function on_created_term($term_id, $tt_id, $taxonomy)
    {
        if (! self::is_tracked_taxonomy($taxonomy)) {
            return;
        }
        $term = get_term((int) $term_id, (string) $taxonomy);
        self::record_term('term.created', (int) $term_id, (string) $taxonomy, ($term && ! is_wp_error($term)) ? $term->name : '');
    }

    /**
     * term.deleted.
     *
     * @param  int  $term_id  Term ID.
     * @param  int  $tt_id  Term taxonomy ID (unused).
     * @param  string  $taxonomy  Taxonomy.
     * @param  WP_Term  $deleted_term  Copy of the deleted term.
     */
    public static function on_delete_term($term_id, $tt_id, $taxonomy, $deleted_term = null)
    {
        if (! self::is_tracked_taxonomy($taxonomy)) {
            return;
        }
        $name = ($deleted_term instanceof WP_Term) ? $deleted_term->name : '';
        self::record_term('term.deleted', (int) $term_id, (string) $taxonomy, $name);
    }

    /**
     * Records a term event.
     *
     * @param  string  $name  Event name.
     * @param  int  $term_id  Term ID.
     * @param  string  $taxonomy  Taxonomy.
     * @param  string  $label  Term name.
     */
    private static function record_term($name, $term_id, $taxonomy, $label)
    {
        Rollcall_Collector::record(
            $name,
            'content',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => $taxonomy,
                'object_id' => $term_id,
                'object_label' => $label,
            ]
        );
    }

    /**
     * menu.updated, once per menu per request.
     *
     * @param  int  $menu_id  Menu ID.
     * @param  array  $menu_data  Menu data.
     */
    public static function on_update_nav_menu($menu_id, $menu_data = [])
    {
        $label = (is_array($menu_data) && ! empty($menu_data['menu-name'])) ? (string) $menu_data['menu-name'] : '';
        self::record_menu((int) $menu_id, 'saved', $label);
    }

    /**
     * menu.updated with action "created".
     *
     * @param  int  $menu_id  Menu ID.
     * @param  array  $menu_data  Menu data.
     */
    public static function on_create_nav_menu($menu_id, $menu_data = [])
    {
        $label = (is_array($menu_data) && ! empty($menu_data['menu-name'])) ? (string) $menu_data['menu-name'] : '';
        self::record_menu((int) $menu_id, 'created', $label);
    }

    /**
     * menu.updated with action "items", when a menu item is added or changed.
     *
     * @param  int  $menu_id  Menu ID.
     */
    public static function on_nav_menu_item($menu_id)
    {
        self::record_menu((int) $menu_id, 'items', '');
    }

    /**
     * menu.updated with action "deleted". The menu term is already gone, so
     * there is no name to send.
     *
     * @param  int  $menu_id  Menu ID.
     */
    public static function on_delete_nav_menu($menu_id)
    {
        $menu_id = (int) $menu_id;
        unset(self::$menus_done[$menu_id]);
        self::record_menu($menu_id, 'deleted', '');
    }

    /**
     * One menu.updated per menu per request, whichever hook fires first.
     *
     * @param  int  $menu_id  Menu ID.
     * @param  string  $action  created, items, saved, or deleted.
     * @param  string  $label  Menu name if known.
     */
    private static function record_menu($menu_id, $action, $label)
    {
        if ($menu_id <= 0 || isset(self::$menus_done[$menu_id])) {
            return;
        }
        self::$menus_done[$menu_id] = true;
        if ($label === '' && $action !== 'deleted') {
            $menu = wp_get_nav_menu_object($menu_id);
            $label = $menu ? (string) $menu->name : '';
        }
        Rollcall_Collector::record(
            'menu.updated',
            'content',
            get_current_user_id(),
            [
                'actor_id' => null,
                'object_type' => 'nav_menu',
                'object_id' => $menu_id,
                'object_label' => $label === '' ? null : $label,
                'meta' => ['action' => $action],
            ]
        );
    }
}
