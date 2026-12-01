<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** WP Recipe Maker: recipe posts (wprm_recipe) referenced from a post by block or [wprm-recipe] shortcode. */
final class Import_Wprm extends Import_Source {
    const BLOCK = 'wp-recipe-maker/recipe';

    public function key(): string {
        return 'wprm';
    }

    public function label(): string {
        return 'WP Recipe Maker';
    }

    public function candidates(): array {
        return self::scan(array('wp:wp-recipe-maker/recipe', '[wprm-recipe', '<!--WPRM Recipe '));
    }

    public static function ids(string $content): array {
        $ids = array();
        foreach (self::block_attrs($content, array(self::BLOCK)) as $a) {
            if (is_scalar($a['id'] ?? null) && ctype_digit((string) $a['id'])) $ids[] = (int) $a['id'];
        }
        // In the classic editor WPRM saves the shortcode as a fallback copy of the card between HTML comments.
        preg_match_all('/<!--WPRM Recipe (\d+)-->/', $content, $m);
        return array_values(array_unique(array_merge($ids, self::shortcode_ids($content, 'wprm-recipe'), array_map('intval', $m[1] ?? array()))));
    }

    public function owns(\WP_Post $post): bool {
        return in_array($post->post_type, array('post', 'page'), true) && self::ids($post->post_content) !== array();
    }

    public function blocks(): array {
        return array(self::BLOCK);
    }

    public function strip(string $content): string {
        $content = (string) preg_replace('/<!--WPRM Recipe \d+-->.*?<!--End WPRM Recipe-->\s*/s', '', $content);
        return self::remove($content, array(self::BLOCK), array('wprm-recipe'));
    }

    private static function meta(int $id, string $key) {
        return get_post_meta($id, 'wprm_' . $key, true);
    }

    /** Unit system stored by WPRM, when it can be resolved without guessing. */
    public static function units(int $source): string {
        $unit = self::meta($source, 'unit_system');
        $unit = is_scalar($unit) ? strtolower(trim((string) $unit)) : '';
        if ($unit === 'default' && class_exists('WPRM_Settings')) $unit = (string) \WPRM_Settings::get('unit_conversion_system_default');
        if (in_array($unit, array('1', '2'), true) && class_exists('WPRM_Settings')) {
            $label = strtolower((string) \WPRM_Settings::get('unit_conversion_system_' . $unit));
            $unit = $label === 'us customary' ? 'us' : ($label === 'metric' ? 'metric' : '');
        }
        return in_array($unit, array('metric', 'us'), true) ? $unit : '';
    }

    public function read(\WP_Post $post): array {
        $ids = self::ids($post->post_content);
        if (count($ids) !== 1) return array('issues' => array(count($ids) ? __('The post contains more than one recipe card. Convert it by hand.', 'pms-pretty-recipes') : __('No recipe card found in this post.', 'pms-pretty-recipes')));
        $source = get_post($ids[0]);
        if (!$source || $source->post_type !== 'wprm_recipe') return array('issues' => array(__('The recipe referenced by this post no longer exists.', 'pms-pretty-recipes')));
        $id = (int) $source->ID;
        $warnings = array();
        $nutrition = array();
        foreach (array_keys(Import::NUTRIENTS) as $key) {
            $value = self::meta($id, 'nutrition_' . $key);
            if ($value === '' || $value === false || $value === null) continue;
            if (!is_scalar($value) || !is_numeric($value) || (float) $value < 0 || (float) $value > 1000000) { $warnings[] = __('An invalid nutrition value was left out.', 'pms-pretty-recipes'); continue; }
            $nutrition[$key] = (float) $value;
        }
        $ingredients = self::meta($id, 'ingredients');
        if (!is_array($ingredients) || count($ingredients) > Model::MAX_GROUPS) return array('issues' => array(__('The ingredient list has an unsupported format.', 'pms-pretty-recipes')));
        $groups = array();
        foreach ($ingredients as $g) {
            if (!is_array($g) || !is_array($g['ingredients'] ?? null)) return array('issues' => array(__('The ingredient list has an unsupported format.', 'pms-pretty-recipes')));
            $group = array('title' => self::plain($g['name'] ?? ''), 'items' => array());
            foreach ($g['ingredients'] as $i) {
                if (!is_array($i)) continue;
                $group['items'][] = array('amount' => self::plain($i['amount'] ?? ''), 'unit' => self::plain($i['unit'] ?? ''), 'name' => self::plain($i['name'] ?? ''), 'notes' => self::plain($i['notes'] ?? ''), 'link' => is_array($i['link'] ?? null) && is_string($i['link']['url'] ?? null) ? $i['link']['url'] : '');
            }
            $groups[] = $group;
        }
        $steps = array();
        $instructions = self::meta($id, 'instructions');
        foreach (is_array($instructions) ? $instructions : array() as $g) {
            if (!is_array($g) || !is_array($g['instructions'] ?? null)) continue;
            foreach ($g['instructions'] as $s) {
                if (!is_array($s)) continue;
                $html = is_string($s['text'] ?? null) ? $s['text'] : '';
                $steps[] = array('group' => self::plain($g['name'] ?? ''), 'title' => self::plain($s['name'] ?? ''), 'text' => self::plain($html), 'html' => $html, 'image' => self::image($s['image'] ?? 0));
            }
        }
        $equipment = array();
        $links = array();
        $stored = self::meta($id, 'equipment');
        foreach (is_array($stored) ? $stored : array() as $e) {
            $name = is_array($e) ? (string) ($e['name'] ?? '') : (is_string($e) ? $e : '');
            if ($name === '') continue;
            $label = self::plain(trim((is_array($e) ? (string) ($e['amount'] ?? '') : '') . ' ' . $name));
            $equipment[] = $label;
            $term = is_array($e) && is_numeric($e['id'] ?? null) ? (string) get_term_meta((int) $e['id'], 'wprmp_equipment_link', true) : '';
            if ($term !== '') $links[$label] = $term;
        }
        $video = self::meta($id, 'video_embed');
        $video_id = (int) self::meta($id, 'video_id');
        $servings_unit = self::meta($id, 'servings_unit');
        return array(
            'source' => $id,
            'warnings' => $warnings,
            'recipe' => array(
                'servings' => self::minutes(self::meta($id, 'servings')),
                'servings_unit' => is_string($servings_unit) ? self::plain($servings_unit) : '',
                'prep' => self::minutes(self::meta($id, 'prep_time')),
                'cook' => self::minutes(self::meta($id, 'cook_time')),
                'rest' => self::minutes(self::meta($id, 'custom_time')),
                'summary' => self::plain((string) self::meta($id, 'summary') !== '' ? self::meta($id, 'summary') : get_post_field('post_content', $id)),
                'notes' => is_string(self::meta($id, 'notes')) ? self::meta($id, 'notes') : '',
                'video' => $video_id && wp_get_attachment_url($video_id) ? (string) wp_get_attachment_url($video_id) : (is_string($video) && preg_match('~^https?://~i', trim($video)) ? trim($video) : ''),
                'units' => self::units($id),
                'nutrition' => $nutrition,
                'nutrition_reference' => self::plain((string) self::meta($id, 'nutrition_serving_size') . ' ' . (string) self::meta($id, 'nutrition_serving_unit')),
                'groups' => $groups,
                'steps' => $steps,
                'equipment' => $equipment, 'equipment_links' => $links,
                'terms' => array('pmsrp_dish' => self::term_names($id, 'wprm_course'), 'pmsrp_cuisine' => self::term_names($id, 'wprm_cuisine')),
                'image' => self::image(get_post_thumbnail_id($id)),
            ),
        );
    }

    public function ratings(\WP_Post $post, int $source): array {
        return self::comment_ratings((int) $post->ID, 'wprm-comment-rating');
    }

    /** “User ratings” (stars without a comment) live in WPRM's own table, keyed by the recipe. */
    public function table_ratings(\WP_Post $post, int $source): array {
        global $wpdb;
        if (!$source) return array();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks whether the other plugin's table exists.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'wprm_ratings'))) !== $wpdb->prefix . 'wprm_ratings') return array();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the other plugin's own table.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT rating, date, user_id FROM {$wpdb->prefix}wprm_ratings WHERE recipe_id = %d AND comment_id = 0 AND approved = 1 ORDER BY id LIMIT 2000", $source), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $r) {
            $user = (int) ($r['user_id'] ?? 0);
            $who = $user ? get_userdata($user) : false;
            $one = self::table_rating($r['rating'] ?? 0, $r['date'] ?? '', $who ? $who->display_name : '', '', $who ? $user : 0);
            if ($one) $out[] = $one;
        }
        return $out;
    }
}
