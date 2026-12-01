<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Recipe post type and its own classification. No assumption about the site's categories. */
final class Content {
    const TYPE = 'pmsrp_recipe';
    const META = '_pmsrp_recipe';
    const SCHEMA_META = '_pmsrp_recipe_schema';

    public static function register(): void {
        if (post_type_exists(self::TYPE)) return;
        register_post_type(self::TYPE, array(
            'labels' => array(
                'name' => __('Recipes', 'pms-pretty-recipes'),
                'singular_name' => __('Recipe', 'pms-pretty-recipes'),
                'add_new_item' => __('Add recipe', 'pms-pretty-recipes'),
                'edit_item' => __('Edit recipe', 'pms-pretty-recipes'),
                'new_item' => __('New recipe', 'pms-pretty-recipes'),
                'view_item' => __('View recipe', 'pms-pretty-recipes'),
                'search_items' => __('Search recipes', 'pms-pretty-recipes'),
                'not_found' => __('No recipes found.', 'pms-pretty-recipes'),
                'all_items' => __('All recipes', 'pms-pretty-recipes'),
                'menu_name' => __('Recipes', 'pms-pretty-recipes'),
            ),
            'public' => true,
            'has_archive' => true,
            'show_in_rest' => true,
            'menu_icon' => 'dashicons-carrot',
            'menu_position' => 21,
            'rewrite' => array('slug' => self::slug(), 'with_front' => false),
            'supports' => array('title', 'editor', 'excerpt', 'thumbnail', 'author', 'revisions', 'custom-fields', 'comments'),
            'taxonomies' => array('post_tag'),
        ));
        // Full labels: without them WordPress shows “Add Category”, “Search Categories” on these screens.
        $more = array(
            'pmsrp_dish' => array('add_new_item' => __('Add dish', 'pms-pretty-recipes'), 'edit_item' => __('Edit dish', 'pms-pretty-recipes'), 'update_item' => __('Update dish', 'pms-pretty-recipes'), 'search_items' => __('Search dishes', 'pms-pretty-recipes'), 'parent_item' => __('Parent dish', 'pms-pretty-recipes'), 'not_found' => __('No dishes found.', 'pms-pretty-recipes')),
            'pmsrp_cuisine' => array('add_new_item' => __('Add cuisine', 'pms-pretty-recipes'), 'edit_item' => __('Edit cuisine', 'pms-pretty-recipes'), 'update_item' => __('Update cuisine', 'pms-pretty-recipes'), 'search_items' => __('Search cuisines', 'pms-pretty-recipes'), 'parent_item' => __('Parent cuisine', 'pms-pretty-recipes'), 'not_found' => __('No cuisines found.', 'pms-pretty-recipes')),
            'pmsrp_diet' => array('add_new_item' => __('Add diet', 'pms-pretty-recipes'), 'edit_item' => __('Edit diet', 'pms-pretty-recipes'), 'update_item' => __('Update diet', 'pms-pretty-recipes'), 'search_items' => __('Search diets', 'pms-pretty-recipes'), 'parent_item' => __('Parent diet', 'pms-pretty-recipes'), 'not_found' => __('No diets found.', 'pms-pretty-recipes')),
        );
        foreach (Classification::taxonomies() as $taxonomy => $labels) {
            register_taxonomy($taxonomy, array(self::TYPE), array(
                'labels' => array_merge(array('name' => $labels[0], 'singular_name' => $labels[1], 'menu_name' => $labels[0]), $more[$taxonomy] ?? array()),
                'hierarchical' => true,
                'public' => true,
                'show_in_rest' => true,
                'show_admin_column' => true,
                'rewrite' => array('slug' => $labels[2], 'with_front' => false),
            ));
        }
        register_post_meta(self::TYPE, self::META, array(
            'type' => 'object',
            'single' => true,
            'show_in_rest' => false,
            'revisions_enabled' => true,
            'auth_callback' => static function ($allowed, $key, $id) { return current_user_can('edit_post', (int) $id); },
        ));
        register_post_meta(self::TYPE, self::SCHEMA_META, array(
            'type' => 'integer',
            'single' => true,
            'show_in_rest' => false,
            'revisions_enabled' => true,
            'auth_callback' => static function ($allowed, $key, $id) { return current_user_can('edit_post', (int) $id); },
        ));
    }

    /** URL base. Chosen once in the site language at activation and stored, so a later language change never moves URLs. */
    /**
     * Address of recipe pages. It follows the site language (recipes, przepisy, recept, rezepte, recettes, recetas)
     * until the owner types an own address.
     */
    public static function slug(): string {
        $settings = Plugin::settings();
        $slug = sanitize_title((string) ($settings['slug'] ?? ''));
        return Plugin::slug_custom() && $slug !== '' ? $slug : self::default_slug();
    }

    /** Addresses the plugin suggests in its languages; a saved one of these is not treated as the owner's choice. */
    public static function language_slugs(): array {
        return array_column(self::language_map(), 0);
    }

    /** Slugs that move with the language; their change triggers one rewrite flush. */
    public static function rewrite_signature(): string {
        $parts = array(self::slug());
        foreach (Classification::taxonomies() as $t) $parts[] = $t[2];
        return md5(implode('|', $parts));
    }

    /**
     * Addresses per site language (never the visitor's or editor's language, so addresses stay stable):
     * recipes, dish, cuisine, diet.
     */
    public static function language_map(): array {
        return array(
            'pl' => array('przepisy', 'przepisy-danie', 'przepisy-kuchnia', 'przepisy-dieta'),
            'sv' => array('recept', 'recept-ratt', 'recept-kok', 'recept-kost'),
            'de' => array('rezepte', 'rezepte-gericht', 'rezepte-kueche', 'rezepte-ernaehrung'),
            'fr' => array('recettes', 'recettes-plat', 'recettes-cuisine', 'recettes-regime'),
            'es' => array('recetas', 'recetas-plato', 'recetas-cocina', 'recetas-dieta'),
            'en' => array('recipes', 'recipe-dish', 'recipe-cuisine', 'recipe-diet'),
        );
    }

    /** @return string[] recipes, dish, cuisine, diet for the site language */
    public static function language_slugs_for_site(): array {
        $locale = (string) get_option('WPLANG', '');
        $locale = $locale !== '' ? $locale : (defined('WPLANG') && WPLANG ? (string) WPLANG : 'en_US');
        $map = self::language_map();
        return $map[strtolower(substr($locale, 0, 2))] ?? $map['en'];
    }

    public static function default_slug(): string {
        return self::language_slugs_for_site()[0];
    }
}
