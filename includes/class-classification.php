<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Dish, cuisine and diet: separate hierarchical recipe fields, edited in the native editor panels (block and classic).
 * Filters combine them with AND and include child terms.
 */
final class Classification {
    const MAX_TERMS = 21;

    /** taxonomy => [plural, singular, rewrite slug] */
    public static function taxonomies(): array {
        return array(
            'pmsrp_dish' => array(__('Dishes', 'pms-pretty-recipes'), __('Dish', 'pms-pretty-recipes'), Content::language_slugs_for_site()[1]),
            'pmsrp_cuisine' => array(__('Cuisines', 'pms-pretty-recipes'), __('Cuisine', 'pms-pretty-recipes'), Content::language_slugs_for_site()[2]),
            'pmsrp_diet' => array(__('Diets', 'pms-pretty-recipes'), __('Diet', 'pms-pretty-recipes'), Content::language_slugs_for_site()[3]),
        );
    }

    /** @return array|\WP_Error taxonomy => term IDs */
    public static function validate($input) {
        $taxonomies = self::taxonomies();
        if (!is_array($input) || array_diff(array_keys($input), array_keys($taxonomies))) return new \WP_Error('pmsrp_classification', __('Invalid recipe classification.', 'pms-pretty-recipes'));
        $out = array();
        foreach ($input as $taxonomy => $values) {
            $object = get_taxonomy($taxonomy);
            if (!$object || !current_user_can($object->cap->assign_terms)) return new \WP_Error('pmsrp_classification_permission', __('You cannot assign this recipe classification.', 'pms-pretty-recipes'));
            if (!is_array($values) || count($values) > self::MAX_TERMS) return new \WP_Error('pmsrp_classification', __('Too many classification terms.', 'pms-pretty-recipes'));
            $out[$taxonomy] = array();
            foreach ($values as $value) {
                if ($value === '') continue;
                if ((!is_string($value) && !is_int($value)) || !ctype_digit((string) $value) || (int) $value <= 0 || !term_exists((int) $value, $taxonomy)) return new \WP_Error('pmsrp_classification', __('Choose an existing term in the correct recipe field.', 'pms-pretty-recipes'));
                $out[$taxonomy][] = (int) $value;
            }
            $out[$taxonomy] = array_values(array_unique($out[$taxonomy]));
        }
        return $out;
    }

    /** All or nothing: restores previous terms when one taxonomy fails. */
    public static function save(int $id, array $input): bool {
        if (get_post_type($id) !== Content::TYPE || !current_user_can('edit_post', $id)) return false;
        $v = self::validate($input);
        if (is_wp_error($v)) return false;
        $before = array();
        foreach (array_keys($v) as $taxonomy) {
            $old = wp_get_object_terms($id, $taxonomy, array('fields' => 'ids'));
            if (is_wp_error($old)) return false;
            $before[$taxonomy] = $old;
        }
        foreach ($v as $taxonomy => $ids) {
            if (is_wp_error(wp_set_object_terms($id, $ids, $taxonomy))) {
                foreach ($before as $name => $old) wp_set_object_terms($id, $old, $name);
                return false;
            }
        }
        return true;
    }

    /** Public filter selection from slugs: one term per taxonomy. */
    public static function selection(array $input): array {
        $out = array();
        foreach (array_keys(self::taxonomies()) as $taxonomy) {
            $slug = $input[$taxonomy] ?? '';
            if (!is_string($slug) || $slug === '' || strlen($slug) > 200 || $slug !== sanitize_title($slug)) continue;
            $term = get_term_by('slug', $slug, $taxonomy);
            if ($term instanceof \WP_Term) $out[$taxonomy] = $term;
        }
        return $out;
    }

    public static function query(array $selection): array {
        $out = array();
        foreach ($selection as $taxonomy => $term) {
            if (isset(self::taxonomies()[$taxonomy]) && $term instanceof \WP_Term && $term->taxonomy === $taxonomy) {
                $out[] = array('taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => array($term->term_id), 'include_children' => true);
            }
        }
        // A visitor's filter by dish/cuisine/diet: a taxonomy query is the only way to narrow recipes by term.
        return $out ? array('tax_query' => // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
            array_merge(array('relation' => 'AND'), $out)) : array();
    }
}
