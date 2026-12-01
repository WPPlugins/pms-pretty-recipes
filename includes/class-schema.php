<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Exactly one Recipe JSON-LD for a public recipe page. */
final class Schema {
    public static function boot(): void {
        add_action('wp_head', array(__CLASS__, 'render'), 30);
        // WP Recipe Maker would add a second Recipe for imported posts; only on this plugin's recipes.
        add_filter('wprm_recipe_metadata', static function ($data) { return is_singular(Content::TYPE) ? array() : $data; });
    }

    public static function render(): void {
        if (!is_singular(Content::TYPE)) return;
        $id = (int) get_queried_object_id();
        $data = self::data($id);
        if (!$data) return;
        echo '<script type="application/ld+json">' . wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>\n";
    }

    public static function data(int $id): array {
        if (!Model::available($id)) return array();
        $v = Model::get($id);
        if (!$v['groups'] || !$v['steps']) return array();
        $post = get_post($id);
        $url = (string) get_permalink($id);
        $data = array(
            '@context' => 'https://schema.org',
            '@type' => 'Recipe',
            '@id' => $url . '#recipe',
            'name' => wp_strip_all_tags(get_the_title($id)),
            'url' => $url,
            'datePublished' => get_the_date('c', $post),
            'dateModified' => get_the_modified_date('c', $post),
            'author' => array('@type' => 'Person', 'name' => get_the_author_meta('display_name', (int) $post->post_author)),
        );
        $description = $v['summary'] !== '' ? $v['summary'] : wp_strip_all_tags(get_the_excerpt($post));
        if ($description !== '') $data['description'] = $description;
        $image = get_the_post_thumbnail_url($id, 'full');
        if ($image) $data['image'] = array($image);
        $servings = rtrim(rtrim(number_format((float) $v['servings'], 2, '.', ''), '0'), '.');
        $data['recipeYield'] = array($servings, trim($servings . ' ' . $v['servings_unit']));
        if ($v['prep'] > 0) $data['prepTime'] = Timing::iso((float) $v['prep']);
        if ($v['cook'] > 0) $data['cookTime'] = Timing::iso((float) $v['cook']);
        if (Timing::minutes($v) > 0) $data['totalTime'] = Timing::iso(Timing::minutes($v));
        foreach (array('pmsrp_cuisine' => 'recipeCuisine', 'pmsrp_dish' => 'recipeCategory') as $taxonomy => $property) {
            $names = wp_get_post_terms($id, $taxonomy, array('fields' => 'names'));
            if (!is_wp_error($names) && $names) $data[$property] = implode(', ', $names);
        }
        $tags = wp_get_post_terms($id, 'post_tag', array('fields' => 'names'));
        if (!is_wp_error($tags) && $tags) $data['keywords'] = implode(', ', $tags);
        $data['recipeIngredient'] = array();
        foreach ($v['groups'] as $g) {
            foreach ($g['items'] as $i) $data['recipeIngredient'][] = trim(Card::quantity_text($i) . ' ' . $i['name'] . ($i['notes'] !== '' ? ', ' . $i['notes'] : ''));
        }
        $sections = Model::method_groups($v['steps']);
        $step = static function (array $s) use ($url): array {
            $out = array('@type' => 'HowToStep', 'text' => $s['text'], 'url' => $url . '#step-' . $s['number']);
            if ($s['title'] !== '') $out['name'] = $s['title'];
            if ($s['image'] && ($src = wp_get_attachment_image_url((int) $s['image'], 'full'))) $out['image'] = $src;
            return $out;
        };
        $named = array_filter($sections, static function ($section) { return $section['title'] !== ''; });
        if ($named) {
            $data['recipeInstructions'] = array();
            foreach ($sections as $section) {
                $items = array_map($step, $section['steps']);
                if ($section['title'] === '') foreach ($items as $item) $data['recipeInstructions'][] = $item;
                else $data['recipeInstructions'][] = array('@type' => 'HowToSection', 'name' => $section['title'], 'itemListElement' => $items);
            }
        } else {
            $data['recipeInstructions'] = array_map($step, $sections[0]['steps'] ?? array());
        }
        $nutrition = self::nutrition($v);
        if ($nutrition) $data['nutrition'] = $nutrition;
        $video = $v['video'] !== '' ? Video::schema($v['video'], $id, $data['name'], $description) : array();
        if ($video) $data['video'] = $video;
        $rating = Ratings::summary($id);
        if ($rating['count'] && Ratings::enabled()) $data['aggregateRating'] = array('@type' => 'AggregateRating', 'ratingValue' => $rating['average'], 'ratingCount' => $rating['count'], 'bestRating' => 5, 'worstRating' => 1);
        return apply_filters('pmsrp_schema', $data, $id, $v);
    }

    /** Only for values per serving; labels in English, Polish or Swedish. */
    private static function nutrition(array $v): array {
        $rows = apply_filters('pmsrp_schema_nutrition_rows', $v['nutrition_basis'] === 'serving' ? $v['nutrition'] : array(), $v);
        $out = array();
        foreach ((array) $rows as $row) {
            $property = Card::nutrient_key((string) ($row['label'] ?? ''));
            if ($property === '' || isset($out[$property])) continue;
            $value = Card::nutrient_value($property, (string) $row['label'], (string) ($row['value'] ?? ''));
            if ($value !== '') $out[$property] = $value;
        }
        if (!$out) return array();
        $out = array('@type' => 'NutritionInformation') + $out;
        if ($v['nutrition_reference'] !== '') $out['servingSize'] = $v['nutrition_reference'];
        return $out;
    }
}
