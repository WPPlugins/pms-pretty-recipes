<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Recipe card panel under the block editor. Title, introduction, featured image and author stay native. */
final class Editor {
    const NONCE = 'pmsrp_save_recipe';
    const FIELD = 'pmsrp_recipe';

    public static function boot(): void {
        add_action('add_meta_boxes_' . Content::TYPE, array(__CLASS__, 'box'));
        add_action('save_post_' . Content::TYPE, array(__CLASS__, 'save'), 25);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'assets'));
        add_action('admin_notices', array(__CLASS__, 'show_notice'));
        add_action('load-post.php', array(__CLASS__, 'open_card_area'));
        add_action('load-post-new.php', array(__CLASS__, 'open_card_area'));
    }

    /**
     * The block editor keeps the meta box area collapsed until the user opens it once. On a recipe, open it for users
     * who never chose, so the card is visible. An explicit choice (open or closed) is never changed.
     */
    public static function open_card_area(): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $user = get_current_user_id();
        if (!$user || !$screen || $screen->post_type !== Content::TYPE) return;
        global $wpdb;
        $key = $wpdb->get_blog_prefix() . 'persisted_preferences';
        $preferences = get_user_meta($user, $key, true);
        $preferences = is_array($preferences) ? $preferences : array();
        if (isset($preferences['core/edit-post']) && !is_array($preferences['core/edit-post'])) return;
        if (array_key_exists('metaBoxesMainIsOpen', $preferences['core/edit-post'] ?? array())) return;
        $preferences['core/edit-post']['metaBoxesMainIsOpen'] = true;
        // Newer than the browser copy, so the editor takes this value.
        $preferences['_modified'] = gmdate('Y-m-d\\TH:i:s.000\\Z');
        update_user_meta($user, $key, $preferences);
    }

    public static function box(): void {
        add_meta_box('pmsrp-recipe-card', __('Recipe card', 'pms-pretty-recipes'), array(__CLASS__, 'render'), Content::TYPE, 'normal', 'high');
    }

    public static function assets(): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== Content::TYPE || $screen->base !== 'post') return;
        wp_enqueue_media();
        wp_enqueue_style('pmsrp-editor', plugins_url('assets/editor.css', PLUGIN_FILE), array(), asset_version('assets/editor.css'));
        wp_enqueue_script('pmsrp-editor', plugins_url('assets/editor.js', PLUGIN_FILE), array('wp-i18n', 'wp-data', 'wp-preferences'), asset_version('assets/editor.js'), true);
        wp_set_script_translations('pmsrp-editor', 'pms-pretty-recipes', dirname(PLUGIN_FILE) . '/languages');
        wp_localize_script('pmsrp-editor', 'PMSRPEditor', array(
            'endpoint' => esc_url_raw(rest_url(Rest::NS . '/ingredients')),
            'nonce' => wp_create_nonce('wp_rest'),
            'post' => (int) get_the_ID(),
            'canCreate' => current_user_can('manage_categories'),
        ));
    }

    public static function notice(string $message): void {
        set_transient('pmsrp_notice_' . get_current_user_id(), $message, 300);
    }

    public static function show_notice(): void {
        $key = 'pmsrp_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_string($notice) || $notice === '') return;
        delete_transient($key);
        echo '<div class="notice notice-error"><p>' . esc_html($notice) . '</p></div>';
    }

    private static function id(string $name): string {
        return 'pmsrp-' . trim((string) preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name), '-');
    }

    /**
     * One labelled control. Options: sr (label only for screen readers), placeholder, rows, help, list (datalist id).
     */
    private static function field(string $name, string $label, $value = '', string $type = 'text', int $limit = 200, string $class = '', array $o = array()): void {
        $id = self::id($name);
        $ph = isset($o['placeholder']) ? (string) $o['placeholder'] : '';
        echo '<div class="pmsrp-field' . ($class !== '' ? ' ' . esc_attr($class) : '') . '"><label for="' . esc_attr($id) . '"' . (!empty($o['sr']) ? ' class="screen-reader-text"' : '') . '>' . esc_html($label) . '</label>';
        if ($type === 'textarea') {
            echo '<textarea id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" rows="' . (int) ($o['rows'] ?? 3) . '" maxlength="' . esc_attr((string) $limit) . '"' . ($ph !== '' ? ' placeholder="' . esc_attr($ph) . '"' : '') . '>' . esc_textarea((string) $value) . '</textarea>';
        } elseif ($type === 'number') {
            echo '<input type="number" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '" min="0" step="any" inputmode="decimal"' . ($ph !== '' ? ' placeholder="' . esc_attr($ph) . '"' : '') . '>';
        } else {
            echo '<input type="text" id="' . esc_attr($id) . '" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '" maxlength="' . esc_attr((string) $limit) . '"' . ($ph !== '' ? ' placeholder="' . esc_attr($ph) . '"' : '') . (isset($o['list']) ? ' list="' . esc_attr($o['list']) . '"' : '') . '>';
        }
        if (!empty($o['help'])) echo '<span class="description">' . esc_html($o['help']) . '</span>';
        echo '</div>';
    }

    private static function remove_button(string $label): string {
        return '<button type="button" class="pmsrp-icon-button pmsrp-remove" data-pmsrp-remove aria-label="' . esc_attr($label) . '" title="' . esc_attr($label) . '"><span aria-hidden="true">×</span></button>';
    }

    private static function number_text($value): string {
        if ($value === null || $value === '') return '';
        $float = (float) $value;
        return floor($float) === $float ? (string) (int) $float : rtrim(rtrim(sprintf('%.4F', $float), '0'), '.');
    }

    /** One ingredient on a single line; rarely used options fold away. */
    private static function ingredient(string $prefix, array $row, array $names): void {
        echo '<div class="pmsrp-row pmsrp-ingredient" data-pmsrp-row="ingredient" role="group" aria-label="' . esc_attr__('Ingredient', 'pms-pretty-recipes') . '">';
        echo '<input type="hidden" name="' . esc_attr($prefix . '[id]') . '" value="' . esc_attr((string) ($row['id'] ?? wp_generate_uuid4())) . '">';
        echo '<div class="pmsrp-line pmsrp-line--ingredient">';
        self::field($prefix . '[amount]', __('Amount', 'pms-pretty-recipes'), $row['amount'] ?? '', 'text', 64, '', array('sr' => true, 'placeholder' => __('Amount', 'pms-pretty-recipes')));
        self::field($prefix . '[unit]', __('Unit', 'pms-pretty-recipes'), $row['unit'] ?? '', 'text', 60, '', array('sr' => true, 'placeholder' => __('Unit', 'pms-pretty-recipes')));
        self::field($prefix . '[name]', __('Name in this recipe', 'pms-pretty-recipes'), $row['name'] ?? '', 'text', 200, '', array('sr' => true, 'placeholder' => __('Name in this recipe', 'pms-pretty-recipes')));
        self::field($prefix . '[notes]', __('Preparation / note', 'pms-pretty-recipes'), $row['notes'] ?? '', 'text', 600, '', array('sr' => true, 'placeholder' => __('Preparation / note', 'pms-pretty-recipes')));
        echo '<div class="pmsrp-field pmsrp-field--library"><label class="screen-reader-text" for="' . esc_attr(self::id($prefix . '[ingredient_ids]')) . '">' . esc_html__('Library ingredient', 'pms-pretty-recipes') . '</label>';
        echo '<select multiple size="3" id="' . esc_attr(self::id($prefix . '[ingredient_ids]')) . '" data-pmsrp-picker name="' . esc_attr($prefix . '[ingredient_ids][]') . '">';
        foreach ($row['ingredient_ids'] ?? array() as $id) {
            if (isset($names[$id])) echo '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html($names[$id]) . '</option>';
        }
        echo '</select></div>';
        echo self::remove_button(__('Remove ingredient', 'pms-pretty-recipes')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in remove_button().
        echo '</div><div class="pmsrp-subline">';
        echo '<label class="pmsrp-check"><input type="hidden" name="' . esc_attr($prefix . '[optional]') . '" value="0"><input type="checkbox" name="' . esc_attr($prefix . '[optional]') . '" value="1"' . checked(!empty($row['optional']), true, false) . '> ' . esc_html__('Optional (left out of nutrition estimates)', 'pms-pretty-recipes') . '</label>';
        $advanced = (($row['operator'] ?? 'all') !== 'all') || !empty($row['grams']) || !empty($row['food_query']);
        echo '<details class="pmsrp-advanced"' . ($advanced ? ' open' : '') . '><summary>' . esc_html__('More options', 'pms-pretty-recipes') . '</summary><div class="pmsrp-grid">';
        $op = self::id($prefix . '[operator]');
        echo '<div class="pmsrp-field"><label for="' . esc_attr($op) . '">' . esc_html__('With several library ingredients', 'pms-pretty-recipes') . '</label><select id="' . esc_attr($op) . '" name="' . esc_attr($prefix . '[operator]') . '"><option value="all"' . selected($row['operator'] ?? 'all', 'all', false) . '>' . esc_html__('All of them', 'pms-pretty-recipes') . '</option><option value="any"' . selected($row['operator'] ?? 'all', 'any', false) . '>' . esc_html__('Alternatives (one of them)', 'pms-pretty-recipes') . '</option></select></div>';
        self::field($prefix . '[grams]', __('Edible weight in grams (optional)', 'pms-pretty-recipes'), self::number_text($row['grams'] ?? null), 'number');
        self::field($prefix . '[food_query]', __('Product name for nutrition (optional)', 'pms-pretty-recipes'), $row['food_query'] ?? '', 'text', 200);
        echo '</div></details></div></div>';
    }

    private static function group(string $index, array $group, array $names): void {
        $prefix = self::FIELD . '[groups][' . $index . ']';
        echo '<div class="pmsrp-card pmsrp-group" data-pmsrp-row="group" data-pmsrp-group="' . esc_attr($index) . '" role="group" aria-label="' . esc_attr__('Ingredient group', 'pms-pretty-recipes') . '">';
        echo '<div class="pmsrp-group__head">';
        self::field($prefix . '[title]', __('Group title (optional)', 'pms-pretty-recipes'), $group['title'] ?? '', 'text', 150, 'pmsrp-field--title', array('sr' => true, 'placeholder' => __('Group title (optional)', 'pms-pretty-recipes')));
        echo self::remove_button(__('Remove group', 'pms-pretty-recipes')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in remove_button().
        echo '</div><div class="pmsrp-columns" aria-hidden="true"><span>' . esc_html__('Amount', 'pms-pretty-recipes') . '</span><span>' . esc_html__('Unit', 'pms-pretty-recipes') . '</span><span>' . esc_html__('Name in this recipe', 'pms-pretty-recipes') . '</span><span>' . esc_html__('Preparation / note', 'pms-pretty-recipes') . '</span><span>' . esc_html__('Library ingredient', 'pms-pretty-recipes') . '</span><span></span></div>';
        echo '<div data-pmsrp-items>';
        foreach ($group['items'] ?? array() as $n => $row) self::ingredient($prefix . '[items][' . $n . ']', $row, $names);
        echo '</div><p class="pmsrp-actions"><button type="button" class="button pmsrp-add" data-pmsrp-add="ingredient">' . esc_html__('Add ingredient', 'pms-pretty-recipes') . '</button></p></div>';
    }

    private static function step(string $index, array $s): void {
        $prefix = self::FIELD . '[steps][' . $index . ']';
        $image = (int) ($s['image'] ?? 0);
        echo '<div class="pmsrp-row pmsrp-step" data-pmsrp-row="step" role="group" aria-label="' . esc_attr__('Step', 'pms-pretty-recipes') . '">';
        echo '<input type="hidden" name="' . esc_attr($prefix . '[id]') . '" value="' . esc_attr((string) ($s['id'] ?? wp_generate_uuid4())) . '">';
        echo '<div class="pmsrp-line pmsrp-line--step"><span class="pmsrp-step__number" aria-hidden="true"></span>';
        self::field($prefix . '[text]', __('Instructions', 'pms-pretty-recipes'), $s['text'] ?? '', 'textarea', 8000, '', array('sr' => true, 'rows' => 2, 'placeholder' => __('Instructions', 'pms-pretty-recipes')));
        echo self::remove_button(__('Remove step', 'pms-pretty-recipes')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in remove_button().
        echo '</div><div class="pmsrp-subline">';
        self::field($prefix . '[group]', __('Section (optional)', 'pms-pretty-recipes'), $s['group'] ?? '', 'text', 150, 'pmsrp-field--section', array('sr' => true, 'placeholder' => __('Section (optional)', 'pms-pretty-recipes')));
        $timer = (int) ($s['timer'] ?? 0);
        echo '<span class="pmsrp-inline-label">' . esc_html__('Timer', 'pms-pretty-recipes') . '</span><span class="pmsrp-timer" data-pmsrp-timer><input type="hidden" name="' . esc_attr($prefix . '[timer]') . '" value="' . esc_attr((string) $timer) . '">';
        echo '<input type="number" min="0" max="168" step="1" value="' . esc_attr((string) intdiv($timer, 3600)) . '" aria-label="' . esc_attr__('Hours', 'pms-pretty-recipes') . '" data-unit="3600"> ' . esc_html__('h', 'pms-pretty-recipes');
        echo ' <input type="number" min="0" max="59" step="1" value="' . esc_attr((string) intdiv($timer % 3600, 60)) . '" aria-label="' . esc_attr__('Minutes', 'pms-pretty-recipes') . '" data-unit="60"> ' . esc_html__('min', 'pms-pretty-recipes');
        echo ' <input type="number" min="0" max="59" step="1" value="' . esc_attr((string) ($timer % 60)) . '" aria-label="' . esc_attr__('Seconds', 'pms-pretty-recipes') . '" data-unit="1"> ' . esc_html__('s', 'pms-pretty-recipes') . '</span>';
        echo '<span class="pmsrp-image" data-pmsrp-image><input type="hidden" name="' . esc_attr($prefix . '[image]') . '" value="' . esc_attr((string) $image) . '">';
        echo '<span data-pmsrp-image-preview>' . ($image ? wp_get_attachment_image($image, 'thumbnail') : '') . '</span>';
        echo '<button type="button" class="button button-small" data-pmsrp-image-choose>' . esc_html__('Choose image', 'pms-pretty-recipes') . '</button> <button type="button" class="button-link" data-pmsrp-image-clear>' . esc_html__('Remove image', 'pms-pretty-recipes') . '</button></span>';
        $advanced = !empty($s['title']) || !empty($s['tip']) || !empty($s['html']);
        echo '<details class="pmsrp-advanced"' . ($advanced ? ' open' : '') . '><summary>' . esc_html__('More options', 'pms-pretty-recipes') . '</summary><div class="pmsrp-grid">';
        self::field($prefix . '[title]', __('Step title (optional)', 'pms-pretty-recipes'), $s['title'] ?? '', 'text', 200);
        self::field($prefix . '[tip]', __('Tip (optional)', 'pms-pretty-recipes'), $s['tip'] ?? '', 'text', 500, 'pmsrp-wide');
        self::field($prefix . '[html]', __('Formatted instructions (optional HTML)', 'pms-pretty-recipes'), $s['html'] ?? '', 'textarea', 16000, 'pmsrp-wide', array('help' => __('Shown instead of the plain instructions. Links and emphasis are allowed.', 'pms-pretty-recipes')));
        echo '</div></details></div></div>';
    }

    private static function pair(string $kind, string $index, array $r): void {
        $prefix = self::FIELD . '[' . $kind . '][' . $index . ']';
        echo '<div class="pmsrp-row pmsrp-pair pmsrp-pair--' . esc_attr($kind) . '" data-pmsrp-row="' . esc_attr($kind) . '" role="group" aria-label="' . esc_attr($kind === 'faq' ? __('Question', 'pms-pretty-recipes') : __('Nutrient', 'pms-pretty-recipes')) . '"><div class="pmsrp-line pmsrp-line--' . esc_attr($kind) . '">';
        if ($kind === 'faq') {
            echo '<div class="pmsrp-stack">';
            self::field($prefix . '[q]', __('Question', 'pms-pretty-recipes'), $r['q'] ?? '', 'text', 300, '', array('sr' => true, 'placeholder' => __('Question', 'pms-pretty-recipes')));
            self::field($prefix . '[a]', __('Answer', 'pms-pretty-recipes'), $r['a'] ?? '', 'textarea', 3000, '', array('sr' => true, 'rows' => 2, 'placeholder' => __('Answer', 'pms-pretty-recipes')));
            echo '</div>';
        } else {
            self::field($prefix . '[label]', __('Nutrient (e.g. Calories)', 'pms-pretty-recipes'), $r['label'] ?? '', 'text', 80, '', array('sr' => true, 'placeholder' => __('Nutrient (e.g. Calories)', 'pms-pretty-recipes')));
            self::field($prefix . '[value]', __('Value with unit (e.g. 320 kcal)', 'pms-pretty-recipes'), $r['value'] ?? '', 'text', 80, '', array('sr' => true, 'placeholder' => __('Value with unit (e.g. 320 kcal)', 'pms-pretty-recipes')));
        }
        echo self::remove_button(__('Remove', 'pms-pretty-recipes')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in remove_button().
        echo '</div></div>';
    }

    /** Section wrapper: core sections are always open, optional ones fold away while empty. */
    private static function section_open(string $title, bool $foldable, bool $open, string $extra = ''): void {
        if ($foldable) echo '<details class="pmsrp-section pmsrp-section--fold"' . ($open ? ' open' : '') . '><summary><h3>' . esc_html($title) . '</h3>' . $extra . '</summary><div class="pmsrp-section__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $extra is escaped by callers.
        else echo '<section class="pmsrp-section"><h3>' . esc_html($title) . '</h3><div class="pmsrp-section__body">';
    }

    private static function section_close(bool $foldable): void {
        echo $foldable ? '</div></details>' : '</div></section>';
    }

    public static function render(\WP_Post $post): void {
        $v = Model::get((int) $post->ID);
        $names = array();
        $ids = Model::ingredient_ids($v);
        if ($ids) {
            $terms = get_terms(array('taxonomy' => Ingredients::TAXONOMY, 'hide_empty' => false, 'include' => $ids, 'number' => count($ids)));
            if (!is_wp_error($terms)) foreach ($terms as $t) $names[(int) $t->term_id] = $t->name;
        }
        wp_nonce_field(self::NONCE, 'pmsrp_recipe_nonce');
        echo '<div class="pmsrp-editor">';
        echo '<p class="pmsrp-intro">' . esc_html__('The introduction and the main photo stay in the editor above. Kitchen time is preparation plus cooking; resting and chilling are shown separately.', 'pms-pretty-recipes');
        if (current_user_can('manage_categories')) echo ' <a href="' . esc_url(admin_url('edit-tags.php?taxonomy=' . Ingredients::TAXONOMY . '&post_type=' . Content::TYPE)) . '">' . esc_html__('Open the ingredient library', 'pms-pretty-recipes') . '</a>';
        echo '</p>';

        self::section_open(__('Details', 'pms-pretty-recipes'), false, true);
        echo '<div class="pmsrp-grid pmsrp-grid--details">';
        self::field(self::FIELD . '[servings]', __('Servings', 'pms-pretty-recipes'), self::number_text($v['servings']), 'number');
        self::field(self::FIELD . '[servings_unit]', __('Servings unit', 'pms-pretty-recipes'), $v['servings_unit'], 'text', 80, '', array('placeholder' => __('e.g. portions', 'pms-pretty-recipes')));
        self::field(self::FIELD . '[prep]', __('Preparation (minutes)', 'pms-pretty-recipes'), self::number_text($v['prep']), 'number');
        self::field(self::FIELD . '[cook]', __('Cooking (minutes)', 'pms-pretty-recipes'), self::number_text($v['cook']), 'number');
        self::field(self::FIELD . '[rest]', __('Resting / chilling (minutes)', 'pms-pretty-recipes'), self::number_text($v['rest']), 'number');
        self::field(self::FIELD . '[difficulty]', __('Difficulty', 'pms-pretty-recipes'), $v['difficulty'], 'text', 80, '', array('list' => 'pmsrp-difficulty-list'));
        echo '<datalist id="pmsrp-difficulty-list"><option value="' . esc_attr__('Easy', 'pms-pretty-recipes') . '"><option value="' . esc_attr__('Medium', 'pms-pretty-recipes') . '"><option value="' . esc_attr__('Hard', 'pms-pretty-recipes') . '"></datalist>';
        echo '<div class="pmsrp-field"><label for="pmsrp-unit-system">' . esc_html__('Units used in this recipe', 'pms-pretty-recipes') . '</label><select id="pmsrp-unit-system" name="' . esc_attr(self::FIELD) . '[unit_system]">';
        foreach (array('unspecified' => __('As written', 'pms-pretty-recipes'), 'metric' => __('Metric', 'pms-pretty-recipes'), 'us' => __('US cups and spoons', 'pms-pretty-recipes')) as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($v['unit_system'], $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></div></div>';
        echo '<input type="hidden" name="' . esc_attr(self::FIELD) . '[total]" value="0">';
        self::field(self::FIELD . '[summary]', __('Short summary', 'pms-pretty-recipes'), $v['summary'], 'textarea', 3000, 'pmsrp-wide', array('rows' => 2));
        self::field(self::FIELD . '[video]', __('Video', 'pms-pretty-recipes'), $v['video'], 'text', 500, 'pmsrp-wide', array('placeholder' => 'https://www.youtube.com/watch?v=…', 'help' => __('YouTube or Vimeo address, or a video file from the media library. The player loads only after a click.', 'pms-pretty-recipes')));
        self::section_close(false);

        self::section_open(__('Ingredients', 'pms-pretty-recipes'), false, true);
        echo '<div data-pmsrp-list="group">';
        foreach ($v['groups'] as $n => $g) self::group((string) $n, $g, $names);
        echo '</div><p class="pmsrp-actions"><button type="button" class="button pmsrp-add" data-pmsrp-add="group">' . esc_html__('Add ingredient group', 'pms-pretty-recipes') . '</button></p>';
        self::section_close(false);

        self::section_open(__('Method', 'pms-pretty-recipes'), false, true);
        echo '<div class="pmsrp-steps" data-pmsrp-list="step">';
        foreach ($v['steps'] as $n => $s) self::step((string) $n, $s);
        echo '</div><p class="pmsrp-actions"><button type="button" class="button pmsrp-add" data-pmsrp-add="step">' . esc_html__('Add step', 'pms-pretty-recipes') . '</button></p>';
        self::section_close(false);

        self::section_open(__('More information', 'pms-pretty-recipes'), true, $v['notes'] !== '' || $v['equipment']);
        echo '<div class="pmsrp-grid pmsrp-grid--two">';
        self::field(self::FIELD . '[notes]', __('Notes (HTML allowed)', 'pms-pretty-recipes'), $v['notes'], 'textarea', 20000, '', array('rows' => 4));
        self::field(self::FIELD . '[equipment]', __('Equipment (one per line)', 'pms-pretty-recipes'), implode("\n", $v['equipment']), 'textarea', 20000, '', array('rows' => 4));
        echo '</div>';
        self::section_close(true);

        self::section_open(__('Nutrition', 'pms-pretty-recipes'), true, (bool) $v['nutrition'] || $v['nutrition_mode'] !== 'manual' || $v['nutrition_basis'] !== 'unspecified');
        echo '<div class="pmsrp-grid pmsrp-grid--two">';
        echo '<div class="pmsrp-field"><label for="pmsrp-nutrition-basis">' . esc_html__('Values refer to', 'pms-pretty-recipes') . '</label><select id="pmsrp-nutrition-basis" name="' . esc_attr(self::FIELD) . '[nutrition_basis]">';
        foreach (array('unspecified' => __('Not specified', 'pms-pretty-recipes'), 'serving' => __('One serving', 'pms-pretty-recipes'), 'recipe' => __('The whole recipe', 'pms-pretty-recipes')) as $key => $label) {
            echo '<option value="' . esc_attr($key) . '"' . selected($v['nutrition_basis'], $key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></div>';
        self::field(self::FIELD . '[nutrition_reference]', __('Serving size (optional, e.g. 250 g)', 'pms-pretty-recipes'), $v['nutrition_reference'], 'text', 120);
        echo '</div>';
        if (has_action('pmsrp_editor_nutrition')) {
            /** Add-ons render their nutrition mode control here, including the nutrition_mode field. */
            do_action('pmsrp_editor_nutrition', $post, $v);
        } else {
            echo '<input type="hidden" name="' . esc_attr(self::FIELD) . '[nutrition_mode]" value="' . esc_attr($v['nutrition_mode']) . '">';
        }
        echo '<div class="pmsrp-pairs" data-pmsrp-list="nutrition">';
        foreach ($v['nutrition'] as $n => $r) self::pair('nutrition', (string) $n, $r);
        echo '</div><p class="pmsrp-actions"><button type="button" class="button pmsrp-add" data-pmsrp-add="nutrition">' . esc_html__('Add nutrient', 'pms-pretty-recipes') . '</button></p>';
        self::section_close(true);

        self::section_open(__('Questions and answers', 'pms-pretty-recipes'), true, (bool) $v['faq']);
        echo '<div class="pmsrp-pairs" data-pmsrp-list="faq">';
        foreach ($v['faq'] as $n => $r) self::pair('faq', (string) $n, $r);
        echo '</div><p class="pmsrp-actions"><button type="button" class="button pmsrp-add" data-pmsrp-add="faq">' . esc_html__('Add question', 'pms-pretty-recipes') . '</button></p>';
        self::section_close(true);

        echo '<template data-pmsrp-template="group">';
        self::group('__GROUP__', array(), array());
        echo '</template><template data-pmsrp-template="ingredient">';
        self::ingredient(self::FIELD . '[groups][__GROUP__][items][__ITEM__]', array(), array());
        echo '</template><template data-pmsrp-template="step">';
        self::step('__ITEM__', array());
        echo '</template>';
        foreach (array('nutrition', 'faq') as $kind) {
            echo '<template data-pmsrp-template="' . esc_attr($kind) . '">';
            self::pair($kind, '__ITEM__', array());
            echo '</template>';
        }
        // Without this marker (cut off by max_input_vars) the whole card is refused instead of saved partially.
        echo '<input type="hidden" name="pmsrp_recipe_complete" value="1"></div>';
    }

    public static function save(int $id): void {
        if (wp_is_post_revision($id) || wp_is_post_autosave($id) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) return;
        if (get_post_type($id) !== Content::TYPE || !current_user_can('edit_post', $id)) return;
        $nonce = isset($_POST['pmsrp_recipe_nonce']) && is_string($_POST['pmsrp_recipe_nonce']) ? sanitize_text_field(wp_unslash($_POST['pmsrp_recipe_nonce'])) : '';
        if (!wp_verify_nonce($nonce, self::NONCE) || !isset($_POST[self::FIELD]) || !is_array($_POST[self::FIELD])) return;
        if (!isset($_POST['pmsrp_recipe_complete']) || sanitize_text_field(wp_unslash($_POST['pmsrp_recipe_complete'])) !== '1') {
            self::notice(__('The recipe card was not saved because the form arrived incomplete. The server may limit the number of fields (max_input_vars).', 'pms-pretty-recipes'));
            return;
        }
        $classification = null;
        if (isset($_POST['pmsrp_classification'])) {
            $classification = Classification::validate(wp_unslash($_POST['pmsrp_classification'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- strict validation of term IDs.
            if (is_wp_error($classification)) {
                /* translators: %s: reason */
                self::notice(sprintf(__('The recipe card was not saved: %s', 'pms-pretty-recipes'), $classification->get_error_message()));
                return;
            }
        }
        $v = wp_unslash($_POST[self::FIELD]); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Model::validate() validates and sanitises every field.
        if (!is_string($v['equipment'] ?? null) || strlen($v['equipment']) > 20000) {
            $v = new \WP_Error('pmsrp_equipment', __('Invalid equipment list.', 'pms-pretty-recipes'));
        } else {
            $v['equipment'] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $v['equipment']))));
            foreach (array('groups', 'steps', 'nutrition', 'faq') as $list) if (!isset($v[$list])) $v[$list] = array();
            foreach ($v['groups'] as $g => $group) if (is_array($group) && !isset($group['items'])) $v['groups'][$g]['items'] = array();
            $v = Model::validate($v);
        }
        if (is_wp_error($v)) {
            /* translators: %s: reason */
            self::notice(sprintf(__('The recipe card was not saved: %s', 'pms-pretty-recipes'), $v->get_error_message()));
            return;
        }
        if (!Model::save($id, $v)) {
            self::notice(__('The recipe card could not be saved. Please try again.', 'pms-pretty-recipes'));
            return;
        }
        if ($classification !== null && !Classification::save($id, $classification)) self::notice(__('The recipe classification could not be saved. Please try again.', 'pms-pretty-recipes'));
    }
}
