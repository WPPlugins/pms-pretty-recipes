<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/import/class-import-source.php';
require_once __DIR__ . '/import/class-import-wprm.php';
require_once __DIR__ . '/import/class-import-tasty.php';
require_once __DIR__ . '/import/class-import-wpzoom.php';
require_once __DIR__ . '/import/class-import-create.php';
require_once __DIR__ . '/import/class-import-delicious.php';
require_once __DIR__ . '/import/class-import-cooked.php';
require_once __DIR__ . '/import/class-import-page.php';

/**
 * Converts recipes from other recipe plugins. Preparing a preview never writes anything. Converting is explicit,
 * administrator-only and reversible: the post keeps its ID, URL, date, author, comments and featured image;
 * the other plugin's own data is left untouched. Each plugin is read by a source (includes/import).
 */
final class Import {
    const RECORD = '_pmsrp_import';
    const PATH = '_pmsrp_original_path';
    const ROUTES = 'pmsrp_original_routes';
    const SCAN_LIMIT = 500;
    /** Nutrient keys read by the sources, with the unit added to the value. */
    const NUTRIENTS = array('calories' => 'kcal', 'carbohydrates' => 'g', 'protein' => 'g', 'fat' => 'g', 'saturated_fat' => 'g', 'sugar' => 'g', 'fiber' => 'g', 'sodium' => 'mg', 'cholesterol' => 'mg');

    /** @var Import_Source[]|null */
    private static $sources = null;

    public static function boot(): void {
        add_filter('post_type_link', array(__CLASS__, 'link'), 10, 2);
        add_filter('request', array(__CLASS__, 'route'));
        add_action('template_redirect', array(__CLASS__, 'redirect'));
        add_action('admin_post_pmsrp_import', array(__CLASS__, 'handle_apply'));
        add_action('admin_post_pmsrp_import_undo', array(__CLASS__, 'handle_rollback'));
        add_action('wp_ajax_pmsrp_import_bulk', array(__CLASS__, 'ajax_bulk'));
        add_filter('allowed_block_types_all', array(__CLASS__, 'blocks'), 10, 2);
        Import_Page::boot();
    }

    /** @return Import_Source[] key => source */
    public static function sources(): array {
        if (self::$sources === null) {
            $list = array(new Import_Wprm(), new Import_Tasty(), new Import_Wpzoom(), new Import_Create(), new Import_Delicious(), new Import_Cooked());
            /** Lets add-ons register more sources (instances of Import_Source). */
            $list = apply_filters('pmsrp_import_sources', $list);
            self::$sources = array();
            foreach ((array) $list as $source) if ($source instanceof Import_Source) self::$sources[$source->key()] = $source;
        }
        return self::$sources;
    }

    /** The source that holds a recipe in this post. */
    public static function source_for(\WP_Post $post): ?Import_Source {
        foreach (self::sources() as $source) {
            if (!in_array($post->post_type, array_merge(array('post', 'page'), $source->own_types()), true)) continue;
            if ($source->owns($post)) return $source;
        }
        return null;
    }

    /** Translated nutrition label for a nutrient key. */
    public static function nutrient_label(string $key): string {
        $labels = array(
            'calories' => __('Calories', 'pms-pretty-recipes'), 'carbohydrates' => __('Carbohydrates', 'pms-pretty-recipes'), 'protein' => __('Protein', 'pms-pretty-recipes'),
            'fat' => __('Fat', 'pms-pretty-recipes'), 'saturated_fat' => __('Saturated fat', 'pms-pretty-recipes'), 'sugar' => __('Sugar', 'pms-pretty-recipes'),
            'fiber' => __('Fiber', 'pms-pretty-recipes'), 'sodium' => __('Sodium', 'pms-pretty-recipes'), 'cholesterol' => __('Cholesterol', 'pms-pretty-recipes'),
        );
        return $labels[$key] ?? '';
    }

    /** Card nutrition rows from nutrient values: [['label' => 'Kalorie', 'value' => '250 kcal'], …]. */
    public static function nutrition_rows(array $values): array {
        $rows = array();
        foreach (self::NUTRIENTS as $key => $unit) {
            if (!isset($values[$key]) || !is_numeric($values[$key]) || (float) $values[$key] < 0 || (float) $values[$key] > 1000000) continue;
            $number = (string) round((float) $values[$key], 2);
            $rows[] = array('label' => self::nutrient_label($key), 'value' => $number . ' ' . $unit);
        }
        return $rows;
    }

    public static function safe_path($path): bool {
        return is_string($path) && strlen($path) < 2000 && strpos($path, '/') === 0 && strpos($path, '//') !== 0 && !preg_match('/[\x00-\x20\\\\?#]/', $path);
    }

    /** Converted recipes keep the address they had before. */
    public static function link($url, $post) {
        if (!$post instanceof \WP_Post || $post->post_type !== Content::TYPE) return $url;
        $path = get_post_meta($post->ID, self::PATH, true);
        return self::safe_path($path) ? home_url($path) : $url;
    }

    private static function relative(string $path): string {
        $base = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ($base !== '/' && $base !== '' && strpos($path, $base) === 0) $path = '/' . substr($path, strlen($base));
        return $path;
    }

    public static function route($vars) {
        if (is_admin() || !isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) return $vars;
        $path = wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        if (!is_string($path)) return $vars;
        $path = self::relative($path);
        $routes = get_option(self::ROUTES, array());
        $id = is_array($routes) ? (int) ($routes[$path] ?? ($routes[trailingslashit($path)] ?? 0)) : 0;
        if (!$id || get_post_type($id) !== Content::TYPE || !in_array(get_post_meta($id, self::PATH, true), array($path, trailingslashit($path)), true)) return $vars;
        foreach (array('error', 'name', 'pagename', 'attachment', 'attachment_id', 'category_name', 'year', 'monthnum', 'day', 'post_type') as $key) unset($vars[$key]);
        // A converted recipe post of another plugin (e.g. Cooked) is still matched by that plugin's query variable.
        foreach (get_post_types(array(), 'objects') as $type) if (is_string($type->query_var) && $type->query_var !== '') unset($vars[$type->query_var]);
        $vars['post_type'] = Content::TYPE;
        $vars['p'] = $id;
        return $vars;
    }

    /** The new /recipes/… address of a converted post sends visitors to its original address (301). */
    public static function redirect(): void {
        if (!is_singular(Content::TYPE) || is_preview() || is_feed() || is_embed() || !isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) return;
        $path = get_post_meta(get_queried_object_id(), self::PATH, true);
        if (!self::safe_path($path)) return;
        $current = wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH);
        $target = (string) get_permalink();
        if (is_string($current) && untrailingslashit($current) !== untrailingslashit((string) wp_parse_url($target, PHP_URL_PATH))) {
            wp_safe_redirect($target, 301, 'PMS Pretty Recipes');
            exit;
        }
    }

    public static function blocks($allowed, $context) {
        if (empty($context->post) || $context->post->post_type !== Content::TYPE || $allowed === false) return $allowed;
        if ($allowed === true) $allowed = array_keys(\WP_Block_Type_Registry::get_instance()->get_all_registered());
        $blocked = array();
        foreach (self::sources() as $source) $blocked = array_merge($blocked, $source->blocks());
        return array_values(array_diff((array) $allowed, $blocked));
    }

    /** WP Recipe Maker recipe IDs referenced by a post (kept for add-ons and tests). */
    public static function recipe_ids(string $content): array {
        return Import_Wprm::ids($content);
    }

    /** Post content without the WP Recipe Maker card (kept for add-ons and tests). */
    public static function introduction(string $html): string {
        return (new Import_Wprm())->strip($html);
    }

    public static function source_units(int $source): string {
        return Import_Wprm::units($source);
    }

    /** Posts and pages (or own recipe posts) of every source, with any already converted recipes. */
    public static function candidates(): array {
        $posts = array();
        $sources = array();
        foreach (self::sources() as $key => $source) {
            foreach ($source->candidates() as $id) {
                if (isset($sources[$id]) || count($posts) >= self::SCAN_LIMIT) continue;
                $post = get_post($id);
                if (!$post || get_post_meta($id, self::RECORD, true)) continue;
                $posts[] = $id;
                $sources[$id] = $key;
            }
        }
        $done = get_posts(array('post_type' => Content::TYPE, 'post_status' => 'any', 'numberposts' => self::SCAN_LIMIT, 'fields' => 'ids', 'meta_key' => self::RECORD)); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin screen only.
        return array('posts' => $posts, 'sources' => $sources, 'converted' => array_map('intval', $done));
    }

    private static function cut($value, int $limit): string {
        return mb_substr(trim(is_scalar($value) ? (string) $value : ''), 0, $limit);
    }

    /**
     * Read-only plan for one post. Never creates terms or changes content.
     *
     * @return array|\WP_Error
     */
    public static function plan(int $parent, string $units = '') {
        $post = get_post($parent);
        $source = $post ? self::source_for($post) : null;
        if (!$post || (!$source && !in_array($post->post_type, array('post', 'page'), true))) return new \WP_Error('pmsrp_import_parent', __('Choose a post that contains a recipe from another recipe plugin.', 'pms-pretty-recipes'));
        $plan = array('parent' => $parent, 'title' => $post->post_title, 'plugin' => $source ? $source->label() : '', 'key' => $source ? $source->key() : '', 'source' => 0, 'issues' => array(), 'warnings' => array(), 'data' => Model::defaults(), 'rows' => array(), 'ratings' => 0, 'scores' => array(), 'extra' => array(), 'links' => array('ingredients' => array(), 'equipment' => array()), 'units' => '', 'hash' => '', 'terms' => array(), 'image' => 0);
        if (!$source) {
            $plan['issues'][] = __('No recipe card found in this post.', 'pms-pretty-recipes');
            return $plan;
        }
        $read = $source->read($post);
        $plan['warnings'] = array_values((array) ($read['warnings'] ?? array()));
        if (!empty($read['issues']) || !is_array($read['recipe'] ?? null)) {
            $plan['issues'] = array_values((array) ($read['issues'] ?? array(__('The recipe has an unsupported format.', 'pms-pretty-recipes'))));
            return $plan;
        }
        $r = $read['recipe'];
        $plan['source'] = (int) ($read['source'] ?? 0);
        $plan['hash'] = hash('sha256', (string) wp_json_encode($r) . '|' . hash('sha256', $post->post_content) . '|' . get_post_thumbnail_id($parent) . '|' . $source->key());

        $prefix = 'imp-' . $source->key() . '-' . ($plan['source'] ?: $parent) . '-';
        $plan = self::build($r, $units, $prefix, $plan);
        if ($plan['issues']) return $plan;
        $plan['scores'] = $source->ratings($post, $plan['source']);
        $plan['extra'] = array_slice($source->table_ratings($post, $plan['source']), 0, 2000);
        $plan['ratings'] = count($plan['scores']) + count($plan['extra']);
        $plan['hash'] = hash('sha256', $plan['hash'] . '|' . (string) wp_json_encode($plan['extra']));
        $lost = $source->lost_ratings($post, $plan['source']);
        /* translators: %d: number of ratings */
        if ($lost > 0) $plan['warnings'][] = sprintf(_n('%d star rating is stored outside the comments and cannot be moved.', '%d star ratings are stored outside the comments and cannot be moved.', $lost, 'pms-pretty-recipes'), $lost);
        $links = count($plan['links']['ingredients']) + count($plan['links']['equipment']);
        /* translators: %d: number of links */
        if ($links && !self::keeps_links()) $plan['warnings'][] = sprintf(_n('%d shop link from the recipe card is not moved.', '%d shop links from the recipe card are not moved.', $links, 'pms-pretty-recipes'), $links);
        $plan['image'] = get_post_thumbnail_id($parent) ? 0 : Import_Source::image($r['image'] ?? 0);
        return $plan;
    }

    /**
     * Card data from a neutral recipe (see Import_Source). Fills data, rows, terms, issues and warnings of the plan.
     * Cuts long texts to the card limits; nothing is written.
     */
    public static function build(array $r, string $units, string $prefix, array $plan): array {
        $detected = in_array($r['units'] ?? '', array('metric', 'us'), true) ? $r['units'] : '';
        $plan['units'] = in_array($units, array('metric', 'us', 'unspecified'), true) ? $units : ($detected !== '' ? $detected : 'unspecified');
        if ($detected === '' && $units === '') $plan['warnings'][] = __('The original unit system is unknown, so amounts will not be converted between metric and US. Choose it if you know it.', 'pms-pretty-recipes');

        $v = Model::defaults();
        $v['servings'] = Import_Source::minutes($r['servings'] ?? 0) ?: 4;
        $v['servings_unit'] = self::cut($r['servings_unit'] ?? '', 80);
        foreach (array('prep', 'cook', 'rest') as $k) $v[$k] = Import_Source::minutes($r[$k] ?? 0);
        $v['unit_system'] = $plan['units'];
        $v['summary'] = self::cut($r['summary'] ?? '', 3000);
        $notes = is_string($r['notes'] ?? null) ? trim($r['notes']) : '';
        if (mb_strlen($notes) > 20000) { $plan['warnings'][] = __('The notes were too long and were left out.', 'pms-pretty-recipes'); $notes = ''; }
        $v['notes'] = $notes;
        $v['video'] = Video::clean($r['video'] ?? '');
        $v['nutrition'] = self::nutrition_rows(is_array($r['nutrition'] ?? null) ? $r['nutrition'] : array());
        // A file exported by PMS Pretty Recipes carries the card's own rows and fields.
        if (is_array($r['nutrition_rows'] ?? null)) {
            $v['nutrition'] = array();
            foreach (array_slice($r['nutrition_rows'], 0, 30) as $row) if (is_array($row)) $v['nutrition'][] = array('label' => self::cut($row['label'] ?? '', 80), 'value' => self::cut($row['value'] ?? '', 80));
        }
        $v['difficulty'] = self::cut($r['difficulty'] ?? '', 80);
        foreach (array_slice(is_array($r['faq'] ?? null) ? $r['faq'] : array(), 0, 30) as $f) if (is_array($f) && self::cut($f['q'] ?? '', 300) !== '') $v['faq'][] = array('q' => self::cut($f['q'] ?? '', 300), 'a' => self::cut($f['a'] ?? '', 3000));
        $v['nutrition_basis'] = $v['nutrition'] ? 'serving' : 'unspecified';
        $v['nutrition_reference'] = self::cut($r['nutrition_reference'] ?? '', 120);

        $groups = is_array($r['groups'] ?? null) ? $r['groups'] : array();
        if (count($groups) > Model::MAX_GROUPS) { $plan['issues'][] = __('The recipe has too many ingredient groups.', 'pms-pretty-recipes'); return $plan; }
        $dictionary = Ingredients::dictionary();
        $n = 0;
        foreach ($groups as $g) {
            if (!is_array($g) || !is_array($g['items'] ?? null)) continue;
            $group = array('title' => self::cut($g['title'] ?? '', 150), 'items' => array());
            foreach ($g['items'] as $i) {
                if (!is_array($i)) continue;
                $name = self::cut(Import_Source::plain($i['name'] ?? ''), 200);
                if ($name === '') continue;
                if (++$n > Model::MAX_ITEMS || count($group['items']) >= Model::MAX_GROUP_ITEMS) { $plan['issues'][] = __('The recipe has too many ingredients.', 'pms-pretty-recipes'); return $plan; }
                $known = array_values(array_unique($dictionary[Ingredients::key($name)] ?? array()));
                /* translators: %s: ingredient name */
                if (count($known) > 1) $plan['issues'][] = sprintf(__('“%s” matches more than one library ingredient. Fix the aliases first.', 'pms-pretty-recipes'), $name);
                $plan['rows'][] = array('name' => $name, 'library' => $known[0] ?? 0);
                $link = self::shop_link($i['link'] ?? '');
                if ($link !== '') $plan['links']['ingredients'][$prefix . $n] = $link;
                $group['items'][] = array('id' => $prefix . $n, 'name' => $name, 'amount' => self::cut(Import_Source::plain($i['amount'] ?? ''), 64), 'unit' => self::cut(Import_Source::plain($i['unit'] ?? ''), 60), 'notes' => self::cut(Import_Source::plain($i['notes'] ?? ''), 600), 'ingredient_ids' => array(), 'optional' => !empty($i['optional']));
            }
            if ($group['items']) $v['groups'][] = $group;
        }
        $n = 0;
        foreach (is_array($r['steps'] ?? null) ? $r['steps'] : array() as $s) {
            if (!is_array($s)) continue;
            $text = self::cut($s['text'] ?? '', 8000);
            if ($text === '') continue;
            if (++$n > Model::MAX_STEPS) { $plan['issues'][] = __('The recipe has too many steps.', 'pms-pretty-recipes'); return $plan; }
            $html = is_string($s['html'] ?? null) && mb_strlen($s['html']) <= 16000 ? $s['html'] : '';
            $v['steps'][] = array('id' => $prefix . 'step-' . $n, 'group' => self::cut($s['group'] ?? '', 150), 'title' => self::cut($s['title'] ?? '', 200), 'text' => $text, 'html' => $html, 'timer' => is_numeric($s['timer'] ?? null) && (float) $s['timer'] >= 0 && (float) $s['timer'] <= 604800 ? (float) $s['timer'] : 0, 'tip' => self::cut($s['tip'] ?? '', 500), 'image' => Import_Source::image($s['image'] ?? 0));
        }
        foreach (array_slice(is_array($r['equipment'] ?? null) ? $r['equipment'] : array(), 0, 50) as $e) {
            $e = self::cut(Import_Source::plain($e), 200);
            if ($e !== '') $v['equipment'][] = $e;
        }
        foreach (is_array($r['equipment_links'] ?? null) ? array_slice($r['equipment_links'], 0, 50, true) : array() as $name => $url) {
            $name = self::cut(Import_Source::plain((string) $name), 200);
            $url = self::shop_link($url);
            if ($url !== '' && in_array($name, $v['equipment'], true)) $plan['links']['equipment'][$name] = $url;
        }
        if (!$v['groups'] || !$v['steps']) $plan['issues'][] = __('The recipe has no ingredients or no steps.', 'pms-pretty-recipes');
        if ($plan['issues']) return $plan;
        $valid = Model::validate($v, true);
        if (is_wp_error($valid)) $plan['issues'][] = $valid->get_error_message();
        else $plan['data'] = $valid;
        foreach (array('pmsrp_dish', 'pmsrp_cuisine', 'pmsrp_diet') as $taxonomy) {
            $names = array_values(array_unique(array_filter(array_map(static function ($n) { return self::cut($n, 100); }, (array) ($r['terms'][$taxonomy] ?? array())))));
            if ($names) $plan['terms'][$taxonomy] = array_slice($names, 0, Classification::MAX_TERMS);
        }
        return $plan;
    }

    /** @return array|\WP_Error */
    public static function apply(int $parent, string $hash, string $units) {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $parent)) return new \WP_Error('pmsrp_import_permission', __('Administrator access is required.', 'pms-pretty-recipes'));
        if (get_post_meta($parent, self::RECORD, true)) return new \WP_Error('pmsrp_import_done', __('This post has already been converted.', 'pms-pretty-recipes'));
        $plan = self::plan($parent, $units);
        if (is_wp_error($plan)) return $plan;
        if ($plan['issues']) return new \WP_Error('pmsrp_import_issues', implode(' ', $plan['issues']));
        if (!hash_equals($plan['hash'], $hash)) return new \WP_Error('pmsrp_import_stale', __('The post or recipe changed after the preview. Review it again.', 'pms-pretty-recipes'));
        $post = get_post($parent);
        $source = self::sources()[$plan['key']];
        $path = self::relative((string) wp_parse_url((string) get_permalink($parent), PHP_URL_PATH));
        $routes = get_option(self::ROUTES, array());
        if (!self::safe_path($path) || !is_array($routes) || count($routes) > 10000 || (isset($routes[$path]) && (int) $routes[$path] !== $parent)) return new \WP_Error('pmsrp_import_path', __('The original address cannot be kept.', 'pms-pretty-recipes'));

        $created = array();
        $data = self::bind($plan['data'], $plan['rows'], $created);
        if (is_wp_error($data)) return $data;
        $intro = $source->strip($post->post_content);
        $comments = array();
        foreach ($plan['scores'] as $comment => $score) {
            $c = get_comment((int) $comment);
            if ($c && (int) $c->comment_post_ID === $parent) $comments[(int) $comment] = $c->comment_type;
        }
        $record = array(
            'version' => 2, 'plugin' => $source->key(), 'source' => $plan['source'], 'type' => $post->post_type, 'content' => $post->post_content,
            'content_sha256' => hash('sha256', $post->post_content), 'after_sha256' => hash('sha256', $intro),
            'modified' => $post->post_modified, 'modified_gmt' => $post->post_modified_gmt, 'thumbnail' => (int) get_post_thumbnail_id($parent), 'thumbnail_added' => (int) $plan['image'],
            'path' => $path, 'created_terms' => $created, 'comments' => $comments,
            'data_exists' => metadata_exists('post', $parent, Content::META), 'data' => get_post_meta($parent, Content::META, true),
            'terms_before' => self::terms_of($parent),
        );
        update_post_meta($parent, self::RECORD, wp_slash($record));
        if (get_post_meta($parent, self::RECORD, true) !== $record) return new \WP_Error('pmsrp_import_record', __('The undo record could not be saved, so nothing was changed.', 'pms-pretty-recipes'));
        $changed = wp_update_post(wp_slash(array('ID' => $parent, 'post_type' => Content::TYPE, 'post_content' => $intro)), true);
        clean_post_cache($parent);
        if ($record['thumbnail_added']) set_post_thumbnail($parent, $record['thumbnail_added']);
        $expected = $record['thumbnail_added'] ?: $record['thumbnail'];
        if (is_wp_error($changed) || !Model::save($parent, $data) || hash('sha256', get_post($parent)->post_content) !== $record['after_sha256'] || (int) get_post_thumbnail_id($parent) !== $expected) {
            self::rollback($parent, true);
            return new \WP_Error('pmsrp_import_failed', __('The conversion failed and was undone.', 'pms-pretty-recipes'));
        }
        update_post_meta($parent, self::PATH, $path);
        $routes[$path] = $parent;
        update_option(self::ROUTES, $routes, false);
        foreach ($plan['terms'] as $taxonomy => $names) {
            if (!$names || !taxonomy_exists($taxonomy)) continue;
            $ids = array();
            foreach ($names as $name) {
                $term = term_exists($name, $taxonomy);
                if (!$term) $term = wp_insert_term($name, $taxonomy);
                if (!is_wp_error($term)) $ids[] = (int) $term['term_id'];
            }
            wp_set_object_terms($parent, $ids, $taxonomy);
        }
        foreach (array_keys($comments) as $comment) {
            wp_update_comment(array('comment_ID' => $comment, 'comment_type' => Ratings::TYPE));
            update_comment_meta($comment, Ratings::SCORE, (int) $plan['scores'][$comment]);
        }
        $added = self::add_ratings($parent, $plan['extra'], $source->key());
        $kept = false;
        if (($plan['links']['ingredients'] || $plan['links']['equipment']) && self::keeps_links()) {
            /** Pro stores the shop links as affiliate links when the recipe has none yet. */
            $kept = (bool) apply_filters('pmsrp_import_links', false, $parent, $plan['links']);
        }
        if ($added || $kept) {
            $record['added_comments'] = $added;
            $record['links_added'] = $kept;
            update_post_meta($parent, self::RECORD, wp_slash($record));
        }
        Ratings::flush();
        return array('id' => $parent, 'url' => (string) get_permalink($parent), 'created' => count($created), 'ratings' => count($comments) + count($added));
    }

    /**
     * Links every ingredient row to the library (existing match, or a new library ingredient) and validates.
     * New library terms are added to $created so an undo can remove them.
     *
     * @return array|\WP_Error
     */
    public static function bind(array $data, array $rows, array &$created) {
        $n = 0;
        foreach ($data['groups'] as &$group) {
            foreach ($group['items'] as &$row) {
                $library = (int) ($rows[$n++]['library'] ?? 0);
                if (!$library) {
                    $term = Ingredients::resolve($row['name']);
                    if (is_wp_error($term)) {
                        $term = Ingredients::resolve(self::label($row['name']), true);
                        if (!is_wp_error($term)) $created[] = $term;
                    }
                    if (is_wp_error($term)) return $term;
                    $library = $term;
                }
                $row['ingredient_ids'] = array($library);
            }
            unset($row);
        }
        unset($group);
        return Model::validate($data);
    }

    /** Recipe classification of a post before the conversion (restored on undo). */
    private static function terms_of(int $id): array {
        $out = array();
        foreach (array('pmsrp_dish', 'pmsrp_cuisine', 'pmsrp_diet') as $taxonomy) {
            $ids = taxonomy_exists($taxonomy) ? wp_get_object_terms($id, $taxonomy, array('fields' => 'ids')) : array();
            $out[$taxonomy] = is_wp_error($ids) ? array() : array_map('intval', $ids);
        }
        return $out;
    }

    /** First letter upper case for new library names ("onions" → "Onions"); the recipe keeps its own wording. */
    /** A shop link from the other plugin: http(s) only, or ''. */
    public static function shop_link($url): string {
        if (is_array($url)) $url = $url['url'] ?? '';
        if (!is_string($url)) return '';
        $url = trim($url);
        if (strlen($url) > 500 || !preg_match('~^https?://[^\s/]+\.[^\s/]+~i', $url)) return '';
        return (string) esc_url_raw($url, array('http', 'https'));
    }

    /** Whether shop links can be kept (Pro adds them to its affiliate links). */
    public static function keeps_links(): bool {
        return (bool) apply_filters('pmsrp_import_keeps_links', false);
    }

    private static function label(string $name): string {
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    /** New approved rating comments for ratings that lived in the other plugin's table. Returns their IDs. */
    private static function add_ratings(int $parent, array $ratings, string $key): array {
        $ids = array();
        foreach ($ratings as $r) {
            if (!is_array($r) || (int) ($r['score'] ?? 0) < 1 || (int) $r['score'] > 5) continue;
            $date = (string) ($r['date'] ?? '');
            $user = (int) ($r['user'] ?? 0);
            $args = array(
                'comment_post_ID' => $parent, 'comment_type' => Ratings::TYPE, 'comment_approved' => 1,
                'comment_author' => (string) ($r['name'] ?? ''), 'comment_author_email' => (string) ($r['email'] ?? ''), 'comment_content' => (string) ($r['text'] ?? ''),
                'user_id' => $user && get_userdata($user) ? $user : 0, 'comment_agent' => '', 'comment_author_IP' => '',
            );
            if ($date !== '') { $args['comment_date'] = $date; $args['comment_date_gmt'] = get_gmt_from_date($date); }
            $id = wp_insert_comment(wp_slash($args));
            if (!$id) continue;
            add_comment_meta((int) $id, Ratings::SCORE, (int) $r['score']);
            add_comment_meta((int) $id, '_pmsrp_imported', $key);
            $ids[] = (int) $id;
        }
        return $ids;
    }

    /** Restores the post exactly. Refuses when the introduction or picture changed after the conversion (unless forced internally). */
    public static function rollback(int $id, bool $force = false): bool {
        if (!current_user_can('manage_options') || !current_user_can('edit_post', $id)) return false;
        $v = get_post_meta($id, self::RECORD, true);
        if (!is_array($v) || !isset($v['content'], $v['type'])) return false;
        $added = (int) ($v['thumbnail_added'] ?? 0);
        if (!$force && (hash('sha256', get_post($id)->post_content) !== $v['after_sha256'] || (int) get_post_thumbnail_id($id) !== ($added ?: (int) $v['thumbnail']))) return false;
        $restored = wp_update_post(wp_slash(array('ID' => $id, 'post_type' => $v['type'], 'post_content' => $v['content'])), true);
        if (is_wp_error($restored)) return false;
        global $wpdb;
        $wpdb->update($wpdb->posts, array('post_modified' => $v['modified'], 'post_modified_gmt' => $v['modified_gmt']), array('ID' => $id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- restore exact dates; wp_update_post always sets now.
        clean_post_cache($id);
        if ($added && (int) get_post_thumbnail_id($id) === $added) {
            if ((int) $v['thumbnail']) set_post_thumbnail($id, (int) $v['thumbnail']);
            else delete_post_thumbnail($id);
        }
        if ($v['data_exists']) update_post_meta($id, Content::META, wp_slash($v['data']));
        else delete_post_meta($id, Content::META);
        delete_post_meta($id, Content::SCHEMA_META);
        wp_set_object_terms($id, array(), Ingredients::TAXONOMY);
        foreach ((array) ($v['terms_before'] ?? array()) as $taxonomy => $ids) if (taxonomy_exists($taxonomy)) wp_set_object_terms($id, array_map('intval', (array) $ids), $taxonomy);
        foreach ((array) $v['comments'] as $comment => $type) {
            wp_update_comment(array('comment_ID' => (int) $comment, 'comment_type' => (string) $type));
            delete_comment_meta((int) $comment, Ratings::SCORE);
        }
        foreach ((array) ($v['added_comments'] ?? array()) as $comment) {
            $c = get_comment((int) $comment);
            if ($c && (int) $c->comment_post_ID === $id && $c->comment_type === Ratings::TYPE && get_comment_meta((int) $comment, '_pmsrp_imported', true) !== '') wp_delete_comment((int) $comment, true);
        }
        if (!empty($v['links_added'])) do_action('pmsrp_import_links_undo', $id);
        $routes = get_option(self::ROUTES, array());
        if (is_array($routes) && (int) ($routes[$v['path']] ?? 0) === $id) {
            unset($routes[$v['path']]);
            update_option(self::ROUTES, $routes, false);
        }
        delete_post_meta($id, self::PATH);
        if (hash('sha256', get_post($id)->post_content) !== $v['content_sha256']) return false;
        delete_post_meta($id, self::RECORD);
        foreach ((array) $v['created_terms'] as $term) {
            $t = get_term((int) $term, Ingredients::TAXONOMY);
            if ($t && !is_wp_error($t) && !$t->count) wp_delete_term((int) $term, Ingredients::TAXONOMY);
        }
        Ratings::flush();
        return true;
    }

    private static function back(array $args): void {
        wp_safe_redirect(add_query_arg($args, Admin::url('import')));
        exit;
    }

    public static function handle_apply(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_import');
        $parent = isset($_POST['post']) ? absint($_POST['post']) : 0;
        $hash = isset($_POST['hash']) && is_string($_POST['hash']) ? sanitize_key(wp_unslash($_POST['hash'])) : '';
        $units = isset($_POST['units']) && is_string($_POST['units']) ? sanitize_key(wp_unslash($_POST['units'])) : '';
        if (empty($_POST['backup'])) self::back(array('preview' => $parent, 'units' => $units, 'pmsrp_error' => 'backup'));
        $result = self::apply($parent, $hash, $units);
        if (is_wp_error($result)) {
            set_transient('pmsrp_import_error_' . get_current_user_id(), $result->get_error_message(), 300);
            self::back(array('preview' => $parent, 'units' => $units, 'pmsrp_error' => 'failed'));
        }
        self::back(array('converted' => $parent));
    }

    public static function handle_rollback(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_import_undo');
        $id = isset($_POST['post']) ? absint($_POST['post']) : 0;
        self::back(self::rollback($id) ? array('restored' => $id) : array('pmsrp_error' => 'undo'));
    }

    /** One step of “Convert all” / “Undo all”: one post per request, so long lists never time out. */
    public static function ajax_bulk(): void {
        if (!current_user_can('manage_options')) wp_send_json_error(array('message' => __('Administrator access is required.', 'pms-pretty-recipes')), 403);
        check_ajax_referer('pmsrp_import_bulk');
        $id = isset($_POST['post']) ? absint($_POST['post']) : 0;
        $mode = isset($_POST['mode']) && is_string($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';
        if ($mode === 'undo') {
            if (self::rollback($id)) wp_send_json_success(array('status' => 'done'));
            wp_send_json_success(array('status' => 'skipped', 'message' => __('The conversion could not be undone automatically, because the recipe was edited afterwards.', 'pms-pretty-recipes')));
        }
        if ($mode !== 'convert') wp_send_json_error(array('message' => __('Unknown action.', 'pms-pretty-recipes')), 400);
        $plan = self::plan($id);
        if (is_wp_error($plan)) wp_send_json_success(array('status' => 'skipped', 'message' => $plan->get_error_message()));
        if ($plan['issues']) wp_send_json_success(array('status' => 'skipped', 'message' => implode(' ', $plan['issues'])));
        $result = self::apply($id, $plan['hash'], $plan['units']);
        if (is_wp_error($result)) wp_send_json_success(array('status' => 'skipped', 'message' => $result->get_error_message()));
        wp_send_json_success(array('status' => 'done', 'url' => $result['url']));
    }

    /** Import tab of the PMS Pretty Recipes page. */
    public static function render(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen state; every change goes through nonce-checked handlers.
        $preview = isset($_GET['preview']) ? absint($_GET['preview']) : 0;
        $units = isset($_GET['units']) && is_string($_GET['units']) ? sanitize_key(wp_unslash($_GET['units'])) : '';
        $error = isset($_GET['pmsrp_error']) && is_string($_GET['pmsrp_error']) ? sanitize_key(wp_unslash($_GET['pmsrp_error'])) : '';
        if (isset($_GET['converted'])) echo '<div class="notice notice-success"><p>' . esc_html__('The post is now a recipe. Its address, date, author, comments and picture are unchanged.', 'pms-pretty-recipes') . ' <a href="' . esc_url((string) get_permalink(absint($_GET['converted']))) . '">' . esc_html__('View recipe', 'pms-pretty-recipes') . '</a></p></div>';
        if (isset($_GET['restored'])) echo '<div class="notice notice-success"><p>' . esc_html__('The conversion was undone and the original post restored.', 'pms-pretty-recipes') . '</p></div>';
        // phpcs:enable
        if ($error === 'backup') echo '<div class="notice notice-error"><p>' . esc_html__('Confirm that you have a fresh database backup first.', 'pms-pretty-recipes') . '</p></div>';
        if ($error === 'undo') echo '<div class="notice notice-error"><p>' . esc_html__('The conversion could not be undone automatically, because the recipe was edited afterwards. Restore it from your backup if needed.', 'pms-pretty-recipes') . '</p></div>';
        if ($error === 'failed') {
            $message = get_transient('pmsrp_import_error_' . get_current_user_id());
            delete_transient('pmsrp_import_error_' . get_current_user_id());
            echo '<div class="notice notice-error"><p>' . esc_html(is_string($message) ? $message : __('The conversion failed.', 'pms-pretty-recipes')) . '</p></div>';
        }
        if ($preview) {
            self::render_preview($preview, $units);
            return;
        }
        if (Import_Page::render_preview()) return;
        $found = self::candidates();
        $sources = self::sources();
        $names = implode(', ', array_map(static function ($s) { return $s->label(); }, $sources));
        /* translators: %s: list of recipe plugins */
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Switch from another recipe plugin', 'pms-pretty-recipes') . '</h3><p>' . esc_html(sprintf(__('Converts recipes from %s. The address, date, author, comments, star ratings and picture stay. The other plugin’s data is not changed, and every conversion can be undone.', 'pms-pretty-recipes'), $names)) . '</p></section>';
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Recipes found', 'pms-pretty-recipes') . '</h3>';
        if (!$found['posts']) echo '<p class="description">' . esc_html__('No recipes from other recipe plugins were found.', 'pms-pretty-recipes') . '</p>';
        else {
            echo '<table class="widefat striped pmsrp-table"><thead><tr><th>' . esc_html__('Post', 'pms-pretty-recipes') . '</th><th>' . esc_html__('Plugin', 'pms-pretty-recipes') . '</th><th>' . esc_html__('Status', 'pms-pretty-recipes') . '</th><th></th></tr></thead><tbody>';
            foreach ($found['posts'] as $id) {
                $status = get_post_status_object((string) get_post_status($id));
                echo '<tr data-pmsrp-import-row="' . esc_attr((string) $id) . '"><td><strong>' . esc_html(get_the_title($id)) . '</strong></td><td>' . esc_html($sources[$found['sources'][$id]]->label()) . '</td><td data-pmsrp-import-status>' . esc_html($status ? (string) $status->label : '') . '</td><td><a class="button" href="' . esc_url(add_query_arg('preview', $id, Admin::url('import'))) . '">' . esc_html__('Preview', 'pms-pretty-recipes') . '</a></td></tr>';
            }
            echo '</tbody></table>';
            self::render_bulk('convert', $found['posts']);
        }
        echo '</section>';
        Import_Page::render_form();
        Transfer::render();
        if ($found['converted']) {
            echo '<section class="pmsrp-card"><h3>' . esc_html__('Converted recipes', 'pms-pretty-recipes') . '</h3><table class="widefat striped pmsrp-table"><tbody>';
            foreach ($found['converted'] as $id) {
                echo '<tr data-pmsrp-import-row="' . esc_attr((string) $id) . '"><td><a href="' . esc_url((string) get_permalink($id)) . '">' . esc_html(get_the_title($id)) . '</a></td><td data-pmsrp-import-status></td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('pmsrp_import_undo');
                echo '<input type="hidden" name="action" value="pmsrp_import_undo"><input type="hidden" name="post" value="' . esc_attr((string) $id) . '"><button class="button" type="submit">' . esc_html__('Undo conversion', 'pms-pretty-recipes') . '</button></form></td></tr>';
            }
            echo '</tbody></table>';
            self::render_bulk('undo', $found['converted']);
            echo '</section>';
        }
    }

    /** “Convert all” or “Undo all”: runs one post per request in the browser, with progress and a stop button. */
    private static function render_bulk(string $mode, array $ids): void {
        wp_enqueue_script('pmsrp-import', plugins_url('assets/import.js', PLUGIN_FILE), array(), asset_version('assets/import.js'), array('in_footer' => true, 'strategy' => 'defer'));
        wp_localize_script('pmsrp-import', 'PMSRPImport', array(
            'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('pmsrp_import_bulk'),
            'i18n' => array(
                /* translators: 1: posts done, 2: all posts */
                'progress' => __('%1$d of %2$d', 'pms-pretty-recipes'),
                'done' => __('Converted', 'pms-pretty-recipes'), 'undone' => __('Restored', 'pms-pretty-recipes'), 'skipped' => __('Skipped', 'pms-pretty-recipes'),
                'stopped' => __('Stopped.', 'pms-pretty-recipes'), 'finished' => __('Finished. Reload the page to see the result.', 'pms-pretty-recipes'),
                'backup' => __('Confirm that you have a fresh database backup first.', 'pms-pretty-recipes'), 'error' => __('The request failed. Try again.', 'pms-pretty-recipes'),
            ),
        ));
        $label = $mode === 'undo' ? __('Undo all conversions', 'pms-pretty-recipes') : __('Convert all', 'pms-pretty-recipes');
        echo '<div class="pmsrp-bulk" data-pmsrp-bulk="' . esc_attr($mode) . '" data-pmsrp-ids="' . esc_attr((string) wp_json_encode(array_values(array_map('intval', $ids)))) . '">';
        if ($mode === 'convert') echo '<p class="description">' . esc_html__('Recipes with problems are skipped; convert them one by one from their preview.', 'pms-pretty-recipes') . '</p>';
        echo '<p><label class="pmsrp-check"><input type="checkbox" data-pmsrp-bulk-backup value="1"> ' . esc_html__('I have a fresh backup of the database.', 'pms-pretty-recipes') . '</label></p>';
        echo '<p class="pmsrp-bulk__actions"><button type="button" class="button ' . ($mode === 'undo' ? '' : 'button-primary') . '" data-pmsrp-bulk-start>' . esc_html($label) . ' (' . esc_html(number_format_i18n(count($ids))) . ')</button> <button type="button" class="button" data-pmsrp-bulk-stop hidden>' . esc_html__('Stop', 'pms-pretty-recipes') . '</button></p>';
        echo '<div class="pmsrp-bulk__progress" hidden><progress max="' . esc_attr((string) count($ids)) . '" value="0"></progress> <span data-pmsrp-bulk-text aria-live="polite"></span></div></div>';
    }

    private static function render_preview(int $id, string $units): void {
        $plan = self::plan($id, $units);
        echo '<p><a href="' . esc_url(Admin::url('import')) . '">← ' . esc_html__('All posts', 'pms-pretty-recipes') . '</a></p>';
        if (is_wp_error($plan)) {
            echo '<div class="notice notice-error"><p>' . esc_html($plan->get_error_message()) . '</p></div>';
            return;
        }
        /* translators: %s: post title */
        echo '<section class="pmsrp-card"><h3>' . esc_html(sprintf(__('Preview: %s', 'pms-pretty-recipes'), $plan['title'])) . '</h3>';
        /* translators: %s: recipe plugin name */
        if ($plan['plugin'] !== '') echo '<p>' . esc_html(sprintf(__('From: %s', 'pms-pretty-recipes'), $plan['plugin'])) . '</p>';
        echo '<p class="description">' . esc_html__('Nothing has been changed yet.', 'pms-pretty-recipes') . '</p>';
        foreach ($plan['issues'] as $issue) echo '<div class="notice notice-error inline"><p>' . esc_html($issue) . '</p></div>';
        foreach ($plan['warnings'] as $warning) echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>';
        $d = $plan['data'];
        echo '<ul class="pmsrp-facts">';
        /* translators: %d: number */
        echo '<li>' . esc_html(sprintf(__('%d ingredients', 'pms-pretty-recipes'), count($plan['rows']))) . '</li>';
        /* translators: %d: number */
        echo '<li>' . esc_html(sprintf(_n('%d step', '%d steps', count($d['steps']), 'pms-pretty-recipes'), count($d['steps']))) . '</li>';
        /* translators: %d: number */
        echo '<li>' . esc_html(sprintf(_n('%d star rating', '%d star ratings', $plan['ratings'], 'pms-pretty-recipes'), $plan['ratings'])) . '</li>';
        $links = count($plan['links']['ingredients']) + count($plan['links']['equipment']);
        /* translators: %d: number */
        if ($links && self::keeps_links()) echo '<li>' . esc_html(sprintf(_n('%d shop link', '%d shop links', $links, 'pms-pretty-recipes'), $links)) . '</li>';
        echo '</ul>';
        if ($plan['rows']) {
            echo '<table class="widefat striped pmsrp-table"><thead><tr><th>' . esc_html__('Ingredient in the recipe', 'pms-pretty-recipes') . '</th><th>' . esc_html__('Ingredient library', 'pms-pretty-recipes') . '</th></tr></thead><tbody>';
            foreach ($plan['rows'] as $row) {
                $term = $row['library'] ? get_term($row['library'], Ingredients::TAXONOMY) : null;
                echo '<tr><td>' . esc_html($row['name']) . '</td><td>' . ($term && !is_wp_error($term) ? esc_html($term->name) : '<em>' . esc_html__('new', 'pms-pretty-recipes') . '</em>') . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
        if ($plan['issues']) return;
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="pmsrp-card"><h3>' . esc_html__('Convert', 'pms-pretty-recipes') . '</h3>';
        wp_nonce_field('pmsrp_import');
        echo '<input type="hidden" name="action" value="pmsrp_import"><input type="hidden" name="post" value="' . esc_attr((string) $id) . '"><input type="hidden" name="hash" value="' . esc_attr($plan['hash']) . '">';
        echo '<p><label for="pmsrp-units">' . esc_html__('Units used in this recipe', 'pms-pretty-recipes') . '</label><br><select id="pmsrp-units" name="units">';
        foreach (array('unspecified' => __('As written', 'pms-pretty-recipes'), 'metric' => __('Metric', 'pms-pretty-recipes'), 'us' => __('US cups and spoons', 'pms-pretty-recipes')) as $key => $label) echo '<option value="' . esc_attr($key) . '"' . selected($plan['units'], $key, false) . '>' . esc_html($label) . '</option>';
        echo '</select></p><p><label class="pmsrp-check"><input type="checkbox" name="backup" value="1"> ' . esc_html__('I have a fresh backup of the database.', 'pms-pretty-recipes') . '</label></p>';
        submit_button(__('Convert to recipe', 'pms-pretty-recipes'), 'primary', 'submit', false);
        echo '</form>';
    }
}
