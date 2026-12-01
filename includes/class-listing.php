<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Recipe lists: tiles for the “Recipes” block, the recipe archive and the dish/cuisine/diet pages, plus the
 * small “Featured recipe” card for blog posts. Styles are a choice: add-ons may register more (filter below).
 */
final class Listing {
    const PER_PAGE_MAX = 24;
    /** @var int */
    private static $instance = 0;

    /** Tile styles: key => label. The free edition has the card grid; add-ons add more. */
    public static function styles(): array {
        /** Lets add-ons offer more list styles (key => label). */
        $styles = apply_filters('pmsrp_listing_styles', array('cards' => __('Cards', 'pms-pretty-recipes')));
        return is_array($styles) && isset($styles['cards']) ? $styles : array('cards' => __('Cards', 'pms-pretty-recipes'));
    }

    /** Sort orders: key => label. */
    public static function orders(): array {
        $orders = apply_filters('pmsrp_listing_orders', array('newest' => __('Newest first', 'pms-pretty-recipes'), 'title' => __('A–Z', 'pms-pretty-recipes')));
        return is_array($orders) && isset($orders['newest']) ? $orders : array('newest' => __('Newest first', 'pms-pretty-recipes'));
    }

    /** Block attributes, cleaned: anything unknown falls back to the default. */
    public static function clean(array $a): array {
        $out = array(
            'style' => isset(self::styles()[$a['style'] ?? '']) ? (string) $a['style'] : 'cards',
            'columns' => max(1, min(4, (int) ($a['columns'] ?? 3))),
            'count' => max(1, min(self::PER_PAGE_MAX, (int) ($a['count'] ?? 6))),
            'order' => isset(self::orders()[$a['order'] ?? '']) ? (string) $a['order'] : 'newest',
            'pagination' => !empty($a['pagination']),
            'inherit' => !empty($a['inherit']),
            'terms' => array(),
            'filter' => '',
            'meta' => !array_key_exists('meta', $a) || !empty($a['meta']),
        );
        foreach (array_keys(Classification::taxonomies()) as $taxonomy) {
            $id = absint($a['terms'][$taxonomy] ?? 0);
            if ($id && term_exists($id, $taxonomy)) $out['terms'][$taxonomy] = $id;
        }
        $filter = (string) ($a['filter'] ?? '');
        if (isset(Classification::taxonomies()[$filter])) $out['filter'] = $filter;
        return $out;
    }

    /** Recipe IDs for one list page and the number of pages. */
    public static function query(array $a, int $page, array $extra_terms = array()): array {
        $args = array(
            'post_type' => Content::TYPE, 'post_status' => 'publish', 'has_password' => false, 'fields' => 'ids',
            'ignore_sticky_posts' => true, 'posts_per_page' => $a['count'], 'paged' => max(1, $page), 'no_found_rows' => !$a['pagination'],
        );
        $tax = array();
        foreach (array_merge($a['terms'], $extra_terms) as $taxonomy => $id) $tax[] = array('taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => array((int) $id));
        // Narrowing a list by dish, cuisine or diet needs a taxonomy query.
        if ($tax) $args['tax_query'] = array_merge(array('relation' => 'AND'), $tax); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        if ($a['order'] === 'title') { $args['orderby'] = 'title'; $args['order'] = 'ASC'; }
        /** Lets add-ons sort lists in their own ways (they return array('ids' => …, 'pages' => …)). */
        $custom = apply_filters('pmsrp_listing_query', null, $args, $a);
        if (is_array($custom) && isset($custom['ids'], $custom['pages'])) return $custom;
        $q = new \WP_Query($args);
        return array('ids' => array_map('intval', $q->posts), 'pages' => $a['pagination'] ? (int) $q->max_num_pages : 1);
    }

    /** Average rating and count for many recipes in one query. */
    public static function ratings(array $ids): array {
        $out = array();
        if (!$ids || !Ratings::enabled()) return $out;
        global $wpdb;
        $ids = array_map('intval', $ids);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one grouped query for a whole list.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT c.comment_post_ID AS id, AVG(m.meta_value) AS average, COUNT(DISTINCT c.comment_ID) AS total FROM {$wpdb->comments} c INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = %s
             WHERE c.comment_post_ID IN (" . implode(',', array_fill(0, count($ids), '%d')) . ") AND c.comment_approved = '1' AND c.comment_type = %s AND m.meta_value IN ('1','2','3','4','5') GROUP BY c.comment_post_ID",
            Ratings::SCORE,
            ...array_merge($ids, array(Ratings::TYPE))
        ));
        foreach ((array) $rows as $r) $out[(int) $r->id] = array('average' => round((float) $r->average, 1), 'count' => (int) $r->total);
        return $out;
    }

    /** What one tile shows. Missing data is left out. */
    public static function tile(int $id, array $ratings = array()): array {
        $v = Model::get($id);
        $first = static function (string $taxonomy) use ($id) {
            $terms = get_the_terms($id, $taxonomy);
            if (!is_array($terms) || !$terms) return null;
            $link = get_term_link($terms[0]);
            return array('name' => $terms[0]->name, 'url' => is_wp_error($link) ? '' : $link);
        };
        $servings = (float) $v['servings'];
        return array(
            'id' => $id,
            'title' => wp_strip_all_tags(get_the_title($id)),
            'url' => (string) get_permalink($id),
            'image' => (int) get_post_thumbnail_id($id),
            'summary' => (string) $v['summary'],
            'dish' => $first('pmsrp_dish'),
            'cuisine' => $first('pmsrp_cuisine'),
            'time' => Timing::label(Timing::minutes($v)),
            'servings' => $servings > 0 ? trim((floor($servings) === $servings ? number_format_i18n($servings) : number_format_i18n($servings, 1)) . ' ' . ($v['servings_unit'] !== '' ? $v['servings_unit'] : _n('serving', 'servings', (int) ceil($servings), 'pms-pretty-recipes'))) : '',
            'difficulty' => (string) $v['difficulty'],
            'rating' => $ratings[$id] ?? null,
        );
    }

    public static function enqueue(): void {
        $accent = sanitize_hex_color((string) (Plugin::settings()['accent'] ?? '')) ?: Plugin::ACCENT;
        if (!wp_style_is('pmsrp-listing', 'enqueued')) {
            wp_enqueue_style('pmsrp-listing', plugins_url('assets/listing.css', PLUGIN_FILE), array(), asset_version('assets/listing.css'));
            wp_add_inline_style('pmsrp-listing', '.pmsrp-collection,.pmsrp-teaser{--pmsrp-accent:' . $accent . '}');
            wp_enqueue_script('pmsrp-listing', plugins_url('assets/listing.js', PLUGIN_FILE), array(), asset_version('assets/listing.js'), array('in_footer' => true, 'strategy' => 'defer'));
        }
        /** Add-ons load the styles they registered. */
        do_action('pmsrp_listing_enqueue');
    }

    /**
     * One list. Each list on a page has its own page parameter (pmsrp_p1, pmsrp_p2…) so two lists never move together;
     * with “inherit” it shows the main query of the archive page instead.
     */
    public static function render(array $attributes): string {
        $a = self::clean($attributes);
        $n = ++self::$instance;
        $key = 'pmsrp_p' . $n;
        $fkey = 'pmsrp_f' . $n;
        // Reading which page/filter a visitor opened; nothing is saved.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET[$key]) ? max(1, min(500, absint(wp_unslash($_GET[$key])))) : 1;
        $picked = isset($_GET[$fkey]) ? sanitize_title(wp_unslash((string) $_GET[$fkey])) : '';
        // phpcs:enable
        $extra = array();
        if ($a['filter'] !== '' && $picked !== '') {
            $term = get_term_by('slug', $picked, $a['filter']);
            if ($term instanceof \WP_Term) $extra[$a['filter']] = (int) $term->term_id; else $picked = '';
        }
        if ($a['inherit'] && (is_post_type_archive(Content::TYPE) || is_tax(array_keys(Classification::taxonomies())))) {
            global $wp_query;
            $ids = array_map(static function ($p) { return (int) (is_object($p) ? $p->ID : $p); }, (array) $wp_query->posts);
            $result = array('ids' => $ids, 'pages' => (int) $wp_query->max_num_pages);
            $page = max(1, (int) get_query_var('paged'));
            $a['pagination'] = true;
            $a['filter'] = '';
        } else {
            $a['inherit'] = false;
            $result = self::query($a, $page, $extra);
        }
        self::enqueue();
        $ratings = self::ratings($result['ids']);
        $tiles = array();
        foreach ($result['ids'] as $id) $tiles[] = self::tile($id, $ratings);
        $classes = 'pmsrp-collection pmsrp-collection--' . sanitize_html_class($a['style']) . ' pmsrp-collection--cols-' . (int) $a['columns'];
        $wrapper = self::wrapper($classes, 'pmsrp-list-' . $n, $attributes);
        $list = array('wrapper' => $wrapper, 'a' => $a, 'tiles' => $tiles, 'page' => $page, 'pages' => $result['pages'], 'key' => $key, 'fkey' => $fkey, 'picked' => $picked, 'n' => $n);
        return self::template('tiles.php', array('list' => $list));
    }

    /** Block wrapper attributes (alignment, custom classes) when rendered as a block; plain attributes otherwise. */
    private static function wrapper(string $classes, string $id, array $attributes): string {
        if (class_exists('WP_Block_Supports') && !empty(\WP_Block_Supports::$block_to_render)) return get_block_wrapper_attributes(array('class' => $classes, 'id' => $id));
        $align = in_array($attributes['align'] ?? '', array('wide', 'full'), true) ? ' align' . $attributes['align'] : '';
        return 'class="' . esc_attr($classes . $align) . '" id="' . esc_attr($id) . '"';
    }

    /** Address of another page (or filter) of the same list; other lists keep their state. */
    public static function page_url(array $list, int $page, ?string $filter = null): string {
        if ($list['a']['inherit']) return (string) get_pagenum_link($page);
        $url = remove_query_arg(array($list['key']));
        if ($filter !== null) $url = $filter === '' ? remove_query_arg($list['fkey'], $url) : add_query_arg($list['fkey'], $filter, $url);
        return $page > 1 ? add_query_arg($list['key'], $page, $url) : $url;
    }

    /** “Featured recipe” in a blog post: a small card that links to the recipe page (no second copy of the recipe). */
    public static function teaser(array $attributes): string {
        $id = absint($attributes['id'] ?? 0);
        if (!$id || get_post_type($id) !== Content::TYPE || get_post_status($id) !== 'publish' || post_password_required($id)) return '';
        self::enqueue();
        $tile = self::tile($id, self::ratings(array($id)));
        $layout = in_array($attributes['layout'] ?? '', array('row', 'stack'), true) ? $attributes['layout'] : 'row';
        $wrapper = self::wrapper('pmsrp-teaser pmsrp-teaser--' . $layout, 'pmsrp-teaser-' . $id . '-' . (++self::$instance), $attributes);
        return self::template('teaser.php', array('tile' => $tile, 'layout' => $layout, 'wrapper' => $wrapper));
    }

    private static function template(string $file, array $vars): string {
        $path = locate_template(array('pms-pretty-recipes/' . $file));
        if ($path === '') $path = dirname(PLUGIN_FILE) . '/templates/' . $file;
        $list = $vars['list'] ?? array();
        $tile = $vars['tile'] ?? array();
        $layout = (string) ($vars['layout'] ?? '');
        $wrapper = (string) ($vars['wrapper'] ?? '');
        ob_start();
        include $path;
        return (string) ob_get_clean();
    }
}
