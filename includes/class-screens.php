<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Recipe list and taxonomy screens (dishes, cuisines, diets, tags, ingredient library) in the PMS admin style,
 * with one navigation bar between them. The block editor keeps its own layout.
 */
final class Screens {
    const THEME_HANDLE = 'pms-admin-theme-pms-pretty-recipes';

    public static function boot(): void {
        add_filter('admin_body_class', array(__CLASS__, 'body_class'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'), 100);
        // Same place as on PMScripts.com: after Screen Options and Help, before the page content.
        add_action('all_admin_notices', array(__CLASS__, 'navigation'), 0);
    }

    /** Taxonomies that belong to recipes. */
    private static function taxonomies(): array {
        return array_merge(array_keys(Classification::taxonomies()), array('post_tag', Ingredients::TAXONOMY));
    }

    public static function is_screen(): bool {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) return false;
        if ($screen->base === 'edit' && $screen->post_type === Content::TYPE) return true;
        if (!in_array($screen->base, array('edit-tags', 'term'), true) || !in_array($screen->taxonomy, self::taxonomies(), true)) return false;
        // Tags are shared with posts: only the recipe view of them gets the recipe look.
        return $screen->taxonomy !== 'post_tag' || $screen->post_type === Content::TYPE;
    }

    public static function body_class($classes) {
        if (!self::is_screen()) return $classes;
        $list = preg_split('/\s+/', trim((string) $classes));
        return $classes . (in_array('pms-ui', $list, true) ? '' : ' pms-ui') . ' pmsrp-screen ';
    }

    public static function assets(): void {
        if (!self::is_screen()) return;
        if (!wp_style_is(self::THEME_HANDLE, 'enqueued')) wp_enqueue_style(self::THEME_HANDLE, plugins_url('assets/pms-admin-theme.css', PLUGIN_FILE), array(), '2026.10.11.1');
        wp_enqueue_style('pmsrp-screens', plugins_url('assets/screens.css', PLUGIN_FILE), array(self::THEME_HANDLE), asset_version('assets/screens.css'));
    }

    /** @return array<int,array{0:string,1:string,2:bool}> label, URL, current */
    public static function links(): array {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $base = $screen ? $screen->base : '';
        $current_tax = $screen ? (string) $screen->taxonomy : '';
        $links = array();
        if (current_user_can('edit_posts')) {
            $links[] = array(__('All recipes', 'pms-pretty-recipes'), admin_url('edit.php?post_type=' . Content::TYPE), $base === 'edit');
            $links[] = array(__('Add recipe', 'pms-pretty-recipes'), admin_url('post-new.php?post_type=' . Content::TYPE), false);
        }
        foreach (self::taxonomies() as $taxonomy) {
            $tax = get_taxonomy($taxonomy);
            if (!$tax || !current_user_can($tax->cap->manage_terms)) continue;
            $links[] = array((string) $tax->labels->name, admin_url('edit-tags.php?taxonomy=' . $taxonomy . '&post_type=' . Content::TYPE), $current_tax === $taxonomy);
        }
        if (current_user_can(Admin::CAPABILITY)) $links[] = array(__('Settings', 'pms-pretty-recipes'), Admin::url('settings'), false);
        return $links;
    }

    public static function navigation(): void {
        if (!self::is_screen()) return;
        echo '<nav class="pms-section-navigation pmsrp-section-nav" aria-label="' . esc_attr__('PMS Pretty Recipes sections', 'pms-pretty-recipes') . '"><strong>PMS Pretty Recipes</strong><div>';
        foreach (self::links() as $link) {
            echo '<a class="button' . ($link[2] ? ' button-primary' : '') . '" href="' . esc_url($link[1]) . '"' . ($link[2] ? ' aria-current="page"' : '') . '>' . esc_html($link[0]) . '</a>';
        }
        echo '</div></nav>';
    }
}
