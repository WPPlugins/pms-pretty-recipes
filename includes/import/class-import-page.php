<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Copies a recipe from any page of this site that publishes schema.org Recipe data (most recipe plugins do).
 * Only addresses of this site are read. A new draft recipe is created; the original page is not changed.
 */
final class Import_Page {
    const COPIED = '_pmsrp_copied_from';
    const MAX_BYTES = 3145728;

    /** schema.org nutrition properties → nutrient keys. */
    const NUTRITION = array('calories' => 'calories', 'carbohydrateContent' => 'carbohydrates', 'proteinContent' => 'protein', 'fatContent' => 'fat', 'saturatedFatContent' => 'saturated_fat', 'sugarContent' => 'sugar', 'fiberContent' => 'fiber', 'sodiumContent' => 'sodium', 'cholesterolContent' => 'cholesterol');

    public static function boot(): void {
        add_action('admin_post_pmsrp_import_page', array(__CLASS__, 'handle'));
    }

    /** Address of this site, or an empty string. */
    public static function local_url($url): string {
        if (!is_string($url)) return '';
        $url = esc_url_raw(trim($url), array('http', 'https'));
        if ($url === '' || strlen($url) > 2000) return '';
        $host = wp_parse_url($url, PHP_URL_HOST);
        return $host && strtolower((string) $host) === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)) ? $url : '';
    }

    /** Recipe objects from the JSON-LD scripts of a page (also inside @graph and lists). */
    public static function recipes(string $html): array {
        $found = array();
        if (!preg_match_all('/<script\b[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $html, $m)) return $found;
        foreach (array_slice($m[1], 0, 30) as $json) {
            $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true, 32);
            if (!is_array($data)) $data = json_decode(trim($json), true, 32);
            if (!is_array($data)) continue;
            $stack = array($data);
            $seen = 0;
            while ($stack && ++$seen < 2000) {
                $node = array_pop($stack);
                if (!is_array($node)) continue;
                $type = $node['@type'] ?? '';
                if ($type === 'Recipe' || (is_array($type) && in_array('Recipe', $type, true))) { $found[] = $node; continue; }
                foreach ($node as $child) if (is_array($child)) $stack[] = $child;
            }
        }
        return $found;
    }

    private static function first($v) {
        while (is_array($v) && isset($v[0])) $v = $v[0];
        return $v;
    }

    private static function text($v): string {
        $v = self::first($v);
        if (is_array($v)) $v = $v['text'] ?? ($v['name'] ?? '');
        return is_scalar($v) ? Import_Source::plain((string) $v) : '';
    }

    /** Attachment ID for an image address of this site's media library. */
    private static function attachment($image): int {
        $image = self::first($image);
        if (is_array($image)) $image = $image['url'] ?? ($image['contentUrl'] ?? '');
        if (!is_string($image) || self::local_url($image) === '') return 0;
        $id = attachment_url_to_postid($image);
        if (!$id) $id = attachment_url_to_postid((string) preg_replace('/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $image));
        if (!$id) $id = attachment_url_to_postid((string) preg_replace('/-scaled(?=\.[a-z0-9]+$)/i', '', $image));
        return Import_Source::image($id);
    }

    private static function names($v): array {
        if (is_string($v)) return Import_Source::names($v);
        $out = array();
        foreach (is_array($v) ? array_slice($v, 0, 20) : array() as $item) if (is_string($item)) $out = array_merge($out, Import_Source::names($item));
        return array_values(array_unique($out));
    }

    /** Neutral recipe (see Import_Source) from a schema.org Recipe object. */
    public static function neutral(array $node): array {
        list($servings, $unit) = Import_Source::servings($node['recipeYield'] ?? '');
        $prep = Import_Source::duration(self::first($node['prepTime'] ?? ''));
        $cook = Import_Source::duration(self::first($node['cookTime'] ?? ''));
        $total = Import_Source::duration(self::first($node['totalTime'] ?? ''));
        $items = array();
        foreach (is_array($node['recipeIngredient'] ?? null) ? array_slice($node['recipeIngredient'], 0, Model::MAX_ITEMS + 1) : (is_string($node['recipeIngredient'] ?? null) ? array($node['recipeIngredient']) : array()) as $line) {
            if (is_string($line) && trim($line) !== '') $items[] = array('group' => '', 'text' => $line, 'html' => '');
        }
        $steps = array();
        $walk = static function ($list, string $group) use (&$walk, &$steps): void {
            if (is_string($list)) {
                foreach (Import_Source::html_items($list) as $item) $steps[] = array('group' => $group ?: $item['group'], 'title' => '', 'text' => $item['text'], 'html' => '', 'image' => 0);
                return;
            }
            if (!is_array($list)) return;
            if (isset($list['@type'])) $list = array($list);
            foreach (array_slice($list, 0, Model::MAX_STEPS + 1) as $step) {
                if (count($steps) > Model::MAX_STEPS) return;
                if (is_string($step)) { $walk($step, $group); continue; }
                if (!is_array($step)) continue;
                $type = is_string($step['@type'] ?? null) ? $step['@type'] : '';
                if ($type === 'HowToSection' || isset($step['itemListElement'])) { $walk($step['itemListElement'] ?? array(), self::text($step['name'] ?? '')); continue; }
                $text = self::text($step['text'] ?? ($step['name'] ?? ''));
                if ($text === '') continue;
                $name = self::text($step['name'] ?? '');
                $steps[] = array('group' => $group, 'title' => $name !== '' && $name !== $text && !preg_match('/^(step|krok|steg|schritt|étape|paso)\s*\d+$/iu', $name) ? $name : '', 'text' => $text, 'html' => '', 'image' => self::attachment($step['image'] ?? ''));
            }
        };
        $walk($node['recipeInstructions'] ?? array(), '');
        $nutrition = array();
        foreach (self::NUTRITION as $property => $key) {
            $value = self::text($node['nutrition'][$property] ?? '');
            if (preg_match('/(\d+(?:[.,]\d+)?)/', $value, $m)) $nutrition[$key] = (float) str_replace(',', '.', $m[1]);
        }
        $video = $node['video'] ?? array();
        $video = is_array($video) ? self::first($video) : array();
        $video_url = is_array($video) ? Video::clean((string) ($video['contentUrl'] ?? '')) : '';
        if ($video_url === '' && is_array($video)) $video_url = Video::clean((string) ($video['embedUrl'] ?? ''));
        return array(
            'servings' => $servings, 'servings_unit' => $unit,
            'prep' => $prep, 'cook' => $cook, 'rest' => $total > $prep + $cook ? $total - $prep - $cook : 0,
            'summary' => self::text($node['description'] ?? ''), 'notes' => '', 'video' => $video_url, 'units' => '',
            'nutrition' => $nutrition, 'nutrition_reference' => self::text($node['nutrition']['servingSize'] ?? ''),
            'groups' => Import_Source::groups_from($items), 'steps' => $steps, 'equipment' => array_slice(self::names(array_map(static function ($t) { return is_array($t) ? (string) ($t['name'] ?? '') : (string) $t; }, is_array($node['tool'] ?? null) ? $node['tool'] : array())), 0, 50),
            'terms' => array('pmsrp_dish' => self::names($node['recipeCategory'] ?? array()), 'pmsrp_cuisine' => self::names($node['recipeCuisine'] ?? array())),
            'image' => self::attachment($node['image'] ?? ''),
            'title' => mb_substr(self::text($node['name'] ?? ''), 0, 200),
        );
    }

    /**
     * Read-only plan for a page address of this site.
     *
     * @return array
     */
    public static function plan(string $url, string $units = ''): array {
        $plan = array('url' => $url, 'title' => '', 'post' => 0, 'issues' => array(), 'warnings' => array(), 'data' => Model::defaults(), 'rows' => array(), 'units' => '', 'hash' => '', 'terms' => array(), 'image' => 0);
        $url = self::local_url($url);
        if ($url === '') { $plan['issues'][] = __('Enter the address of a page on this site.', 'pms-pretty-recipes'); return $plan; }
        $plan['url'] = $url;
        $response = wp_safe_remote_get($url, array('timeout' => 20, 'redirection' => 2, 'limit_response_size' => self::MAX_BYTES, 'headers' => array('Accept' => 'text/html')));
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) { $plan['issues'][] = __('The page could not be read. It must be published and open to visitors.', 'pms-pretty-recipes'); return $plan; }
        $found = self::recipes((string) wp_remote_retrieve_body($response));
        if (!$found) { $plan['issues'][] = __('No recipe data was found on this page.', 'pms-pretty-recipes'); return $plan; }
        if (count($found) > 1) $plan['warnings'][] = __('The page contains more than one recipe; the first one is copied.', 'pms-pretty-recipes');
        $r = self::neutral($found[0]);
        $plan['title'] = $r['title'] !== '' ? $r['title'] : __('Imported recipe', 'pms-pretty-recipes');
        $plan['post'] = (int) url_to_postid($url);
        $plan['hash'] = hash('sha256', (string) wp_json_encode($r) . '|' . $url);
        $plan = Import::build($r, $units, 'imp-page-' . substr($plan['hash'], 0, 10) . '-', $plan);
        $plan['image'] = $r['image'] ?: ($plan['post'] ? Import_Source::image(get_post_thumbnail_id($plan['post'])) : 0);
        $plan['warnings'][] = __('Ingredient amounts were split from the text automatically. Check them in the editor.', 'pms-pretty-recipes');
        return $plan;
    }

    /** @return int|\WP_Error New draft recipe ID. */
    public static function create(string $url, string $hash, string $units) {
        if (!current_user_can('manage_options')) return new \WP_Error('pmsrp_import_permission', __('Administrator access is required.', 'pms-pretty-recipes'));
        $plan = self::plan($url, $units);
        if ($plan['issues']) return new \WP_Error('pmsrp_import_issues', implode(' ', $plan['issues']));
        if (!hash_equals($plan['hash'], $hash)) return new \WP_Error('pmsrp_import_stale', __('The post or recipe changed after the preview. Review it again.', 'pms-pretty-recipes'));
        $created = array();
        $data = Import::bind($plan['data'], $plan['rows'], $created);
        if (is_wp_error($data)) return $data;
        $id = wp_insert_post(wp_slash(array('post_type' => Content::TYPE, 'post_status' => 'draft', 'post_title' => $plan['title'], 'post_content' => '')), true);
        if (is_wp_error($id)) return $id;
        if (!Model::save((int) $id, $data)) {
            wp_delete_post((int) $id, true);
            return new \WP_Error('pmsrp_import_failed', __('The recipe could not be saved.', 'pms-pretty-recipes'));
        }
        if ($plan['image']) set_post_thumbnail((int) $id, $plan['image']);
        foreach ($plan['terms'] as $taxonomy => $names) {
            $ids = array();
            foreach ($names as $name) {
                $term = term_exists($name, $taxonomy);
                if (!$term) $term = wp_insert_term($name, $taxonomy);
                if (!is_wp_error($term)) $ids[] = (int) $term['term_id'];
            }
            wp_set_object_terms((int) $id, $ids, $taxonomy);
        }
        update_post_meta((int) $id, self::COPIED, $plan['url']);
        return (int) $id;
    }

    public static function handle(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_import_page');
        $url = isset($_POST['url']) && is_string($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
        $hash = isset($_POST['hash']) && is_string($_POST['hash']) ? sanitize_key(wp_unslash($_POST['hash'])) : '';
        $units = isset($_POST['units']) && is_string($_POST['units']) ? sanitize_key(wp_unslash($_POST['units'])) : '';
        $id = self::create($url, $hash, $units);
        if (is_wp_error($id)) {
            set_transient('pmsrp_import_error_' . get_current_user_id(), $id->get_error_message(), 300);
            wp_safe_redirect(add_query_arg(array('pmsrp_error' => 'failed'), Admin::url('import')));
            exit;
        }
        wp_safe_redirect(add_query_arg(array('post' => $id, 'action' => 'edit', 'pmsrp_copied' => 1), admin_url('post.php')));
        exit;
    }

    public static function render_form(): void {
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="pmsrp-card"><h3>' . esc_html__('Copy a recipe from a page', 'pms-pretty-recipes') . '</h3>';
        echo '<p>' . esc_html__('For any other recipe plugin: paste the address of a page on this site that shows a recipe. A new draft recipe is created from the recipe data the page publishes for search engines; the page itself is not changed.', 'pms-pretty-recipes') . '</p>';
        echo '<input type="hidden" name="page" value="' . esc_attr(Admin::PAGE) . '"><input type="hidden" name="tab" value="import">';
        wp_nonce_field('pmsrp_import_page_preview', '_pmsrp_page', false);
        echo '<p><label for="pmsrp-page-url">' . esc_html__('Page address', 'pms-pretty-recipes') . '</label><br><input type="url" class="regular-text" id="pmsrp-page-url" name="pmsrp_page_url" placeholder="' . esc_attr(home_url('/')) . '" required></p>';
        submit_button(__('Preview', 'pms-pretty-recipes'), 'secondary', '', false);
        echo '</form>';
    }

    /** Preview screen; true when it was shown. */
    public static function render_preview(): bool {
        if (!isset($_GET['pmsrp_page_url'], $_GET['_pmsrp_page'])) return false;
        if (!wp_verify_nonce(sanitize_key(wp_unslash($_GET['_pmsrp_page'])), 'pmsrp_import_page_preview')) return false;
        $url = is_string($_GET['pmsrp_page_url']) ? esc_url_raw(wp_unslash($_GET['pmsrp_page_url'])) : '';
        $units = isset($_GET['units']) && is_string($_GET['units']) ? sanitize_key(wp_unslash($_GET['units'])) : '';
        $plan = self::plan($url, $units);
        echo '<p><a href="' . esc_url(Admin::url('import')) . '">← ' . esc_html__('All posts', 'pms-pretty-recipes') . '</a></p>';
        /* translators: %s: recipe title */
        echo '<section class="pmsrp-card"><h3>' . esc_html(sprintf(__('Preview: %s', 'pms-pretty-recipes'), $plan['title'] !== '' ? $plan['title'] : $url)) . '</h3>';
        echo '<p class="description">' . esc_html__('Nothing has been changed yet.', 'pms-pretty-recipes') . '</p>';
        foreach ($plan['issues'] as $issue) echo '<div class="notice notice-error inline"><p>' . esc_html($issue) . '</p></div>';
        foreach ($plan['warnings'] as $warning) echo '<div class="notice notice-warning inline"><p>' . esc_html($warning) . '</p></div>';
        if ($plan['rows']) {
            echo '<table class="widefat striped pmsrp-table"><thead><tr><th>' . esc_html__('Amount', 'pms-pretty-recipes') . '</th><th>' . esc_html__('Ingredient in the recipe', 'pms-pretty-recipes') . '</th></tr></thead><tbody>';
            foreach ($plan['data']['groups'] as $group) foreach ($group['items'] as $row) echo '<tr><td>' . esc_html(trim($row['amount'] . ' ' . $row['unit'])) . '</td><td>' . esc_html($row['name'] . ($row['notes'] !== '' ? ', ' . $row['notes'] : '')) . '</td></tr>';
            echo '</tbody></table>';
            /* translators: %d: number of steps */
            echo '<p>' . esc_html(sprintf(_n('%d step', '%d steps', count($plan['data']['steps']), 'pms-pretty-recipes'), count($plan['data']['steps']))) . '</p>';
        }
        echo '</section>';
        if ($plan['issues']) return true;
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="pmsrp-card"><h3>' . esc_html__('Create a draft recipe', 'pms-pretty-recipes') . '</h3>';
        wp_nonce_field('pmsrp_import_page');
        echo '<input type="hidden" name="action" value="pmsrp_import_page"><input type="hidden" name="url" value="' . esc_attr($plan['url']) . '"><input type="hidden" name="hash" value="' . esc_attr($plan['hash']) . '"><input type="hidden" name="units" value="' . esc_attr($plan['units']) . '">';
        submit_button(__('Create draft', 'pms-pretty-recipes'), 'primary', 'submit', false);
        echo '</form>';
        return true;
    }
}
