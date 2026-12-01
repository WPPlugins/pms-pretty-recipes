<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** PMS Pretty Recipes page in the shared “PM Scripts” menu, in the common PMS layout. */
final class Admin {
    const PAGE = 'pms-pretty-recipes';
    const CAPABILITY = 'manage_options';

    public static function boot(): void {
        add_action('init', array(__CLASS__, 'register_product'));
        pms_admin_menu_redirect_after_activation(PLUGIN_FILE, self::PAGE, self::CAPABILITY);
        add_action('admin_menu', array(__CLASS__, 'menu'), 20);
        add_action('admin_post_pmsrp_settings', array(__CLASS__, 'save'));
        add_filter('plugin_action_links_' . plugin_basename(PLUGIN_FILE), array(__CLASS__, 'links'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
    }

    /** Registered on init, after the translations are loaded. */
    public static function register_product(): void {
        pms_admin_menu_register_product(self::PAGE, 'PMS Pretty Recipes', self::CAPABILITY, __('Recipe cards with an ingredient library, scalable servings and cook mode.', 'pms-pretty-recipes'));
    }

    public static function assets(string $hook): void {
        if (strpos($hook, self::PAGE) === false) return;
        wp_enqueue_style('pmsrp-admin', plugins_url('assets/admin.css', PLUGIN_FILE), array(), asset_version('assets/admin.css'));
        wp_enqueue_script('pmsrp-admin', plugins_url('assets/admin.js', PLUGIN_FILE), array(), asset_version('assets/admin.js'), array('in_footer' => true, 'strategy' => 'defer'));
    }

    public static function menu(): void {
        add_submenu_page(PMS_ADMIN_MENU_SLUG, 'PMS Pretty Recipes', 'Pretty Recipes', self::CAPABILITY, self::PAGE, array(__CLASS__, 'render'));
    }

    public static function links(array $links): array {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">' . esc_html__('Settings', 'pms-pretty-recipes') . '</a>');
        return $links;
    }

    /** id => label. Add-ons add tabs through the filter and render them with the pmsrp_admin_tab_{id} action. */
    public static function tabs(): array {
        $tabs = array('overview' => __('Overview', 'pms-pretty-recipes'), 'settings' => __('Settings', 'pms-pretty-recipes'), 'import' => __('Import', 'pms-pretty-recipes'));
        $extra = apply_filters('pmsrp_admin_tabs', array());
        foreach (is_array($extra) ? $extra : array() as $id => $label) {
            if (is_string($id) && preg_match('/^[a-z][a-z0-9-]{1,30}$/D', $id) && is_string($label) && !isset($tabs[$id])) $tabs[$id] = $label;
        }
        // Card design: the accent colour and the credit link; an add-on may replace it with a full designer.
        if (!isset($tabs['design'])) $tabs['design'] = __('Card design', 'pms-pretty-recipes');
        return $tabs;
    }

    public static function url(string $tab): string {
        return admin_url('admin.php?page=' . self::PAGE . '&tab=' . rawurlencode($tab));
    }

    public static function render(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        $tabs = self::tabs();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection.
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
        if (!isset($tabs[$tab])) $tab = 'overview';
        echo '<div class="wrap pmsrp-admin"><h1 class="screen-reader-text">PMS Pretty Recipes</h1><hr class="wp-header-end">';
        echo '<header class="pmsrp-admin__hero"><div><span class="pmsrp-admin__mark"><img src="' . esc_url(plugins_url('assets/PMS_Logo.png', PLUGIN_FILE)) . '" alt="PMScripts"></span>';
        echo '<div><h2>PMS Pretty Recipes</h2><p>' . esc_html__('Recipe cards with an ingredient library, scalable servings and cook mode.', 'pms-pretty-recipes') . '</p></div></div></header>';
        echo '<div class="pmsrp-admin__notices">';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag after the nonce-checked save redirect.
        if (isset($_GET['saved'])) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved.', 'pms-pretty-recipes') . '</p></div>';
        do_action('pmsrp_admin_notices');
        echo '</div><div class="pmsrp-admin__layout"><nav class="pmsrp-tabs" aria-label="' . esc_attr__('PMS Pretty Recipes sections', 'pms-pretty-recipes') . '">';
        foreach ($tabs as $id => $label) echo '<a href="' . esc_url(self::url($id)) . '"' . ($id === $tab ? ' class="is-active" aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        echo '</nav><main class="pmsrp-panel">';
        if ($tab === 'overview') self::overview();
        elseif ($tab === 'settings') self::settings();
        elseif ($tab === 'import') Import::render();
        elseif ($tab === 'design' && !has_action('pmsrp_admin_tab_design')) self::design();
        else do_action('pmsrp_admin_tab_' . $tab);
        echo '</main></div></div>';
    }

    private static function overview(): void {
        $count = wp_count_posts(Content::TYPE);
        $published = (int) ($count->publish ?? 0);
        $drafts = (int) ($count->draft ?? 0);
        $ingredients = wp_count_terms(array('taxonomy' => Ingredients::TAXONOMY, 'hide_empty' => false));
        $ingredients = is_wp_error($ingredients) ? 0 : (int) $ingredients;
        Onboarding::render();
        echo '<div class="pmsrp-stats">';
        foreach (array(
            array(__('Published recipes', 'pms-pretty-recipes'), $published),
            array(__('Drafts', 'pms-pretty-recipes'), $drafts),
            array(__('Ingredients in the library', 'pms-pretty-recipes'), $ingredients),
        ) as $stat) {
            echo '<section class="pmsrp-card pmsrp-stat"><span>' . esc_html($stat[0]) . '</span><strong>' . esc_html(number_format_i18n($stat[1])) . '</strong></section>';
        }
        echo '</div><section class="pmsrp-card"><h3>' . esc_html__('Recipes', 'pms-pretty-recipes') . '</h3><p>' . esc_html__('Write the introduction in the editor and fill in the recipe card below it.', 'pms-pretty-recipes') . '</p><p class="pmsrp-buttons">';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('post-new.php?post_type=' . Content::TYPE)) . '">' . esc_html__('Add recipe', 'pms-pretty-recipes') . '</a>';
        echo '<a class="button" href="' . esc_url(admin_url('edit.php?post_type=' . Content::TYPE)) . '">' . esc_html__('All recipes', 'pms-pretty-recipes') . '</a>';
        echo '<a class="button" href="' . esc_url(admin_url('edit-tags.php?taxonomy=' . Ingredients::TAXONOMY . '&post_type=' . Content::TYPE)) . '">' . esc_html__('Ingredient library', 'pms-pretty-recipes') . '</a></p></section>';
        self::blocks_card();
        do_action('pmsrp_admin_cards');
    }

    /** Where recipes can appear: the blocks for posts and pages, and the recipe archive. */
    private static function blocks_card(): void {
        $blocks = array(
            'recipes' => array(__('Recipes', 'pms-pretty-recipes'), __('A grid of recipe cards on any page: choose columns, categories, order and page numbers.', 'pms-pretty-recipes')),
            'recipe-teaser' => array(__('Featured recipe', 'pms-pretty-recipes'), __('A small card in a blog post that links to the recipe page — good for “5 dinner ideas” posts.', 'pms-pretty-recipes')),
            'recipe' => array(__('Recipe', 'pms-pretty-recipes'), __('The whole recipe card inside a post or page.', 'pms-pretty-recipes')),
            'search' => array(__('Recipe search', 'pms-pretty-recipes'), __('A search field that suggests recipes while the visitor types. Shortcode: [pms_recipe_search].', 'pms-pretty-recipes')),
        );
        /** Lets add-ons list their own blocks (key => [name, description]). */
        $blocks = (array) apply_filters('pmsrp_admin_blocks', $blocks);
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Blocks', 'pms-pretty-recipes') . '</h3><p class="description">' . esc_html__('In the block editor click + and type “recipe”; in other editors (Elementor, classic) use the [pms_recipes] shortcode. You can also link a recipe in any text: type its name in the link field.', 'pms-pretty-recipes') . '</p><table class="widefat striped pmsrp-blocks"><tbody>';
        foreach ($blocks as $block) if (is_array($block) && count($block) === 2) echo '<tr><td><strong>' . esc_html((string) $block[0]) . '</strong></td><td>' . esc_html((string) $block[1]) . '</td></tr>';
        echo '</tbody></table>';
        $archive = get_post_type_archive_link(Content::TYPE);
        if ($archive) echo '<p class="pmsrp-blocks__archive">' . esc_html__('All recipes as a grid of cards:', 'pms-pretty-recipes') . ' <a href="' . esc_url($archive) . '">' . esc_html(untrailingslashit((string) preg_replace('~^https?://~', '', $archive))) . '</a></p>';
        echo '</section>';
    }

    private static function settings(): void {
        $settings = Plugin::settings();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><section class="pmsrp-card"><h3>' . esc_html__('Recipe address', 'pms-pretty-recipes') . '</h3>';
        wp_nonce_field('pmsrp_settings');
        echo '<input type="hidden" name="action" value="pmsrp_settings"><input type="hidden" name="section" value="settings">';
        echo '<p class="pmsrp-slug"><label for="pmsrp-slug">' . esc_html__('Address of recipe pages', 'pms-pretty-recipes') . '</label><span><code>' . esc_html(home_url('/')) . '</code><input id="pmsrp-slug" name="slug" type="text" maxlength="60" value="' . esc_attr(Content::slug()) . '"><code>/…</code></span></p>';
        if (Plugin::slug_custom()) {
            /* translators: %s: address for the site language, for example /przepisy/ */
            echo '<p class="description">' . esc_html(sprintf(__('Your own address. The address for the site language is %s.', 'pms-pretty-recipes'), '/' . Content::default_slug() . '/')) . '</p>';
            echo '<p><label class="pmsrp-check"><input type="checkbox" name="slug_language" value="1"> ' . esc_html__('Use the address for the site language again', 'pms-pretty-recipes') . '</label></p>';
        } else {
            echo '<p class="description">' . esc_html__('The address follows the site language (for example /recipes/, /przepisy/, /recept/). Type another one to keep it fixed.', 'pms-pretty-recipes') . '</p>';
        }
        echo '<p class="description">' . esc_html__('Changing the address moves every recipe URL. Old addresses do not redirect automatically.', 'pms-pretty-recipes') . '</p></section>';
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Blog feed and archives', 'pms-pretty-recipes') . '</h3><p><label class="pmsrp-check"><input type="checkbox" name="in_feed" value="1"' . checked(!empty($settings['in_feed']), true, false) . '> ' . esc_html__('Show recipes in the RSS feed and in author and date archives, like posts.', 'pms-pretty-recipes') . '</label></p></section>';
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Recipe pages', 'pms-pretty-recipes') . '</h3><p><label class="pmsrp-check"><input type="checkbox" name="ratings" value="1"' . checked($settings['ratings'] !== false, true, false) . '> ' . esc_html__('Let readers rate recipes and write reviews.', 'pms-pretty-recipes') . '</label></p><fieldset class="pmsrp-radios"><legend>' . esc_html__('Review form', 'pms-pretty-recipes') . '</legend><p><label class="pmsrp-check"><input type="radio" name="review_form" value="pms"' . checked((($settings['review_form'] ?? 'pms') === 'wordpress' ? 'wordpress' : 'pms'), 'pms', false) . '> ' . esc_html__('Built-in form: stars and tags, sent without reloading the page.', 'pms-pretty-recipes') . '</label></p><p><label class="pmsrp-check"><input type="radio" name="review_form" value="wordpress"' . checked((($settings['review_form'] ?? 'pms') === 'wordpress' ? 'wordpress' : 'pms'), 'wordpress', false) . '> ' . esc_html__('WordPress comment form with stars: works with social login plugins (Google, Facebook) and shows ordinary comments next to reviews.', 'pms-pretty-recipes') . '</label></p></fieldset><p><label class="pmsrp-check"><input type="checkbox" name="theme_extras" value="1"' . checked(!empty($settings['theme_extras']), true, false) . '> ' . esc_html__('Also show the theme’s comment section and previous/next links under recipes (reviews and more recipes are already in the card).', 'pms-pretty-recipes') . '</label></p><p><label class="pmsrp-check"><input type="checkbox" name="archive_list" value="1"' . checked(!empty($settings['archive_list']), true, false) . '> ' . esc_html__('Show the recipe archive and category pages as a grid of recipe cards.', 'pms-pretty-recipes') . '</label></p>';
        echo '<p><label class="pmsrp-check"><input type="checkbox" name="jump" value="1"' . checked(!empty($settings['jump']), true, false) . '> ' . esc_html__('Show a “Jump to recipe” link above the introduction.', 'pms-pretty-recipes') . '</label></p><p><label class="pmsrp-check"><input type="checkbox" name="pinterest" value="1"' . checked(!empty($settings['pinterest']), true, false) . '> ' . esc_html__('Show a “Save to Pinterest” button on recipe cards (a plain link: nothing is loaded from Pinterest until it is clicked).', 'pms-pretty-recipes') . '</label></p>';
        $pages = wp_dropdown_pages(array('name' => 'archive_page', 'id' => 'pmsrp-archive-page', 'echo' => 0, 'selected' => (int) $settings['archive_page'], 'show_option_none' => esc_html__('Automatic recipe list', 'pms-pretty-recipes'), 'option_none_value' => '0'));
        echo '<p><label for="pmsrp-archive-page"><strong>' . esc_html__('Page with all recipes', 'pms-pretty-recipes') . '</strong></label><br>' . $pages . '<br><span class="description">' . esc_html__('Choose your own page to show recipes on it instead: put the Recipes block or [pms_recipes] on that page. The recipe address then leads to it.', 'pms-pretty-recipes') . '</span></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_pages() escapes its output.
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Removing the plugin', 'pms-pretty-recipes') . '</h3><p><label class="pmsrp-check"><input type="checkbox" name="delete_on_uninstall" value="1"' . checked(!empty($settings['delete_on_uninstall']), true, false) . '> ' . esc_html__('Delete the plugin settings when the plugin is deleted. Recipes and the ingredient library are always kept.', 'pms-pretty-recipes') . '</label></p></section>';
        submit_button(__('Save settings', 'pms-pretty-recipes'));
        echo '</form>';
    }

    /** Card design in the free edition: accent colour and the “Powered by PMS” link. */
    private static function design(): void {
        $settings = Plugin::settings();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pmsrp_settings');
        echo '<input type="hidden" name="action" value="pmsrp_settings"><input type="hidden" name="section" value="design">';
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Appearance', 'pms-pretty-recipes') . '</h3>';
        $accent = sanitize_hex_color((string) $settings['accent']) ?: Plugin::ACCENT;
        echo '<div class="pmsrp-swatch-row"><label class="pmsrp-swatch" for="pmsrp-accent"><span class="pmsrp-swatch__dot"><input id="pmsrp-accent" name="accent" type="color" value="' . esc_attr($accent) . '"></span><span class="pmsrp-swatch__text"><strong>' . esc_html__('Accent colour of the recipe card', 'pms-pretty-recipes') . '</strong><code data-pmsrp-hex>' . esc_html(strtoupper($accent)) . '</code></span></label></div>';
        if (!Plugin::credit_optional()) {
            echo '<p class="description">' . esc_html__('The free version shows a small “Powered by PMS” link under each recipe card. PMS Pretty Recipes Pro can hide it.', 'pms-pretty-recipes') . '</p>';
        } else {
            echo '<p><label class="pmsrp-check"><input type="checkbox" name="credit" value="1"' . checked(Plugin::credit(), true, false) . '> ' . esc_html__('Show a small “Powered by PMS” link under each recipe card.', 'pms-pretty-recipes') . '</label></p>';
        }
        echo '</section>';
        echo '<p class="pmsrp-buttons"><button type="submit" class="button button-primary">' . esc_html__('Save design', 'pms-pretty-recipes') . '</button></p></form>';
    }

    public static function save(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_settings');
        $settings = Plugin::settings();
        if (isset($_POST['section']) && sanitize_key(wp_unslash($_POST['section'])) === 'design') {
            $accent = isset($_POST['accent']) && is_string($_POST['accent']) ? sanitize_hex_color(wp_unslash($_POST['accent'])) : '';
            if ($accent) $settings['accent'] = $accent;
            if (Plugin::credit_optional()) $settings['credit'] = !empty($_POST['credit']);
            update_option(Plugin::OPTION, $settings, false);
            wp_safe_redirect(add_query_arg('saved', '1', self::url('design')));
            exit;
        }
        $slug = isset($_POST['slug']) && is_string($_POST['slug']) ? sanitize_title(wp_unslash($_POST['slug'])) : '';
        $old = Content::slug();
        if (!empty($_POST['slug_language']) || $slug === Content::default_slug()) {
            // Back to the address that follows the site language.
            $settings['slug'] = '';
            $settings['slug_custom'] = false;
        } elseif ($slug !== '' && strlen($slug) <= 60) {
            $settings['slug'] = $slug;
            $settings['slug_custom'] = true;
        }
        $settings['in_feed'] = !empty($_POST['in_feed']);
        $settings['theme_extras'] = !empty($_POST['theme_extras']);
        $settings['archive_list'] = !empty($_POST['archive_list']);
        $settings['jump'] = !empty($_POST['jump']);
        $settings['pinterest'] = !empty($_POST['pinterest']);
        $page = isset($_POST['archive_page']) ? absint(wp_unslash($_POST['archive_page'])) : 0;
        $settings['archive_page'] = $page && get_post_type($page) === 'page' && get_post_status($page) === 'publish' ? $page : 0;
        $settings['ratings'] = !empty($_POST['ratings']);
        $settings['review_form'] = isset($_POST['review_form']) && sanitize_key(wp_unslash($_POST['review_form'])) === 'wordpress' ? 'wordpress' : 'pms';
        $settings['delete_on_uninstall'] = !empty($_POST['delete_on_uninstall']);
        update_option(Plugin::OPTION, $settings, false);
        if ($old !== Content::slug()) update_option('pmsrp_flush_rewrite', 1, false);
        wp_safe_redirect(add_query_arg('saved', '1', self::url('settings')));
        exit;
    }
}
