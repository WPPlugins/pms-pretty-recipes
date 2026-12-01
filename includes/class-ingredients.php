<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Private ingredient library: one identity per ingredient, with aliases. Each use in a recipe keeps its own
 * amount, unit, wording and preparation. No public ingredient pages.
 */
final class Ingredients {
    const TAXONOMY = 'pmsrp_ingredient';
    const ALIASES = '_pmsrp_aliases';
    const DICTIONARY_LIMIT = 10000;

    public static function boot(): void {
        add_filter('pre_insert_term', array(__CLASS__, 'reject_duplicate'), 10, 2);
        add_action(self::TAXONOMY . '_add_form_fields', array(__CLASS__, 'form'));
        add_action(self::TAXONOMY . '_edit_form_fields', array(__CLASS__, 'form'));
        add_action('created_' . self::TAXONOMY, array(__CLASS__, 'save'));
        add_action('edited_' . self::TAXONOMY, array(__CLASS__, 'save'));
    }

    public static function register(): void {
        if (taxonomy_exists(self::TAXONOMY)) return;
        register_taxonomy(self::TAXONOMY, array(Content::TYPE), array(
            'labels' => array(
                'name' => __('Ingredient library', 'pms-pretty-recipes'),
                'singular_name' => __('Ingredient', 'pms-pretty-recipes'),
                'menu_name' => __('Ingredients', 'pms-pretty-recipes'),
                'add_new_item' => __('Add ingredient', 'pms-pretty-recipes'),
                'edit_item' => __('Edit ingredient', 'pms-pretty-recipes'),
                'update_item' => __('Update ingredient', 'pms-pretty-recipes'),
                'search_items' => __('Search ingredients', 'pms-pretty-recipes'),
                'not_found' => __('No ingredients found.', 'pms-pretty-recipes'),
            ),
            'hierarchical' => false,
            'public' => false,
            'show_ui' => true,
            'show_in_rest' => false,
            'show_admin_column' => false,
            'meta_box_cb' => false,
            'rewrite' => false,
            'query_var' => false,
            'capabilities' => array('manage_terms' => 'manage_categories', 'edit_terms' => 'manage_categories', 'delete_terms' => 'manage_categories', 'assign_terms' => 'edit_posts'),
        ));
        register_term_meta(self::TAXONOMY, self::ALIASES, array(
            'type' => 'string',
            'single' => true,
            'show_in_rest' => false,
            'sanitize_callback' => static function ($v) { return is_string($v) ? mb_substr(sanitize_textarea_field($v), 0, 2000) : ''; },
            'auth_callback' => static function () { return current_user_can('manage_categories'); },
        ));
    }

    public static function key(string $name): string {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($name), ENT_QUOTES, 'UTF-8'))));
    }

    public static function aliases(int $id): array {
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) get_term_meta($id, self::ALIASES, true)))));
    }

    /** Normalised name or alias => list of term IDs. More than one ID means a conflict that must not be resolved silently. */
    public static function dictionary(): array {
        $out = array();
        $terms = get_terms(array('taxonomy' => self::TAXONOMY, 'hide_empty' => false, 'number' => self::DICTIONARY_LIMIT));
        if (is_wp_error($terms)) return $out;
        foreach ($terms as $term) {
            foreach (array_merge(array($term->name), self::aliases((int) $term->term_id)) as $name) {
                $key = self::key($name);
                if ($key !== '') $out[$key][] = (int) $term->term_id;
            }
        }
        return $out;
    }

    public static function reject_duplicate($name, $taxonomy) {
        if ($taxonomy !== self::TAXONOMY || is_wp_error($name)) return $name;
        return !empty(self::dictionary()[self::key((string) $name)])
            ? new \WP_Error('pmsrp_ingredient_duplicate', __('This ingredient or alias already exists in the library.', 'pms-pretty-recipes'))
            : $name;
    }

    /** @return int|\WP_Error */
    public static function resolve(string $name, bool $create = false) {
        $key = self::key($name);
        if ($key === '' || mb_strlen($key) > 200) return new \WP_Error('pmsrp_ingredient_name', __('Invalid ingredient name.', 'pms-pretty-recipes'));
        $ids = array_values(array_unique(self::dictionary()[$key] ?? array()));
        if (count($ids) > 1) return new \WP_Error('pmsrp_ingredient_ambiguous', __('This name or alias belongs to more than one library ingredient.', 'pms-pretty-recipes'));
        if ($ids) return $ids[0];
        if (!$create || !current_user_can('manage_categories')) return new \WP_Error('pmsrp_ingredient_unknown', __('Choose an ingredient from the library.', 'pms-pretty-recipes'));
        $term = wp_insert_term(trim(wp_strip_all_tags($name)), self::TAXONOMY);
        return is_wp_error($term) ? $term : (int) $term['term_id'];
    }

    /** Adds an alias unless it already names another ingredient. */
    public static function alias(int $id, string $name): bool {
        if (!current_user_can('manage_categories') || !term_exists($id, self::TAXONOMY)) return false;
        if (array_diff(array_unique(self::dictionary()[self::key($name)] ?? array()), array($id))) return false;
        $name = trim(wp_strip_all_tags($name));
        if ($name === '' || mb_strlen($name) > 200) return false;
        $value = implode("\n", array_unique(array_merge(self::aliases($id), array($name))));
        if (mb_strlen($value) > 2000) return false;
        update_term_meta($id, self::ALIASES, $value);
        return get_term_meta($id, self::ALIASES, true) === $value;
    }

    public static function form($term = null): void {
        $id = $term instanceof \WP_Term ? (int) $term->term_id : 0;
        wp_nonce_field('pmsrp_ingredient_fields', 'pmsrp_ingredient_nonce');
        $label = esc_html__('Aliases (one per line)', 'pms-pretty-recipes');
        $help = esc_html__('Other names for the same ingredient, for example singular and plural forms. An alias cannot belong to two ingredients.', 'pms-pretty-recipes');
        $field = '<textarea id="pmsrp-ingredient-aliases" name="pmsrp_ingredient[aliases]" rows="4" maxlength="2000">' . esc_textarea($id ? implode("\n", self::aliases($id)) : '') . '</textarea><p class="description">' . $help . '</p>';
        if ($id) echo '<tr class="form-field"><th scope="row"><label for="pmsrp-ingredient-aliases">' . $label . '</label></th><td>' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        else echo '<div class="form-field"><label for="pmsrp-ingredient-aliases">' . $label . '</label>' . $field . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        /** Add-ons may print more library fields here. */
        do_action('pmsrp_ingredient_form_fields', $id);
    }

    public static function save(int $id): void {
        if (!current_user_can('manage_categories')) return;
        $nonce = isset($_POST['pmsrp_ingredient_nonce']) && is_string($_POST['pmsrp_ingredient_nonce']) ? sanitize_text_field(wp_unslash($_POST['pmsrp_ingredient_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'pmsrp_ingredient_fields') || !isset($_POST['pmsrp_ingredient']) || !is_array($_POST['pmsrp_ingredient'])) return;
        // Every value is sanitised here; add-ons receive only sanitised fields and still validate their own.
        $input = map_deep(wp_unslash($_POST['pmsrp_ingredient']), 'sanitize_textarea_field');
        $aliases = $input['aliases'] ?? null;
        if (is_string($aliases) && mb_strlen($aliases) <= 2000) {
            $dictionary = self::dictionary();
            $clean = array();
            foreach (preg_split('/\r?\n/', $aliases) as $alias) {
                $alias = trim($alias);
                if ($alias === '') continue;
                if (array_diff($dictionary[self::key($alias)] ?? array(), array($id))) {
                    Editor::notice(__('Aliases were not saved: one of them already belongs to another ingredient.', 'pms-pretty-recipes'));
                    $clean = null;
                    break;
                }
                $clean[] = $alias;
            }
            if ($clean !== null) update_term_meta($id, self::ALIASES, implode("\n", array_unique($clean)));
        }
        do_action('pmsrp_ingredient_saved', $id, $input);
    }

    /** Library names of each use (or the visible name of an unlinked use). */
    public static function names(array $rows): array {
        $names = array();
        foreach ($rows as $row) {
            if (empty($row['ingredient_ids'])) {
                $names[] = $row['name'];
                continue;
            }
            foreach ($row['ingredient_ids'] as $id) {
                $t = get_term($id, self::TAXONOMY);
                if ($t && !is_wp_error($t)) $names[] = $t->name;
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Prepares the chosen queries once and returns a counter of matching queries for a recipe's rows.
     * A known library name or alias matches by ID; otherwise by substring of the visible name.
     */
    public static function matcher(array $queries, ?array $dictionary = null): \Closure {
        if (!$queries) return static function (array $rows): int { return 0; };
        $dictionary = $dictionary ?? self::dictionary();
        $prepared = array();
        foreach ($queries as $query) $prepared[] = array($dictionary[self::key($query)] ?? array(), mb_strtolower($query));
        return static function (array $rows) use ($prepared): int {
            $matches = 0;
            $lower = array();
            foreach ($prepared as $entry) {
                list($ids, $query) = $entry;
                foreach ($rows as $index => $row) {
                    if ($ids && !empty($row['ingredient_ids'])) {
                        $matched = (bool) array_intersect($ids, $row['ingredient_ids']);
                    } else {
                        if (!isset($lower[$index])) $lower[$index] = mb_strtolower($row['name']);
                        $matched = $query !== '' && strpos($lower[$index], $query) !== false;
                    }
                    if ($matched) {
                        $matches++;
                        break;
                    }
                }
            }
            return $matches;
        };
    }
}
