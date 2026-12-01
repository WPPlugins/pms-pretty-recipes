<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** View model and rendering of the public recipe card. Missing data is left out, never replaced by sample content. */
final class Card {
    /** Normalised nutrient labels (EN, PL, SV) => schema.org NutritionInformation property. */
    const NUTRIENTS = array(
        'calories' => 'calories', 'energy' => 'calories', 'kcal' => 'calories', 'kalorie' => 'calories', 'energia' => 'calories', 'kalorier' => 'calories', 'energi' => 'calories', 'kalorien' => 'calories', 'calorías' => 'calories', 'énergie' => 'calories', 'energía' => 'calories',
        'protein' => 'proteinContent', 'białko' => 'proteinContent', 'eiweiß' => 'proteinContent', 'eiweiss' => 'proteinContent', 'protéines' => 'proteinContent', 'proteínas' => 'proteinContent',
        'fat' => 'fatContent', 'tłuszcz' => 'fatContent', 'fett' => 'fatContent', 'lipides' => 'fatContent', 'matières grasses' => 'fatContent', 'grasas' => 'fatContent',
        'saturated fat' => 'saturatedFatContent', 'kwasy tłuszczowe nasycone' => 'saturatedFatContent', 'tłuszcze nasycone' => 'saturatedFatContent', 'mättat fett' => 'saturatedFatContent', 'gesättigte fettsäuren' => 'saturatedFatContent', 'acides gras saturés' => 'saturatedFatContent', 'grasas saturadas' => 'saturatedFatContent',
        'carbohydrates' => 'carbohydrateContent', 'carbohydrate' => 'carbohydrateContent', 'carbs' => 'carbohydrateContent', 'węglowodany' => 'carbohydrateContent', 'kolhydrater' => 'carbohydrateContent', 'kohlenhydrate' => 'carbohydrateContent', 'glucides' => 'carbohydrateContent', 'carbohidratos' => 'carbohydrateContent', 'hidratos de carbono' => 'carbohydrateContent',
        'sugar' => 'sugarContent', 'sugars' => 'sugarContent', 'cukry' => 'sugarContent', 'socker' => 'sugarContent', 'sockerarter' => 'sugarContent', 'zucker' => 'sugarContent', 'sucres' => 'sugarContent', 'azúcares' => 'sugarContent',
        'fiber' => 'fiberContent', 'fibre' => 'fiberContent', 'błonnik' => 'fiberContent', 'fibrer' => 'fiberContent', 'kostfiber' => 'fiberContent', 'ballaststoffe' => 'fiberContent', 'fibres' => 'fiberContent', 'fibra' => 'fiberContent',
        'sodium' => 'sodiumContent', 'sód' => 'sodiumContent', 'natrium' => 'sodiumContent', 'sodio' => 'sodiumContent',
        'cholesterol' => 'cholesterolContent', 'kolesterol' => 'cholesterolContent', 'cholesterin' => 'cholesterolContent', 'cholestérol' => 'cholesterolContent', 'colesterol' => 'cholesterolContent',
    );
    /** Default unit appended to a bare number for schema.org (values like "12" become "12 g"). */
    const NUTRIENT_UNITS = array('calories' => 'kcal', 'sodiumContent' => 'mg', 'cholesterolContent' => 'mg');

    public static function nutrient_key(string $label): string {
        $key = mb_strtolower(trim((string) preg_replace('/\s*\(.*?\)\s*/u', ' ', $label)));
        return self::NUTRIENTS[$key] ?? '';
    }

    /** "320 kcal", "12 g", or a bare number from an automatic calculation with the unit in the label: "Protein (g)". */
    public static function nutrient_value(string $property, string $label, string $value): string {
        $value = trim($value);
        if (!preg_match('/^\d+(?:[.,]\d+)?/', $value)) return '';
        if (preg_match('/^\d+(?:[.,]\d+)?$/', $value)) {
            $unit = preg_match('/\(([^)]+)\)/u', $label, $m) ? trim($m[1]) : (self::NUTRIENT_UNITS[$property] ?? 'g');
            $value .= ' ' . $unit;
        }
        return str_replace(',', '.', $value);
    }

    private static function terms(int $id, string $taxonomy): array {
        $terms = get_the_terms($id, $taxonomy);
        return is_array($terms) ? $terms : array();
    }

    public static function quantity_text(array $row): string {
        return trim($row['amount'] . ' ' . $row['unit']);
    }

    /** “Save to Pinterest” address (a plain link; no Pinterest script), or '' without a picture or when switched off. */
    public static function pin(int $id): string {
        $settings = Plugin::settings();
        $image = (int) get_post_thumbnail_id($id);
        if (empty($settings['pinterest']) || !$image) return '';
        $media = (string) wp_get_attachment_image_url($image, 'full');
        return $media === '' ? '' : add_query_arg(array('url' => rawurlencode((string) get_permalink($id)), 'media' => rawurlencode($media), 'description' => rawurlencode(get_the_title($id))), 'https://www.pinterest.com/pin/create/button/');
    }

    public static function data(int $id): array {
        $v = Model::get($id);
        $post = get_post($id);
        $d = array(
            'id' => $id,
            'title' => get_the_title($id),
            'url' => (string) get_permalink($id),
            'summary' => $v['summary'],
            'servings' => (float) $v['servings'],
            'servings_unit' => $v['servings_unit'],
            'unit_system' => $v['unit_system'],
            'difficulty' => $v['difficulty'],
            'times' => array(),
            'terms' => array(),
            'groups' => array(),
            'method' => array(),
            'notes' => $v['notes'] !== '' ? wpautop(wp_kses_post($v['notes'])) : '',
            'equipment' => $v['equipment'],
            'video' => $v['video'] !== '' ? Video::html($v['video'], (int) get_post_thumbnail_id($id), get_the_title($id)) : '',
            'pin' => self::pin($id),
            'nutrition' => $v['nutrition'],
            'nutrition_heading' => '',
            'faq' => array_values(array_filter($v['faq'], static function ($f) { return $f['q'] !== '' && $f['a'] !== ''; })),
            'ratings' => Ratings::summary($id),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number for the review list.
            'reviews' => Ratings::reviews($id, isset($_GET[Ratings::PAGE_PARAM]) ? absint(wp_unslash($_GET[Ratings::PAGE_PARAM])) : 1),
            'ratings_on' => Ratings::enabled(),
            'more' => array(),
            'has_units' => false,
            'count' => 0,
            'credit' => Plugin::credit(),
            'author' => $post ? get_the_author_meta('display_name', (int) $post->post_author) : '',
            'look' => '',
            'hero' => 0,
        );
        foreach (array('prep' => __('Preparation', 'pms-pretty-recipes'), 'cook' => __('Cooking', 'pms-pretty-recipes'), 'rest' => __('Resting', 'pms-pretty-recipes')) as $key => $label) {
            if ($v[$key] > 0) $d['times'][] = array('label' => $label, 'value' => Timing::label((float) $v[$key]));
        }
        $kitchen = Timing::minutes($v);
        if ($kitchen > 0 && count($d['times']) > 1) $d['times'][] = array('label' => __('Kitchen time', 'pms-pretty-recipes'), 'value' => Timing::label($kitchen), 'total' => true);
        foreach (array_keys(Classification::taxonomies()) as $taxonomy) {
            foreach (self::terms($id, $taxonomy) as $term) {
                $link = get_term_link($term);
                $d['terms'][] = array('name' => $term->name, 'url' => is_wp_error($link) ? '' : $link, 'taxonomy' => $taxonomy);
            }
        }
        foreach ($v['groups'] as $g) {
            $rows = array();
            foreach ($g['items'] as $row) {
                $view = Quantity::view($row, $v['unit_system']);
                if ($view['numbers'] && $view['measure']) $d['has_units'] = true;
                $rows[] = array(
                    'id' => $row['id'],
                    'quantity' => self::quantity_text($row),
                    'amount' => $row['amount'],
                    'unit' => $row['unit'],
                    'name' => $row['name'],
                    'notes' => $row['notes'],
                    'optional' => $row['optional'],
                    'numbers' => $view['numbers'],
                    'measure' => $view['measure'],
                );
                $d['count']++;
            }
            $d['groups'][] = array('title' => $g['title'], 'items' => $rows);
        }
        foreach (Model::method_groups($v['steps']) as $section) {
            $steps = array();
            foreach ($section['steps'] as $s) {
                $steps[] = array(
                    'id' => $s['id'],
                    'number' => $s['number'],
                    'title' => $s['title'],
                    'html' => $s['html'] !== '' ? $s['html'] : wpautop(esc_html($s['text'])),
                    'text' => $s['text'],
                    'timer' => (int) $s['timer'],
                    'tip' => $s['tip'],
                    'image' => $s['image'],
                );
            }
            $d['method'][] = array('title' => $section['title'], 'steps' => $steps);
        }
        if ($v['nutrition']) {
            if ($v['nutrition_basis'] === 'serving' && $v['nutrition_reference'] !== '') {
                /* translators: %s: serving size, for example "250 g" */
                $d['nutrition_heading'] = sprintf(__('Nutrition per %s (estimate)', 'pms-pretty-recipes'), $v['nutrition_reference']);
            } elseif ($v['nutrition_basis'] === 'serving') {
                $d['nutrition_heading'] = __('Nutrition per serving (estimate)', 'pms-pretty-recipes');
            } else {
                $d['nutrition_heading'] = $v['nutrition_basis'] === 'recipe' ? __('Nutrition for the whole recipe (estimate)', 'pms-pretty-recipes') : __('Nutrition (estimate)', 'pms-pretty-recipes');
            }
        }
        $d['more'] = self::more($id);
        /** Lets add-ons extend the public card data. */
        return apply_filters('pmsrp_card_data', $d, $id, $v);
    }

    /** Up to four other public recipes (one full row on a wide card): same dish or cuisine first, then the newest. */
    private static function more(int $id): array {
        $ids = array();
        $tax = array();
        foreach (array('pmsrp_dish', 'pmsrp_cuisine') as $taxonomy) {
            $terms = wp_list_pluck(self::terms($id, $taxonomy), 'term_id');
            if ($terms) $tax[] = array('taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => $terms);
        }
        // A few extra IDs instead of post__not_in; the current recipe and duplicates are dropped below.
        $base = array('post_type' => Content::TYPE, 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => 9, 'no_found_rows' => true, 'fields' => 'ids', 'ignore_sticky_posts' => true);
        if ($tax) $ids = get_posts($base + array('tax_query' => array_merge(array('relation' => 'OR'), $tax))); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a handful of IDs, no counting.
        $ids = array_values(array_diff(array_map('intval', $ids), array($id)));
        if (count($ids) < 4) $ids = array_values(array_unique(array_merge($ids, array_diff(array_map('intval', get_posts($base)), array($id)))));
        $ids = array_slice($ids, 0, 4);
        $out = array();
        foreach ($ids as $other) {
            $data = Model::get((int) $other);
            $out[] = array('url' => (string) get_permalink($other), 'title' => get_the_title($other), 'image' => get_the_post_thumbnail((int) $other, 'medium_large', array('loading' => 'lazy', 'alt' => '', 'sizes' => '(max-width: 600px) 50vw, 300px')), 'time' => Timing::label(Timing::minutes($data)));
        }
        return $out;
    }

    /** JSON for assets/recipe.js; only what the browser needs to scale and convert amounts. */
    public static function script_data(array $d): array {
        $rows = array();
        foreach ($d['groups'] as $g) foreach ($g['items'] as $r) $rows[$r['id']] = array('n' => $r['numbers'], 'm' => $r['measure'], 'a' => $r['amount'], 'u' => $r['unit'], 'name' => $r['name'], 'notes' => $r['notes']);
        $timers = array();
        foreach ($d['method'] as $section) foreach ($section['steps'] as $s) if ($s['timer']) $timers[$s['id']] = $s['timer'];
        return array('servings' => $d['servings'], 'system' => $d['unit_system'] === 'us' ? 'us' : 'metric', 'rows' => $rows, 'timers' => $timers, 'url' => $d['url'], 'id' => $d['id']);
    }

    public static function render(int $id): string {
        if (get_post_type($id) !== Content::TYPE) return '';
        $card = self::data($id);
        $template = locate_template(array('pms-pretty-recipes/card.php'));
        if ($template === '') $template = dirname(PLUGIN_FILE) . '/templates/card.php';
        Frontend::enqueue($card);
        ob_start();
        include $template;
        return (string) ob_get_clean();
    }
}
