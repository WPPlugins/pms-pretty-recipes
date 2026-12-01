<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Tasty Recipes (Lite and full): tasty_recipe posts referenced from a post by block or [tasty-recipe] shortcode. */
final class Import_Tasty extends Import_Source {
    const BLOCK = 'wp-tasty/tasty-recipe';

    public function key(): string {
        return 'tasty';
    }

    public function label(): string {
        return 'Tasty Recipes';
    }

    public function candidates(): array {
        return self::scan(array('wp:wp-tasty/tasty-recipe', '[tasty-recipe'));
    }

    public static function ids(string $content): array {
        $ids = array();
        foreach (self::block_attrs($content, array(self::BLOCK)) as $a) if (is_scalar($a['id'] ?? null) && ctype_digit((string) $a['id'])) $ids[] = (int) $a['id'];
        return array_values(array_unique(array_merge($ids, self::shortcode_ids($content, 'tasty-recipe'))));
    }

    public function owns(\WP_Post $post): bool {
        return in_array($post->post_type, array('post', 'page'), true) && self::ids($post->post_content) !== array();
    }

    public function blocks(): array {
        return array(self::BLOCK);
    }

    public function strip(string $content): string {
        return self::remove($content, array(self::BLOCK), array('tasty-recipe'));
    }

    private static function terms(int $id, string $taxonomy, string $meta): array {
        $names = self::term_names($id, $taxonomy);
        return $names ?: self::names(get_post_meta($id, $meta, true));
    }

    public function read(\WP_Post $post): array {
        $ids = self::ids($post->post_content);
        if (count($ids) !== 1) return array('issues' => array(count($ids) ? __('The post contains more than one recipe card. Convert it by hand.', 'pms-pretty-recipes') : __('No recipe card found in this post.', 'pms-pretty-recipes')));
        $source = get_post($ids[0]);
        if (!$source || $source->post_type !== 'tasty_recipe') return array('issues' => array(__('The recipe referenced by this post no longer exists.', 'pms-pretty-recipes')));
        $id = (int) $source->ID;
        $m = static function (string $key) use ($id) { $v = get_post_meta($id, $key, true); return is_scalar($v) ? (string) $v : ''; };
        list($servings, $unit) = self::servings($m('yield'));
        $nutrition = array();
        foreach (array('calories' => 'calories', 'carbohydrates' => 'carbohydrates', 'protein' => 'protein', 'fat' => 'fat', 'saturated_fat' => 'saturated_fat', 'sugar' => 'sugar', 'fiber' => 'fiber', 'sodium' => 'sodium', 'cholesterol' => 'cholesterol') as $meta => $key) {
            if (preg_match('/(\d+(?:[.,]\d+)?)/', $m($meta), $n)) $nutrition[$key] = (float) str_replace(',', '.', $n[1]);
        }
        $caption = static function (string $html): string { return (string) preg_replace('/\[\/?caption[^\]]*\]/i', '', $html); };
        $steps = array();
        foreach (self::html_items($caption($m('instructions'))) as $item) {
            $image = 0;
            if (preg_match('/<img\b[^>]*\bclass=["\'][^"\']*wp-image-(\d+)/i', $item['html'], $img)) $image = self::image($img[1]);
            $steps[] = array('group' => $item['group'], 'title' => '', 'text' => $item['text'], 'html' => (string) preg_replace('/<img\b[^>]*>/i', '', $item['html']), 'image' => $image);
        }
        $additional = $m('additional_time_value') !== '' ? $m('additional_time_value') : $m('additional_time');
        $video = Video::clean($m('video_url'));
        return array(
            'source' => $id,
            'recipe' => array(
                'servings' => $servings, 'servings_unit' => $unit,
                'prep' => self::duration($m('prep_time')), 'cook' => self::duration($m('cook_time')), 'rest' => self::duration($additional),
                'summary' => self::plain($m('description')), 'notes' => $m('notes'), 'video' => $video, 'units' => '',
                'nutrition' => $nutrition, 'nutrition_reference' => self::plain($m('serving_size')),
                'groups' => self::groups_from(self::html_items($caption($m('ingredients')))),
                'steps' => $steps, 'equipment' => array(),
                'terms' => array('pmsrp_dish' => self::terms($id, 'tasty_recipe_category', 'category'), 'pmsrp_cuisine' => self::terms($id, 'tasty_recipe_cuisine', 'cuisine'), 'pmsrp_diet' => self::terms($id, 'tasty_recipe_diet', 'diet')),
                'image' => self::image(get_post_thumbnail_id($id)),
            ),
        );
    }

    public function ratings(\WP_Post $post, int $source): array {
        // Tasty shows ratings from all of these keys, e.g. the WPRM ratings left by its own WPRM converter.
        return self::comment_ratings((int) $post->ID, self::COMMENT_KEYS);
    }

    /** Tasty's WPRM converter keeps only a total for WPRM ratings given without a comment. */
    public function lost_ratings(\WP_Post $post, int $source): int {
        $total = $source ? get_post_meta($source, 'wprm_ratings', true) : array();
        if (!is_array($total)) return 0;
        // Newer WPRM totals split the ratings by kind; only those without a comment are lost.
        if (is_array($total['type'] ?? null)) return max(0, (int) ($total['type']['no_comment'] ?? 0) + (int) ($total['type']['user'] ?? 0));
        $count = is_numeric($total['count'] ?? null) ? (int) $total['count'] : 0;
        if ($count <= 0) return 0;
        $with_comment = count(get_comments(array('post_id' => (int) $post->ID, 'meta_key' => 'wprm-comment-rating', 'status' => 'approve', 'fields' => 'ids', 'number' => 2000))); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one post.
        return max(0, $count - $with_comment);
    }
}
