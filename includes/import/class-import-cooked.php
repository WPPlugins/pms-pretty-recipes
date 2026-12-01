<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Cooked: public cp_recipe posts with the recipe in the _recipe_settings meta. The post itself is converted. */
final class Import_Cooked extends Import_Source {
    const TYPE = 'cp_recipe';
    const META = '_recipe_settings';
    /** Cooked measurement keys → unit text. Unknown keys are kept as written. */
    const UNITS = array('g' => 'g', 'kg' => 'kg', 'mg' => 'mg', 'oz' => 'oz', 'lb' => 'lb', 'ml' => 'ml', 'l' => 'l', 'dl' => 'dl', 'cl' => 'cl', 'tsp' => 'tsp', 'tbsp' => 'tbsp', 'cup' => 'cup', 'floz' => 'fl oz', 'pt' => 'pint', 'qt' => 'quart', 'gal' => 'gallon', 'pinch' => 'pinch', 'dash' => 'dash', 'clove' => 'clove', 'can' => 'can', 'pkg' => 'package', 'slice' => 'slice', 'stick' => 'stick', 'bunch' => 'bunch', 'sprig' => 'sprig');

    public function key(): string {
        return 'cooked';
    }

    public function label(): string {
        return 'Cooked';
    }

    public function own_types(): array {
        return array(self::TYPE);
    }

    public function candidates(): array {
        return array_values(array_filter(self::posts_of(self::TYPE), static function ($id) { return is_array(get_post_meta($id, self::META, true)); }));
    }

    public function owns(\WP_Post $post): bool {
        return $post->post_type === self::TYPE && is_array(get_post_meta($post->ID, self::META, true));
    }

    /** The content is a layout of [cooked-…] shortcodes; only other content stays. */
    public function strip(string $content): string {
        $out = trim((string) preg_replace('/\[\/?cooked-[^\]]*\]/i', '', $content));
        return wp_strip_all_tags($out) === '' ? '' : $out;
    }

    private static function unit($key): string {
        if (!is_scalar($key) || (string) $key === '') return '';
        $key = (string) $key;
        if (class_exists('Cooked_Measurements') && method_exists('Cooked_Measurements', 'get')) {
            $all = \Cooked_Measurements::get();
            if (is_array($all[$key] ?? null) && is_string($all[$key]['singular_abbr'] ?? null) && $all[$key]['singular_abbr'] !== '') return self::plain($all[$key]['singular_abbr']);
        }
        return self::UNITS[$key] ?? self::plain($key);
    }

    public function read(\WP_Post $post): array {
        $m = get_post_meta($post->ID, self::META, true);
        if (!is_array($m)) return array('issues' => array(__('The recipe has an unsupported format.', 'pms-pretty-recipes')));
        $groups = array();
        $title = '';
        foreach (is_array($m['ingredients'] ?? null) ? array_slice($m['ingredients'], 0, Model::MAX_ITEMS + 50) : array() as $i) {
            if (!is_array($i)) continue;
            if (isset($i['section_heading_name'])) { $title = mb_substr(self::plain($i['section_heading_name']), 0, 150); continue; }
            $name = self::plain($i['name'] ?? '');
            if ($name === '') continue;
            $last = count($groups) - 1;
            if ($last < 0 || $groups[$last]['title'] !== $title) $groups[] = array('title' => $title, 'items' => array());
            $groups[count($groups) - 1]['items'][] = array('amount' => self::plain($i['amount'] ?? ''), 'unit' => self::unit($i['measurement'] ?? ''), 'name' => $name, 'notes' => self::plain($i['description'] ?? ''));
        }
        $steps = array();
        $group = '';
        foreach (is_array($m['directions'] ?? null) ? array_slice($m['directions'], 0, Model::MAX_STEPS + 50) : array() as $d) {
            if (!is_array($d)) continue;
            if (isset($d['section_heading_name'])) { $group = mb_substr(self::plain($d['section_heading_name']), 0, 150); continue; }
            $html = is_string($d['content'] ?? null) ? $d['content'] : '';
            $steps[] = array('group' => $group, 'title' => '', 'text' => self::plain($html), 'html' => $html, 'image' => self::image($d['image'] ?? 0));
        }
        $n = is_array($m['nutrition'] ?? null) ? $m['nutrition'] : array();
        $nutrition = array();
        foreach (array('calories' => 'calories', 'carbs' => 'carbohydrates', 'protein' => 'protein', 'fat' => 'fat', 'sat_fat' => 'saturated_fat', 'sugars' => 'sugar', 'fiber' => 'fiber', 'sodium' => 'sodium', 'cholesterol' => 'cholesterol') as $k => $key) {
            if (is_scalar($n[$k] ?? null) && is_numeric($n[$k])) $nutrition[$key] = (float) $n[$k];
        }
        $prep = self::minutes($m['prep_time'] ?? 0);
        $cook = self::minutes($m['cook_time'] ?? 0);
        $total = self::minutes($m['total_time'] ?? 0);
        return array(
            'source' => (int) $post->ID,
            'recipe' => array(
                'servings' => self::minutes($n['servings'] ?? 0), 'servings_unit' => '',
                'prep' => $prep, 'cook' => $cook, 'rest' => $total > $prep + $cook ? $total - $prep - $cook : 0,
                'summary' => self::plain($m['excerpt'] ?? ''), 'notes' => is_string($m['notes'] ?? null) ? $m['notes'] : '',
                'video' => Video::clean(is_array($m['gallery'] ?? null) ? (string) ($m['gallery']['video_url'] ?? '') : ''), 'units' => '',
                'nutrition' => $nutrition, 'nutrition_reference' => self::plain($n['serving_size'] ?? ''),
                'groups' => $groups, 'steps' => $steps, 'equipment' => array(),
                'terms' => array('pmsrp_dish' => self::term_names($post->ID, 'cp_recipe_category'), 'pmsrp_cuisine' => self::term_names($post->ID, 'cp_recipe_cuisine')),
                'image' => 0,
            ),
        );
    }
}
