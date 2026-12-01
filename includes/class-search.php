<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Recipe search with suggestions while typing: [pms_recipe_search], the “Recipe search” block and a public,
 * read-only REST route. Words match by their stem, so inflected forms find each other (“dynia” finds “z dyni”,
 * “jajka” finds “Jajko”, “kycklingen” finds “Kyckling”). The same matching replaces the default search when
 * a search form asks for recipes only, so the results page agrees with the suggestions.
 */
final class Search {
    const SUGGEST_MAX = 10;
    const RESULTS_MAX = 200;
    const QUERY_MAX = 80;
    const STYLES = array('rounded', 'pill', 'square', 'minimal');
    /** @var int */
    private static $instance = 0;

    public static function boot(): void {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_shortcode('pms_recipe_search', array(__CLASS__, 'render'));
        add_action('init', array(__CLASS__, 'register_block'), 21);
        add_action('pre_get_posts', array(__CLASS__, 'main_search'), 20); // After themes that limit the search to recipes.
    }

    public static function routes(): void {
        register_rest_route(Rest::NS, '/search', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'rest'),
            // Public on purpose: it returns only published, password-free recipes, the same as the site's own search.
            'permission_callback' => '__return_true',
            'args' => array(
                'q' => array('type' => 'string', 'required' => true),
                'n' => array('type' => 'integer', 'default' => 6, 'minimum' => 1, 'maximum' => self::SUGGEST_MAX),
            ),
        ));
    }

    /** Lower-case words of a query, without punctuation; at most 6. */
    public static function words(string $query): array {
        $query = mb_strtolower(html_entity_decode(wp_strip_all_tags($query), ENT_QUOTES, 'UTF-8'));
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $out = array();
        foreach ((array) $parts as $word) {
            if (mb_strlen($word) >= 2 && !in_array($word, $out, true)) $out[] = $word;
        }
        return array_slice($out, 0, 6);
    }

    /**
     * Stem used for matching: the word without its ending, so most inflected forms share it.
     * 2–3 letters stay whole, 4 letters lose one, longer words lose two (never shorter than 3).
     */
    public static function stem(string $word): string {
        $length = mb_strlen($word);
        if ($length <= 3) return $word;
        return mb_substr($word, 0, $length === 4 ? 3 : max(3, $length - 2));
    }

    /**
     * Recipe IDs that match every word (in the title, an ingredient or its alias, or a dish/cuisine/diet),
     * best first: title start, then a word in the title, then ingredients and categories; newer first on ties.
     */
    public static function find(string $query, int $limit): array {
        $words = self::words($query);
        if (!$words) return array();
        global $wpdb;
        $taxonomies = array_merge(array(Ingredients::TAXONOMY), array_keys(Classification::taxonomies()));
        $tax_in = implode(',', array_fill(0, count($taxonomies), '%s'));
        $where = array();
        $params = array();
        foreach ($words as $word) {
            $like = '%' . $wpdb->esc_like(self::stem($word)) . '%';
            $where[] = "(p.post_title LIKE %s OR p.ID IN (SELECT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
                WHERE tt.taxonomy IN ($tax_in) AND (t.name LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->termmeta} m WHERE m.term_id = t.term_id AND m.meta_key = %s AND m.meta_value LIKE %s))))";
            $params = array_merge($params, array($like), $taxonomies, array($like, Ingredients::ALIASES, $like));
        }
        $params[] = Content::TYPE;
        $params[] = max(1, min(self::RESULTS_MAX, $limit)) * 3;
        // One clause per search word, built above from fixed SQL with placeholders only; every value goes through prepare().
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql = "SELECT p.ID, p.post_title FROM {$wpdb->posts} p WHERE " . implode(' AND ', $where) . " AND p.post_type = %s AND p.post_status = 'publish' AND p.post_password = '' ORDER BY p.post_date DESC LIMIT %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params));
        // phpcs:enable
        $scored = array();
        $rank = 0;
        foreach ((array) $rows as $row) {
            $title = mb_strtolower((string) $row->post_title);
            $score = 0;
            foreach ($words as $word) {
                $stem = self::stem($word);
                $at = mb_strpos($title, $stem);
                if ($at === 0) $score += 30;
                elseif ($at !== false) $score += preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($stem, '/') . '/u', $title) ? 20 : 12;
                else $score += 5;
            }
            $scored[(int) $row->ID] = $score * 10000 - (++$rank);
        }
        arsort($scored);
        return array_slice(array_keys($scored), 0, $limit);
    }

    /** What one suggestion shows. */
    public static function item(int $id, array $ratings): array {
        $tile = Listing::tile($id, $ratings);
        $image = $tile['image'] ? wp_get_attachment_image_url($tile['image'], 'thumbnail') : '';
        return array(
            'id' => $id,
            'title' => $tile['title'],
            'url' => $tile['url'],
            'image' => $image ? (string) $image : '',
            'time' => (string) $tile['time'],
            'dish' => $tile['dish']['name'] ?? '',
            'rating' => $tile['rating'] ? array('average' => (float) $tile['rating']['average'], 'label' => number_format_i18n((float) $tile['rating']['average'], 1), 'count' => (int) $tile['rating']['count']) : null,
        );
    }

    public static function rest(\WP_REST_Request $request) {
        $q = $request->get_param('q');
        if (!is_string($q) || mb_strlen($q) > self::QUERY_MAX) return new \WP_Error('pmsrp_search', __('Invalid recipe search.', 'pms-pretty-recipes'), array('status' => 400));
        $ids = mb_strlen(trim($q)) >= 2 ? self::find($q, (int) $request->get_param('n')) : array();
        $ratings = Listing::ratings($ids);
        $items = array();
        foreach ($ids as $id) $items[] = self::item($id, $ratings);
        $response = rest_ensure_response(array('items' => $items, 'all' => self::results_url($q)));
        // Same answer for everyone: page caches and browsers may keep it for a few minutes.
        $response->header('Cache-Control', 'public, max-age=300');
        return $response;
    }

    /** Address of the full results page for a query. */
    public static function results_url(string $q): string {
        return add_query_arg(array('s' => rawurlencode(trim($q)), 'post_type' => Content::TYPE), home_url('/'));
    }

    /** A search form that asks for recipes only uses the same matching as the suggestions. */
    /** The query asks for recipes only (post_type=pmsrp_recipe, also as a one-item list set by a theme). */
    private static function recipes_only(\WP_Query $query): bool {
        $type = $query->get('post_type');
        return $type === Content::TYPE || (is_array($type) && array_values($type) === array(Content::TYPE));
    }

    public static function main_search(\WP_Query $query): void {
        if (is_admin() || !$query->is_main_query() || !$query->is_search() || !self::recipes_only($query)) return;
        $q = (string) $query->get('s');
        if (mb_strlen($q) > self::QUERY_MAX) $q = mb_substr($q, 0, self::QUERY_MAX);
        $ids = self::find($q, self::RESULTS_MAX);
        $query->set('post__in', $ids ? $ids : array(0));
        $query->set('orderby', 'post__in');
        add_filter('posts_search', array(__CLASS__, 'drop_default_search'), 10, 2);
    }

    /** The matching above already chose the recipes; WordPress's own word search would remove inflected matches. */
    public static function drop_default_search(string $search, \WP_Query $query): string {
        return $query->is_main_query() && self::recipes_only($query) && $query->is_search() ? '' : $search;
    }

    /** Shortcode/block attributes, cleaned. */
    public static function clean(array $a): array {
        $width = (int) ($a['width'] ?? 0);
        return array(
            'placeholder' => isset($a['placeholder']) && trim((string) $a['placeholder']) !== '' ? mb_substr(sanitize_text_field((string) $a['placeholder']), 0, 80) : __('Search recipes…', 'pms-pretty-recipes'),
            'button' => isset($a['button']) && trim((string) $a['button']) !== '' ? mb_substr(sanitize_text_field((string) $a['button']), 0, 40) : __('Search', 'pms-pretty-recipes'),
            'suggestions' => max(1, min(self::SUGGEST_MAX, (int) ($a['suggestions'] ?? 6))),
            'style' => in_array($a['style'] ?? '', self::STYLES, true) ? (string) $a['style'] : 'rounded',
            'images' => !isset($a['images']) || !in_array(strtolower((string) $a['images']), array('0', 'false', 'no', 'off', ''), true),
            'width' => $width >= 200 && $width <= 1600 ? $width : 0,
            'accent' => sanitize_hex_color((string) ($a['accent'] ?? '')) ?: '',
        );
    }

    public static function enqueue(): void {
        if (wp_script_is('pmsrp-search', 'enqueued')) return;
        $accent = sanitize_hex_color((string) (Plugin::settings()['accent'] ?? '')) ?: Plugin::ACCENT;
        wp_enqueue_style('pmsrp-search', plugins_url('assets/search.css', PLUGIN_FILE), array(), asset_version('assets/search.css'));
        wp_add_inline_style('pmsrp-search', '.pmsrp-search{--pmsrp-accent:' . $accent . '}');
        wp_enqueue_script('pmsrp-search', plugins_url('assets/search.js', PLUGIN_FILE), array(), asset_version('assets/search.js'), array('in_footer' => true, 'strategy' => 'defer'));
        wp_localize_script('pmsrp-search', 'PMSRPSearch', array(
            'endpoint' => esc_url_raw(rest_url(Rest::NS . '/search')),
            'i18n' => array(
                /* translators: %s: what the visitor typed */
                'all' => __('See all results for “%s”', 'pms-pretty-recipes'),
                'none' => __('No recipes found. Try a different word.', 'pms-pretty-recipes'),
                'count' => self::counts(),
                'ratings' => __('Rating', 'pms-pretty-recipes'),
            ),
        ));
    }

    /** “3 recipes found” for every possible number of suggestions, so the screen reader text uses the right plural form. */
    private static function counts(): array {
        $out = array();
        for ($n = 1; $n <= self::SUGGEST_MAX; $n++) {
            /* translators: %d: number of recipes */
            $out[$n] = sprintf(_n('%d recipe found', '%d recipes found', $n, 'pms-pretty-recipes'), $n);
        }
        return $out;
    }

    /** The search form. Works without JavaScript (it opens the recipe results page). */
    public static function render($attributes = array()): string {
        $a = self::clean(is_array($attributes) ? $attributes : array());
        self::enqueue();
        $n = ++self::$instance;
        $id = 'pmsrp-search-' . $n;
        $style = array();
        if ($a['width']) $style[] = 'max-width:' . $a['width'] . 'px';
        if ($a['accent']) $style[] = '--pmsrp-accent:' . $a['accent'];
        $classes = 'pmsrp-search pmsrp-search--' . $a['style'] . ($a['images'] ? '' : ' pmsrp-search--no-images');
        $wrapper = class_exists('WP_Block_Supports') && !empty(\WP_Block_Supports::$block_to_render)
            ? get_block_wrapper_attributes(array('class' => $classes, 'style' => implode(';', $style)))
            : 'class="' . esc_attr($classes) . '"' . ($style ? ' style="' . esc_attr(implode(';', $style)) . '"' : '');
        // Reading the current search to prefill the field; nothing is saved.
        $current = is_search() ? get_search_query() : '';
        ob_start();
        ?>
        <div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts or by get_block_wrapper_attributes(). ?> data-pmsrp-search data-suggestions="<?php echo (int) $a['suggestions']; ?>">
            <form class="pmsrp-search__form" role="search" method="get" action="<?php echo esc_url(home_url('/')); ?>">
                <label class="pmsrp-search__label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Search recipes', 'pms-pretty-recipes'); ?></label>
                <span class="pmsrp-search__field">
                    <svg class="pmsrp-search__icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="m20 20-3.5-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                    <input id="<?php echo esc_attr($id); ?>" class="pmsrp-search__input" type="search" name="s" value="<?php echo esc_attr($current); ?>" placeholder="<?php echo esc_attr($a['placeholder']); ?>" maxlength="<?php echo (int) self::QUERY_MAX; ?>" autocomplete="off" spellcheck="false" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php echo esc_attr($id); ?>-list">
                    <input type="hidden" name="post_type" value="<?php echo esc_attr(Content::TYPE); ?>">
                    <button class="pmsrp-search__button" type="submit"><?php echo esc_html($a['button']); ?></button>
                </span>
                <div class="pmsrp-search__panel" hidden>
                    <ul class="pmsrp-search__list" id="<?php echo esc_attr($id); ?>-list" role="listbox" aria-label="<?php esc_attr_e('Suggested recipes', 'pms-pretty-recipes'); ?>"></ul>
                </div>
                <span class="pmsrp-search__status" role="status" aria-live="polite"></span>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function register_block(): void {
        register_block_type(Blocks::NS . '/search', array(
            'api_version' => 3,
            'title' => __('Recipe search', 'pms-pretty-recipes'),
            'description' => __('A search field that suggests recipes while the visitor types.', 'pms-pretty-recipes'),
            'category' => 'widgets',
            'icon' => 'search',
            'editor_script_handles' => array('pmsrp-blocks'),
            'attributes' => array(
                'placeholder' => array('type' => 'string', 'default' => ''),
                'button' => array('type' => 'string', 'default' => ''),
                'suggestions' => array('type' => 'integer', 'default' => 6),
                'style' => array('type' => 'string', 'default' => 'rounded'),
                'images' => array('type' => 'boolean', 'default' => true),
                'width' => array('type' => 'integer', 'default' => 0),
            ),
            'supports' => array('html' => false, 'align' => array('wide', 'full')),
            'render_callback' => static function ($a) { return self::render(is_array($a) ? $a : array()); },
        ));
    }
}
