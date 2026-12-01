<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Places the card after the introduction on recipe pages (any theme) and offers [pms_recipe id="…"]. */
final class Frontend {
    /** @var array<int, bool> */
    private static $rendered = array();

    public static function boot(): void {
        add_filter('the_content', array(__CLASS__, 'append'), 20);
        add_shortcode('pms_recipe', array(__CLASS__, 'shortcode'));
        add_action('pre_get_posts', array(__CLASS__, 'with_posts'));
        add_action('template_redirect', array(__CLASS__, 'theme_extras'));
    }

    /**
     * On recipe pages the card already has reviews and more recipes, so the theme's comment section and
     * previous/next links are left out (setting). Block themes: those blocks and the spacers/separators that only
     * frame them; classic themes: an empty comments template and no adjacent-post links.
     */
    public static function theme_extras(): void {
        if (!is_singular(Content::TYPE) || !empty(Plugin::settings()['theme_extras'])) return;
        add_filter('render_block', array(__CLASS__, 'drop_block'), 10, 2);
        add_filter('comments_template', static function () { return dirname(PLUGIN_FILE) . '/templates/no-comments.php'; }, 99);
        add_filter('previous_post_link', '__return_empty_string', 99);
        add_filter('next_post_link', '__return_empty_string', 99);
    }

    private static function removable(array $block): bool {
        $name = (string) ($block['blockName'] ?? '');
        if (in_array($name, array('core/comments', 'core/post-comments-form', 'core/comments-title', 'core/post-navigation-link', 'core/spacer', 'core/separator'), true)) return true;
        if ($name === 'core/pattern') {
            $slug = (string) ($block['attrs']['slug'] ?? '');
            return strpos($slug, 'comments') !== false || strpos($slug, 'post-navigation') !== false;
        }
        if ($name === 'core/group' && !empty($block['innerBlocks'])) {
            foreach ($block['innerBlocks'] as $inner) if (!self::removable($inner)) return false;
            return true;
        }
        return false;
    }

    /** Comments and navigation go; a group that holds only those (plus spacers and separators) goes too. */
    public static function drop_block($html, $block) {
        $name = (string) ($block['blockName'] ?? '');
        if (in_array($name, array('core/comments', 'core/post-comments-form', 'core/comments-title', 'core/post-navigation-link'), true)) return '';
        if ($name === 'core/group' && !empty($block['innerBlocks'])) {
            $has_target = false;
            $walk = static function (array $blocks) use (&$walk, &$has_target) {
                foreach ($blocks as $b) {
                    $n = (string) ($b['blockName'] ?? '');
                    if (in_array($n, array('core/comments', 'core/post-navigation-link', 'core/pattern'), true)) $has_target = true;
                    if (!empty($b['innerBlocks'])) $walk($b['innerBlocks']);
                }
            };
            $walk($block['innerBlocks']);
            if ($has_target && self::removable($block)) return '';
        }
        return $html;
    }

    /** Recipes appear in the main RSS feed and in author and date archives next to posts (setting, on by default). */
    public static function with_posts(\WP_Query $q): void {
        if (is_admin() || !$q->is_main_query() || empty(Plugin::settings()['in_feed'])) return;
        $feed = $q->is_feed() && !$q->is_archive() && !$q->is_search() && !$q->is_singular() && !$q->is_comment_feed();
        if (!$feed && !$q->is_author() && !$q->is_date()) return;
        $types = $q->get('post_type');
        if ($types && $types !== 'post' && $types !== array('post')) return;
        $q->set('post_type', array('post', Content::TYPE));
    }

    /** Plain card for feed readers: ingredients and steps, no scripts or styles. */
    public static function feed_html(int $id): string {
        $card = Card::data($id);
        $html = '';
        foreach ($card['groups'] as $g) {
            if ($g['title'] !== '') $html .= '<h4>' . esc_html($g['title']) . '</h4>';
            $html .= '<ul>';
            foreach ($g['items'] as $i) $html .= '<li>' . esc_html(trim($i['quantity'] . ' ' . $i['name'] . ($i['notes'] !== '' ? ', ' . $i['notes'] : ''))) . '</li>';
            $html .= '</ul>';
        }
        foreach ($card['method'] as $section) {
            if ($section['title'] !== '') $html .= '<h4>' . esc_html($section['title']) . '</h4>';
            $html .= '<ol start="' . esc_attr((string) ($section['steps'][0]['number'] ?? 1)) . '">';
            foreach ($section['steps'] as $s) $html .= '<li>' . esc_html($s['text']) . '</li>';
            $html .= '</ol>';
        }
        return $html !== '' ? '<h3>' . esc_html__('Ingredients and method', 'pms-pretty-recipes') . '</h3>' . $html : '';
    }

    public static function append($content) {
        if (!is_string($content) || is_admin() || doing_filter('get_the_excerpt')) return $content;
        if (is_feed()) return get_post_type() === Content::TYPE && !post_password_required() ? $content . self::feed_html((int) get_the_ID()) : $content;
        if (!is_singular(Content::TYPE)) return $content;
        $id = (int) get_the_ID();
        if ($id !== (int) get_queried_object_id() || isset(self::$rendered[$id]) || post_password_required($id)) return $content;
        self::$rendered[$id] = true;
        return self::jump($content) . $content . Card::render($id);
    }

    /** “Jump to recipe” above an introduction that has text (with no introduction the card is already at the top). */
    public static function jump(string $content): string {
        if (empty(Plugin::settings()['jump']) || mb_strlen(trim(wp_strip_all_tags($content))) < 80) return '';
        return '<p class="pmsrp-jump pmsrp-noprint"><a class="pmsrp-jump__link" href="#recipe">' . esc_html__('Jump to recipe', 'pms-pretty-recipes') . '</a></p>';
    }

    public static function shortcode($atts): string {
        $atts = shortcode_atts(array('id' => 0), is_array($atts) ? $atts : array(), 'pms_recipe');
        $id = absint($atts['id']);
        if (!$id || isset(self::$rendered[$id]) || !Model::available($id)) return '';
        self::$rendered[$id] = true;
        return Card::render($id);
    }

    /** Assets only on pages that show a card. Amount data stays in the page; nothing is fetched. */
    public static function enqueue(array $card): void {
        $accent = sanitize_hex_color((string) (Plugin::settings()['accent'] ?? '')) ?: Plugin::ACCENT;
        wp_enqueue_style('pmsrp-recipe', plugins_url('assets/recipe.css', PLUGIN_FILE), array(), asset_version('assets/recipe.css'));
        wp_add_inline_style('pmsrp-recipe', '.pmsrp-recipe,.pmsrp-jump{--pmsrp-accent:' . $accent . '}');
        wp_enqueue_script('pmsrp-recipe', plugins_url('assets/recipe.js', PLUGIN_FILE), array(), asset_version('assets/recipe.js'), array('in_footer' => true, 'strategy' => 'defer'));
        wp_localize_script('pmsrp-recipe', 'PMSRPRecipe', array(
            'rest' => esc_url_raw(rest_url(Rest::NS . '/recipes/')),
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'decimal' => (string) ($GLOBALS['wp_locale']->number_format['decimal_point'] ?? '.'),
            'i18n' => array(
                /* translators: 1: ingredients ticked off, 2: all ingredients */
                'ready' => __('%1$d of %2$d ready', 'pms-pretty-recipes'),
                /* translators: %d: number of ingredients */
                'total' => __('%d ingredients', 'pms-pretty-recipes'),
                'copied' => __('Shopping list copied', 'pms-pretty-recipes'),
                'copyPrompt' => __('Copy the shopping list:', 'pms-pretty-recipes'),
                'linkCopied' => __('Link copied', 'pms-pretty-recipes'),
                'linkPrompt' => __('Copy this link:', 'pms-pretty-recipes'),
                /* translators: %s: timer duration, for example 8:00 */
                'start' => __('Start timer · %s', 'pms-pretty-recipes'),
                /* translators: %s: time left, for example 7:59 */
                'running' => __('%s · tap to stop', 'pms-pretty-recipes'),
                'done' => __('Done! Tap to reset', 'pms-pretty-recipes'),
                'cookOn' => __('Cook mode on', 'pms-pretty-recipes'),
                'cookOff' => __('Cook mode', 'pms-pretty-recipes'),
                'pickStars' => __('Choose a star rating first.', 'pms-pretty-recipes'),
                'sending' => __('Sending…', 'pms-pretty-recipes'),
                'pending' => __('Thank you! Your review will appear after moderation.', 'pms-pretty-recipes'),
                'failed' => __('Your review could not be saved.', 'pms-pretty-recipes'),
                'newer' => __('Newer reviews', 'pms-pretty-recipes'),
                'older' => __('Older reviews', 'pms-pretty-recipes'),
                /* translators: %d: page number */
                'page' => __('Page %d', 'pms-pretty-recipes'),
                /* translators: %d: number of stars */
                'stars' => array('', sprintf(_n('%d star', '%d stars', 1, 'pms-pretty-recipes'), 1), sprintf(_n('%d star', '%d stars', 2, 'pms-pretty-recipes'), 2), sprintf(_n('%d star', '%d stars', 3, 'pms-pretty-recipes'), 3), sprintf(_n('%d star', '%d stars', 4, 'pms-pretty-recipes'), 4), sprintf(_n('%d star', '%d stars', 5, 'pms-pretty-recipes'), 5)),
            ),
        ));
        unset($card);
    }
}
