<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Personal data in recipe ratings. Ratings are WordPress comments, so the core comment exporter and eraser already
 * cover the name and e-mail address; this adds the rating itself (stars and tags) to the export and a suggested text
 * for the privacy policy. No IP address or browser data is stored with a rating.
 */
final class Privacy {
    const PAGE = 100;

    public static function boot(): void {
        add_filter('wp_privacy_personal_data_exporters', array(__CLASS__, 'register_exporter'));
        add_action('admin_init', array(__CLASS__, 'policy'));
    }

    public static function register_exporter(array $exporters): array {
        $exporters['pms-pretty-recipes-ratings'] = array(
            'exporter_friendly_name' => __('Recipe ratings', 'pms-pretty-recipes'),
            'callback' => array(__CLASS__, 'export'),
        );
        return $exporters;
    }

    /** Ratings left with an e-mail address: recipe, stars, tags, review and date. */
    public static function export($email, $page = 1): array {
        $email = is_string($email) ? trim($email) : '';
        $page = max(1, (int) $page);
        $out = array();
        if ($email === '' || !is_email($email)) return array('data' => $out, 'done' => true);
        $comments = get_comments(array(
            'author_email' => $email,
            'type' => Ratings::TYPE,
            'status' => 'all',
            'number' => self::PAGE,
            'paged' => $page,
            'orderby' => 'comment_ID',
            'order' => 'ASC',
        ));
        $tags = Ratings::tags();
        foreach ((array) $comments as $comment) {
            $chosen = array();
            foreach ((array) get_comment_meta((int) $comment->comment_ID, Ratings::TAGS, true) as $tag) if (is_string($tag) && isset($tags[$tag])) $chosen[] = $tags[$tag];
            $out[] = array(
                'group_id' => 'pms-pretty-recipes-ratings',
                'group_label' => __('Recipe ratings', 'pms-pretty-recipes'),
                'item_id' => 'pmsrp-rating-' . (int) $comment->comment_ID,
                'data' => array(
                    array('name' => __('Recipe', 'pms-pretty-recipes'), 'value' => get_the_title((int) $comment->comment_post_ID) . ' — ' . get_permalink((int) $comment->comment_post_ID)),
                    array('name' => __('Rating', 'pms-pretty-recipes'), 'value' => (string) (int) get_comment_meta((int) $comment->comment_ID, Ratings::SCORE, true) . ' / 5'),
                    array('name' => __('Tags', 'pms-pretty-recipes'), 'value' => implode(', ', $chosen)),
                    array('name' => __('Your review', 'pms-pretty-recipes'), 'value' => (string) $comment->comment_content),
                    array('name' => __('Date', 'pms-pretty-recipes'), 'value' => (string) $comment->comment_date),
                ),
            );
        }
        return array('data' => $out, 'done' => count((array) $comments) < self::PAGE);
    }

    /** Suggested text in Settings → Privacy → Policy Guide. */
    public static function policy(): void {
        if (function_exists('wp_add_privacy_policy_content')) wp_add_privacy_policy_content('PMS Pretty Recipes', self::policy_text());
    }

    public static function policy_text(): string {
        $text = '<p class="privacy-policy-tutorial">' . esc_html__('Suggested text for recipe ratings (PMS Pretty Recipes):', 'pms-pretty-recipes') . '</p>'
            . '<strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'pms-pretty-recipes') . ' </strong>'
            . '<p>' . esc_html__('When you rate a recipe, we store your stars, your review, the name you give and, if you enter it, your e-mail address. Your name, stars and review are published under the recipe. Your e-mail address is never shown; we use it only to recognise a second rating of the same recipe. We do not store your IP address or browser details with a rating. Ratings are kept until you or we delete them. You can ask us to export or erase your ratings.', 'pms-pretty-recipes') . '</p>';
        return wp_kses_post($text);
    }

    /** Short note under the rating form fields, with a link to the privacy policy when the site has one. */
    public static function form_note(): string {
        $link = function_exists('get_the_privacy_policy_link') ? get_the_privacy_policy_link() : '';
        return '<p class="pmsrp-review-form__privacy">' . esc_html__('Your name and review are published. Your e-mail address is never shown.', 'pms-pretty-recipes')
            . ($link !== '' ? ' ' . wp_kses_post($link) : '') . '</p>';
    }
}
