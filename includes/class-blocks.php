<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Blocks: a whole recipe in a post, a featured-recipe card that links to the recipe page, and recipe lists.
 * The recipe archive and the dish/cuisine/diet pages use the same list (block themes: plugin templates the owner
 * can edit in the Site Editor; classic themes: the plugin's archive template).
 */
final class Blocks {
    const NS = 'pms-pretty-recipes';

    public static function boot(): void {
        add_action('init', array(__CLASS__, 'register'), 20);
        add_action('pre_get_posts', array(__CLASS__, 'archive_size'));
        add_filter('template_include', array(__CLASS__, 'classic_archive'), 20);
        add_shortcode('pms_recipes', array(__CLASS__, 'shortcode'));
        add_action('template_redirect', array(__CLASS__, 'archive_redirect'), 1);
        add_filter('post_type_archive_link', array(__CLASS__, 'archive_link'), 10, 2);
        add_filter('get_the_archive_title_prefix', static function ($prefix) { return self::is_archive() ? '' : $prefix; });
    }

    public static function register(): void {
        wp_register_script('pmsrp-blocks', plugins_url('assets/blocks.js', PLUGIN_FILE), array('wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch', 'wp-i18n', 'wp-url'), asset_version('assets/blocks.js'), true);
        wp_set_script_translations('pmsrp-blocks', 'pms-pretty-recipes', dirname(PLUGIN_FILE) . '/languages');
        wp_localize_script('pmsrp-blocks', 'PMSRPBlocks', array(
            'styles' => Listing::styles(),
            'orders' => Listing::orders(),
            /** List looks without a columns setting (add-ons). */
            'oneColumn' => array_values((array) apply_filters('pmsrp_listing_one_column', array())),
            'taxonomies' => array_map(static function ($l) { return $l[1]; }, Classification::taxonomies()),
        ));
        wp_register_style('pmsrp-listing-editor', plugins_url('assets/listing.css', PLUGIN_FILE), array(), asset_version('assets/listing.css'));
        $common = array('editor_script_handles' => array('pmsrp-blocks'), 'editor_style_handles' => array('pmsrp-listing-editor'), 'category' => 'widgets', 'icon' => 'carrot');
        register_block_type(self::NS . '/recipe', $common + array(
            'api_version' => 3,
            'title' => __('Recipe', 'pms-pretty-recipes'),
            'description' => __('The whole recipe card inside a post or page.', 'pms-pretty-recipes'),
            'attributes' => array('id' => array('type' => 'integer', 'default' => 0)),
            'supports' => array('html' => false, 'multiple' => true),
            'render_callback' => static function ($a) { return Frontend::shortcode(array('id' => (int) ($a['id'] ?? 0))); },
        ));
        register_block_type(self::NS . '/recipe-teaser', $common + array(
            'api_version' => 3,
            'title' => __('Featured recipe', 'pms-pretty-recipes'),
            'description' => __('A small card with the photo, time and rating that links to the recipe page.', 'pms-pretty-recipes'),
            'attributes' => array('id' => array('type' => 'integer', 'default' => 0), 'layout' => array('type' => 'string', 'default' => 'row')),
            'supports' => array('html' => false, 'align' => array('wide')),
            'render_callback' => array(Listing::class, 'teaser'),
        ));
        register_block_type(self::NS . '/recipes', $common + array(
            'api_version' => 3,
            'title' => __('Recipes', 'pms-pretty-recipes'),
            'description' => __('A list of recipes: choose the look, columns, categories and order.', 'pms-pretty-recipes'),
            'attributes' => array(
                'style' => array('type' => 'string', 'default' => 'cards'),
                'columns' => array('type' => 'integer', 'default' => 3),
                'count' => array('type' => 'integer', 'default' => 6),
                'order' => array('type' => 'string', 'default' => 'newest'),
                'pagination' => array('type' => 'boolean', 'default' => false),
                'inherit' => array('type' => 'boolean', 'default' => false),
                'meta' => array('type' => 'boolean', 'default' => true),
                'filter' => array('type' => 'string', 'default' => ''),
                'terms' => array('type' => 'object', 'default' => array()),
            ),
            'supports' => array('html' => false, 'align' => array('wide', 'full')),
            'render_callback' => array(Listing::class, 'render'),
        ));
        if (function_exists('register_block_template') && wp_is_block_theme() && self::archives_on()) self::block_templates();
    }

    /** The owner's own page for all recipes (0 = the automatic list at the recipe address). */
    public static function archive_page(): int {
        $id = (int) (Plugin::settings()['archive_page'] ?? 0);
        return $id && get_post_type($id) === 'page' && get_post_status($id) === 'publish' ? $id : 0;
    }

    /** The recipe address leads to the owner's page when one is chosen (the recipes themselves keep their addresses). */
    public static function archive_redirect(): void {
        if (!is_post_type_archive(Content::TYPE) || is_feed() || is_admin()) return;
        $page = self::archive_page();
        if (!$page) return;
        wp_safe_redirect((string) get_permalink($page), 301);
        exit;
    }

    public static function archive_link($link, $type) {
        if ($type !== Content::TYPE) return $link;
        $page = self::archive_page();
        return $page ? (string) get_permalink($page) : $link;
    }

    /** [pms_recipes columns="3" count="6" style="cards" order="newest" dish="breakfast" pagination="1" align="wide"] — the Recipes block as a shortcode. */
    public static function shortcode($atts): string {
        $atts = shortcode_atts(array('style' => 'cards', 'columns' => 3, 'count' => 6, 'order' => 'newest', 'pagination' => '0', 'filter' => '', 'meta' => '1', 'dish' => '', 'cuisine' => '', 'diet' => '', 'align' => ''), is_array($atts) ? $atts : array(), 'pms_recipes');
        $terms = array();
        foreach (array('dish' => 'pmsrp_dish', 'cuisine' => 'pmsrp_cuisine', 'diet' => 'pmsrp_diet') as $key => $taxonomy) {
            $value = trim((string) $atts[$key]);
            if ($value === '') continue;
            $term = ctype_digit($value) ? get_term((int) $value, $taxonomy) : get_term_by('slug', sanitize_title($value), $taxonomy);
            if ($term instanceof \WP_Term) $terms[$taxonomy] = (int) $term->term_id;
        }
        $filter = array('dish' => 'pmsrp_dish', 'cuisine' => 'pmsrp_cuisine', 'diet' => 'pmsrp_diet')[(string) $atts['filter']] ?? '';
        $on = static function ($v) { return in_array(strtolower((string) $v), array('1', 'yes', 'true', 'tak'), true); };
        return Listing::render(array('style' => (string) $atts['style'], 'columns' => (int) $atts['columns'], 'count' => (int) $atts['count'], 'order' => (string) $atts['order'], 'pagination' => $on($atts['pagination']), 'filter' => $filter, 'meta' => $on($atts['meta']), 'terms' => $terms, 'align' => in_array($atts['align'], array('wide', 'full'), true) ? $atts['align'] : ''));
    }

    /** Whether the archive and category pages use the recipe list (setting, on by default). */
    public static function archives_on(): bool {
        return !empty(Plugin::settings()['archive_list']);
    }

    private static function is_archive(): bool {
        return is_post_type_archive(Content::TYPE) || is_tax(array_keys(Classification::taxonomies()));
    }

    /** Archive pages show 12 recipes (a full 3- or 4-column grid). */
    public static function archive_size(\WP_Query $q): void {
        if (is_admin() || !$q->is_main_query() || !self::archives_on()) return;
        if ($q->is_post_type_archive(Content::TYPE) || $q->is_tax(array_keys(Classification::taxonomies()))) $q->set('posts_per_page', 12);
    }

    /** Block themes: templates for the archive and the dish/cuisine/diet pages, editable in the Site Editor. */
    private static function block_templates(): void {
        $content = '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
            . '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"},"style":{"spacing":{"padding":{"top":"var:preset|spacing|50","bottom":"var:preset|spacing|50"}}}} --><main class="wp-block-group">'
            . '<!-- wp:query-title {"type":"archive","showPrefix":false,"align":"wide"} /-->'
            . '<!-- wp:term-description {"align":"wide"} /-->'
            . '<!-- wp:pms-pretty-recipes/recipes {"inherit":true,"pagination":true,"columns":3,"align":"wide"} /-->'
            . '</main><!-- /wp:group -->'
            . '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
        register_block_template(self::NS . '//archive-' . Content::TYPE, array(
            'title' => __('Recipe archive', 'pms-pretty-recipes'),
            'description' => __('All recipes as a list of cards.', 'pms-pretty-recipes'),
            'content' => $content,
        ));
        foreach (Classification::taxonomies() as $taxonomy => $labels) {
            register_block_template(self::NS . '//taxonomy-' . $taxonomy, array(
                /* translators: %s: dish, cuisine or diet */
                'title' => sprintf(__('Recipes: %s', 'pms-pretty-recipes'), $labels[1]),
                'description' => __('Recipes in one category as a list of cards.', 'pms-pretty-recipes'),
                'content' => $content,
            ));
        }
    }

    /** Classic themes: the plugin's archive template (the theme's own archive-pmsrp_recipe.php wins). */
    public static function classic_archive($template) {
        if (wp_is_block_theme() || !self::archives_on() || !self::is_archive()) return $template;
        $own = locate_template(array('archive-' . Content::TYPE . '.php', 'pms-pretty-recipes/archive.php'));
        if ($own !== '' && strpos(basename($own), 'archive-' . Content::TYPE) === 0) return $template;
        // Styles in the head, so the list does not jump when the page loads.
        add_action('wp_enqueue_scripts', array(Listing::class, 'enqueue'));
        return $own !== '' ? $own : dirname(PLUGIN_FILE) . '/templates/archive.php';
    }
}
