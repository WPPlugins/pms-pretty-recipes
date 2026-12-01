<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** WP Delicious: public “recipe” posts with all data in one serialized meta value. The post itself is converted. */
final class Import_Delicious extends Import_Source {
    const TYPE = 'recipe';
    const META = 'delicious_recipes_metadata';

    public function key(): string {
        return 'delicious';
    }

    public function label(): string {
        return 'WP Delicious';
    }

    public function own_types(): array {
        return array(self::TYPE);
    }

    public function candidates(): array {
        return array_values(array_filter(self::posts_of(self::TYPE), static function ($id) { return is_array(get_post_meta($id, self::META, true)); }));
    }

    public function owns(\WP_Post $post): bool {
        // “recipe” is a common post type name, so the WP Delicious data must be there.
        return $post->post_type === self::TYPE && is_array(get_post_meta($post->ID, self::META, true));
    }

    public function strip(string $content): string {
        return (string) preg_replace('/\[(?:recipe_card|dr_recipe_card)\b[^\]]*\]/i', '', $content);
    }

    private static function time($value, $unit): float {
        $n = is_scalar($value) && is_numeric($value) ? (float) $value : 0.0;
        return self::minutes(is_string($unit) && $unit !== '' && $unit !== 'min' ? $n * 60 : $n);
    }

    public function read(\WP_Post $post): array {
        $m = get_post_meta($post->ID, self::META, true);
        if (!is_array($m)) return array('issues' => array(__('The recipe has an unsupported format.', 'pms-pretty-recipes')));
        $groups = array();
        foreach (is_array($m['recipeIngredients'] ?? null) ? array_slice($m['recipeIngredients'], 0, Model::MAX_GROUPS + 1) : array() as $g) {
            if (!is_array($g)) continue;
            $title = self::plain($g['sectionTitle'] ?? '');
            $items = array();
            foreach (is_array($g['ingredients'] ?? null) ? array_slice($g['ingredients'], 0, Model::MAX_GROUP_ITEMS + 1) : array() as $i) {
                if (!is_array($i)) continue;
                $items[] = array('amount' => self::plain($i['quantity'] ?? ''), 'unit' => self::plain($i['unit'] ?? ''), 'name' => self::plain($i['ingredient'] ?? ''), 'notes' => self::plain($i['notes'] ?? ''));
            }
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last]['title'] === $title) $groups[$last]['items'] = array_merge($groups[$last]['items'], $items);
            else $groups[] = array('title' => $title, 'items' => $items);
        }
        $steps = array();
        foreach (is_array($m['recipeInstructions'] ?? null) ? array_slice($m['recipeInstructions'], 0, Model::MAX_GROUPS + 1) : array() as $g) {
            if (!is_array($g)) continue;
            foreach (is_array($g['instruction'] ?? null) ? array_slice($g['instruction'], 0, Model::MAX_STEPS + 1) : array() as $s) {
                if (!is_array($s)) continue;
                $html = is_string($s['instruction'] ?? null) ? $s['instruction'] : '';
                $steps[] = array('group' => self::plain($g['sectionTitle'] ?? ''), 'title' => self::plain($s['instructionTitle'] ?? ''), 'text' => self::plain($html), 'html' => $html, 'image' => self::image($s['image'] ?? 0));
            }
        }
        $nutrition = array();
        foreach (array('calories' => 'calories', 'totalCarbohydrate' => 'carbohydrates', 'protein' => 'protein', 'totalFat' => 'fat', 'saturatedFat' => 'saturated_fat', 'sugars' => 'sugar', 'dietaryFiber' => 'fiber', 'sodium' => 'sodium', 'cholesterol' => 'cholesterol') as $k => $key) {
            if (is_scalar($m[$k] ?? null) && is_numeric($m[$k])) $nutrition[$key] = (float) $m[$k];
        }
        list($servings, $unit) = self::servings($m['noOfServings'] ?? '');
        $video = '';
        foreach (is_array($m['videoGalleryVids'] ?? null) ? $m['videoGalleryVids'] : array() as $v) if (is_array($v) && ($video = Video::clean((string) ($v['url'] ?? ''))) !== '') break;
        if ($video === '') {
            foreach (is_array($m['videoGalleryVids'] ?? null) ? $m['videoGalleryVids'] : array() as $v) {
                if (is_array($v) && ($v['type'] ?? '') === 'youtube' && preg_match('/^[A-Za-z0-9_-]{11}$/', (string) ($v['vidID'] ?? ''))) { $video = 'https://www.youtube.com/watch?v=' . $v['vidID']; break; }
            }
        }
        return array(
            'source' => (int) $post->ID,
            'recipe' => array(
                'servings' => $servings, 'servings_unit' => $unit,
                'prep' => self::time($m['prepTime'] ?? 0, $m['prepTimeUnit'] ?? 'min'), 'cook' => self::time($m['cookTime'] ?? 0, $m['cookTimeUnit'] ?? 'min'), 'rest' => self::time($m['restTime'] ?? 0, $m['restTimeUnit'] ?? 'min'),
                'summary' => self::plain($m['recipeDescription'] ?? ''), 'notes' => is_string($m['recipeNotes'] ?? null) ? $m['recipeNotes'] : '', 'video' => $video, 'units' => '',
                'nutrition' => $nutrition, 'nutrition_reference' => self::plain($m['servingSize'] ?? ''),
                'groups' => $groups, 'steps' => $steps, 'equipment' => array(),
                'terms' => array('pmsrp_dish' => self::term_names($post->ID, 'recipe-course'), 'pmsrp_cuisine' => self::term_names($post->ID, 'recipe-cuisine'), 'pmsrp_diet' => self::term_names($post->ID, 'recipe-dietary')),
                'image' => 0,
            ),
        );
    }

    public function ratings(\WP_Post $post, int $source): array {
        return self::comment_ratings((int) $post->ID, 'rating');
    }
}
