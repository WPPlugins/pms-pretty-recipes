<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * “Get started” checklist at the top of the Overview tab (the page opens after activation). Each step ticks itself
 * when it is done: first recipe, import from another recipe plugin (only when one is found), card colour, recipes
 * shown to readers. One click creates a sample recipe draft to look at. The owner can hide the checklist.
 */
final class Onboarding {
    const HIDDEN = 'pmsrp_onboarding_hidden';
    const SAMPLE = '_pmsrp_sample';

    public static function boot(): void {
        add_action('admin_post_pmsrp_sample', array(__CLASS__, 'sample'));
        add_action('admin_post_pmsrp_onboarding', array(__CLASS__, 'toggle'));
    }

    /** Whether a published post or page already shows recipes, the recipe search or a recipe card. */
    public static function shown_to_readers(): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one indexed status/type lookup with LIKE, admin screen only.
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN (%s, 'revision', 'nav_menu_item') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
            Content::TYPE, '%[pms_recipe%', '%<!-- wp:pms-pretty-recipes/%'
        ));
    }

    /** Steps: key => [done, title, text, buttons (label => url)]. */
    public static function steps(): array {
        $count = wp_count_posts(Content::TYPE);
        $published = (int) ($count->publish ?? 0);
        $steps = array();
        $buttons = array(__('Add recipe', 'pms-pretty-recipes') => admin_url('post-new.php?post_type=' . Content::TYPE));
        $sample = self::sample_id();
        if ($sample) $buttons[__('Open the sample recipe', 'pms-pretty-recipes')] = (string) get_edit_post_link($sample, 'raw');
        else $buttons[__('Create a sample recipe', 'pms-pretty-recipes')] = wp_nonce_url(admin_url('admin-post.php?action=pmsrp_sample'), 'pmsrp_sample');
        $steps['recipe'] = array($published > 0, __('Publish your first recipe', 'pms-pretty-recipes'), __('Write a short introduction, then fill in the card: ingredients from the library, steps, times. Not sure where to start? Open a sample recipe and look around.', 'pms-pretty-recipes'), $buttons);
        $found = Import::candidates();
        if ($found['posts'] || $found['converted']) {
            /* translators: %d: number of recipes found in other recipe plugins */
            $text = sprintf(_n('We found %d recipe from another recipe plugin. Move it here with its ratings and images; the original stays until you remove it.', 'We found %d recipes from another recipe plugin. Move them here with their ratings and images; the originals stay until you remove them.', max(1, count($found['posts'])), 'pms-pretty-recipes'), count($found['posts']));
            $steps['import'] = array(!$found['posts'] && $found['converted'], __('Bring your recipes over', 'pms-pretty-recipes'), $text, array(__('Open import', 'pms-pretty-recipes') => Admin::url('import')));
        }
        $accent = sanitize_hex_color((string) (Plugin::settings()['accent'] ?? '')) ?: Plugin::ACCENT;
        $steps['design'] = array(strtolower($accent) !== strtolower(Plugin::ACCENT) || (bool) get_option('pmsrp_pro_design'), __('Match your site’s colours', 'pms-pretty-recipes'), __('Pick the accent colour of the recipe card so it fits your theme.', 'pms-pretty-recipes'), array(__('Card design', 'pms-pretty-recipes') => Admin::url('design')));
        $steps['show'] = array(self::shown_to_readers(), __('Show recipes to your readers', 'pms-pretty-recipes'), __('Put a recipe grid or the recipe search on a page. In the block editor click + and type “recipe”; in other editors paste a shortcode:', 'pms-pretty-recipes'), array());
        return $steps;
    }

    /** The sample recipe made by this checklist, if it still exists. */
    public static function sample_id(): int {
        $ids = get_posts(array('post_type' => Content::TYPE, 'post_status' => array('draft', 'publish', 'pending', 'private'), 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => self::SAMPLE, 'meta_value' => '1')); // phpcs:ignore WordPress.DB.SlowDBQuery -- admin screen only.
        return $ids ? (int) $ids[0] : 0;
    }

    /** The checklist card; nothing when every step is done or the owner hid it. */
    public static function render(): void {
        if (!current_user_can(Admin::CAPABILITY)) return;
        $steps = self::steps();
        $done = count(array_filter($steps, static function ($s) { return $s[0]; }));
        $hidden = (bool) get_option(self::HIDDEN);
        $toggle = wp_nonce_url(admin_url('admin-post.php?action=pmsrp_onboarding&hide=' . ($hidden ? '0' : '1')), 'pmsrp_onboarding');
        if ($hidden || $done === count($steps)) {
            if ($hidden && $done < count($steps)) echo '<p class="pmsrp-onboarding__show"><a href="' . esc_url($toggle) . '">' . esc_html__('Show the “Get started” checklist', 'pms-pretty-recipes') . '</a></p>';
            return;
        }
        echo '<section class="pmsrp-card pmsrp-onboarding" aria-labelledby="pmsrp-onboarding-title"><div class="pmsrp-onboarding__head"><h3 id="pmsrp-onboarding-title">' . esc_html__('Get started', 'pms-pretty-recipes') . '</h3>';
        /* translators: 1: steps done, 2: all steps */
        echo '<span class="pmsrp-onboarding__progress">' . esc_html(sprintf(__('%1$d of %2$d done', 'pms-pretty-recipes'), $done, count($steps))) . '</span>';
        echo '<progress max="' . count($steps) . '" value="' . (int) $done . '" aria-hidden="true"></progress></div><ol class="pmsrp-onboarding__steps">';
        foreach ($steps as $key => $step) {
            echo '<li class="pmsrp-onboarding__step' . ($step[0] ? ' is-done' : '') . '"><span class="pmsrp-onboarding__tick" aria-hidden="true">' . ($step[0] ? '✓' : '') . '</span><div><strong>' . esc_html($step[1]) . '</strong>';
            if ($step[0]) {
                echo ' <span class="screen-reader-text">' . esc_html__('Done', 'pms-pretty-recipes') . '</span></div></li>';
                continue;
            }
            echo '<p>' . esc_html($step[2]) . '</p>';
            if ($key === 'show') {
                echo '<p class="pmsrp-onboarding__codes"><code>[pms_recipes]</code> <code>[pms_recipe_search]</code></p>';
            }
            if ($step[3]) {
                echo '<p class="pmsrp-buttons">';
                $first = true;
                foreach ($step[3] as $label => $url) {
                    echo '<a class="button' . ($first ? ' button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
                    $first = false;
                }
                echo '</p>';
            }
            echo '</div></li>';
        }
        echo '</ol><p class="pmsrp-onboarding__hide"><a href="' . esc_url($toggle) . '">' . esc_html__('Hide this checklist', 'pms-pretty-recipes') . '</a></p></section>';
    }

    public static function toggle(): void {
        if (!current_user_can(Admin::CAPABILITY)) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_onboarding');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
        if (isset($_GET['hide']) && $_GET['hide'] === '1') update_option(self::HIDDEN, 1, false); else delete_option(self::HIDDEN);
        wp_safe_redirect(Admin::url('overview'));
        exit;
    }

    /** One sample recipe draft (made once; later clicks open it), in the site language, using the ingredient library. */
    public static function sample(): void {
        if (!current_user_can('edit_posts') || !current_user_can(Admin::CAPABILITY)) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_sample');
        $id = self::sample_id();
        if (!$id) $id = self::create_sample();
        if (is_wp_error($id) || !$id) wp_die(esc_html__('The sample recipe could not be created.', 'pms-pretty-recipes'));
        wp_safe_redirect((string) get_edit_post_link((int) $id, 'raw'));
        exit;
    }

    /** @return int|\WP_Error */
    public static function create_sample() {
        $id = wp_insert_post(array(
            'post_type' => Content::TYPE,
            'post_status' => 'draft',
            'post_title' => __('Fluffy pancakes (sample)', 'pms-pretty-recipes'),
            'post_content' => '<!-- wp:paragraph --><p>' . esc_html__('This is a sample recipe. Write a few sentences about the dish here: where it comes from, what makes it good, a tip or two. The recipe card below shows the ingredients and steps. Delete this draft when you no longer need it.', 'pms-pretty-recipes') . '</p><!-- /wp:paragraph -->',
        ), true);
        if (is_wp_error($id)) return $id;
        $rows = array(
            array('250', 'g', __('Wheat flour', 'pms-pretty-recipes')),
            array('2', '', __('Egg', 'pms-pretty-recipes')),
            array('300', 'ml', __('Milk', 'pms-pretty-recipes')),
            array('1', 'tbsp', __('Sugar', 'pms-pretty-recipes')),
            array('30', 'g', __('Butter', 'pms-pretty-recipes')),
        );
        $items = array();
        foreach ($rows as $n => $row) {
            $term = Ingredients::resolve($row[2], true);
            $items[] = array('id' => 'i' . ($n + 1), 'amount' => $row[0], 'unit' => $row[1], 'name' => $row[2], 'ingredient_ids' => is_wp_error($term) ? array() : array((int) $term));
        }
        $data = array_replace(Model::defaults(), array(
            'servings' => 4, 'unit_system' => 'metric', 'prep' => 10, 'cook' => 15, 'difficulty' => __('Easy', 'pms-pretty-recipes'),
            'summary' => __('Soft, thick pancakes ready in 25 minutes.', 'pms-pretty-recipes'),
            'groups' => array(array('title' => '', 'items' => $items)),
            'steps' => array(
                array('id' => 's1', 'text' => __('Whisk the flour, sugar, eggs and milk into a smooth batter.', 'pms-pretty-recipes')),
                array('id' => 's2', 'text' => __('Melt the butter in a frying pan and stir half of it into the batter.', 'pms-pretty-recipes')),
                array('id' => 's3', 'text' => __('Fry small pancakes for about 2 minutes on each side, until golden.', 'pms-pretty-recipes')),
            ),
        ));
        if (!Model::save((int) $id, $data)) {
            wp_delete_post((int) $id, true);
            return new \WP_Error('pmsrp_sample', __('The sample recipe could not be created.', 'pms-pretty-recipes'));
        }
        update_post_meta((int) $id, self::SAMPLE, '1');
        return (int) $id;
    }
}
