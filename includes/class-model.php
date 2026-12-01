<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Canonical recipe card data. Introduction, featured image and author stay in the native WordPress post. */
final class Model {
    /** Bump with a migration in upgrade() whenever the stored structure changes. */
    const SCHEMA = 1;
    const MAX_GROUPS = 40;
    const MAX_GROUP_ITEMS = 200;
    const MAX_ITEMS = 300;
    const MAX_STEPS = 200;
    const MAX_REFERENCES = 8;

    public static function defaults(): array {
        return array(
            'servings' => 4, 'servings_unit' => '', 'unit_system' => 'unspecified',
            'prep' => 0, 'cook' => 0, 'rest' => 0, 'total' => 0,
            'difficulty' => '', 'summary' => '', 'groups' => array(), 'steps' => array(), 'notes' => '', 'equipment' => array(),
            'nutrition_mode' => 'manual', 'nutrition' => array(), 'nutrition_basis' => 'unspecified', 'nutrition_reference' => '', 'faq' => array(), 'video' => '',
        );
    }

    private static function fail(string $message): void {
        throw new \InvalidArgumentException(esc_html($message));
    }

    private static function text($value, int $limit = 600): string {
        if (!is_scalar($value)) self::fail(__('Recipe text has an invalid format.', 'pms-pretty-recipes'));
        $text = trim(html_entity_decode(wp_strip_all_tags(str_replace(array('</p>', '<br>', '<br/>', '<br />'), "\n", (string) $value)), ENT_QUOTES, 'UTF-8'));
        if (mb_strlen($text) > $limit) self::fail(__('Recipe text is too long.', 'pms-pretty-recipes'));
        return $text;
    }

    private static function number($v, float $min, float $max): float {
        if (!is_scalar($v) || !is_numeric($v) || !is_finite((float) $v) || (float) $v < $min || (float) $v > $max) self::fail(__('A recipe quantity or time is out of range.', 'pms-pretty-recipes'));
        return (float) $v;
    }

    private static function rows($value, int $max): array {
        if (!is_array($value) || count($value) > $max) self::fail(__('The recipe has too many rows.', 'pms-pretty-recipes'));
        return array_values($value);
    }

    private static function identity($value, array &$seen): string {
        $key = $value !== null && $value !== '' ? self::text($value, 64) : wp_generate_uuid4();
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $key) || isset($seen[$key])) self::fail(__('Each recipe row needs a unique identifier.', 'pms-pretty-recipes'));
        $seen[$key] = true;
        return $key;
    }

    private static function only(array $row, array $keys, string $message): void {
        if (array_diff(array_keys($row), $keys)) self::fail($message);
    }

    /**
     * Full validation of a submitted card. Unknown keys are rejected. With $allow_unbound an ingredient use may
     * exist without a library reference (import review only, never a normal save).
     *
     * @return array|\WP_Error
     */
    public static function validate($value, bool $allow_unbound = false) {
        try {
            if (!is_array($value) || array_diff(array_keys($value), array_keys(self::defaults()))) self::fail(__('The recipe contains unknown fields.', 'pms-pretty-recipes'));
            $v = array_replace(self::defaults(), $value);
            $out = self::defaults();
            $out['servings'] = self::number($v['servings'], .25, 1000);
            $out['servings_unit'] = self::text($v['servings_unit'], 80);
            if (!in_array($v['unit_system'], array('metric', 'us', 'unspecified'), true)) self::fail(__('Unsupported unit system.', 'pms-pretty-recipes'));
            $out['unit_system'] = $v['unit_system'];
            foreach (array('prep', 'cook', 'rest', 'total') as $k) $out[$k] = self::number($v[$k], 0, 10080);
            if (!$out['total']) $out['total'] = self::number($out['prep'] + $out['cook'] + $out['rest'], 0, 10080);
            if (!in_array($v['nutrition_mode'], array('manual', 'auto'), true)) self::fail(__('Invalid nutrition mode.', 'pms-pretty-recipes'));
            $out['nutrition_mode'] = $v['nutrition_mode'];
            $out['difficulty'] = self::text($v['difficulty'], 80);
            $out['summary'] = self::text($v['summary'], 3000);
            if (!in_array($v['nutrition_basis'], array('unspecified', 'serving', 'recipe'), true)) self::fail(__('Invalid nutrition basis.', 'pms-pretty-recipes'));
            $out['nutrition_basis'] = $v['nutrition_basis'];
            $out['nutrition_reference'] = self::text($v['nutrition_reference'], 120);

            $seen = array();
            $items = 0;
            foreach (self::rows($v['groups'], self::MAX_GROUPS) as $g) {
                if (!is_array($g)) self::fail(__('Invalid ingredient group.', 'pms-pretty-recipes'));
                self::only($g, array('title', 'items'), __('Invalid ingredient group.', 'pms-pretty-recipes'));
                $group = array('title' => self::text($g['title'] ?? '', 150), 'items' => array());
                foreach (self::rows($g['items'] ?? array(), self::MAX_GROUP_ITEMS) as $r) {
                    if (!is_array($r)) self::fail(__('Invalid ingredient row.', 'pms-pretty-recipes'));
                    self::only($r, array('id', 'amount', 'unit', 'name', 'notes', 'ingredient_ids', 'operator', 'grams', 'food_query', 'optional'), __('Invalid ingredient row.', 'pms-pretty-recipes'));
                    if (++$items > self::MAX_ITEMS) self::fail(__('The recipe has too many ingredients.', 'pms-pretty-recipes'));
                    $key = self::identity($r['id'] ?? null, $seen);
                    $ids = array();
                    foreach (self::rows($r['ingredient_ids'] ?? array(), self::MAX_REFERENCES) as $term) {
                        if ((!is_int($term) && !is_string($term)) || !ctype_digit((string) $term) || !(int) $term || !term_exists((int) $term, Ingredients::TAXONOMY)) self::fail(__('Choose an existing ingredient from the library.', 'pms-pretty-recipes'));
                        $ids[] = (int) $term;
                    }
                    if (!$allow_unbound && !$ids) self::fail(__('Each ingredient must be linked to the ingredient library.', 'pms-pretty-recipes'));
                    $name = self::text($r['name'] ?? '', 200);
                    if ($name === '') self::fail(__('Ingredient name cannot be empty.', 'pms-pretty-recipes'));
                    $op = $r['operator'] ?? 'all';
                    if (!in_array($op, array('all', 'any'), true)) self::fail(__('Invalid ingredient relationship.', 'pms-pretty-recipes'));
                    $optional = $r['optional'] ?? false;
                    if (!in_array($optional, array(true, false, 0, 1, '0', '1'), true)) self::fail(__('Invalid optional ingredient flag.', 'pms-pretty-recipes'));
                    $grams = $r['grams'] ?? null;
                    $group['items'][] = array(
                        'id' => $key,
                        'amount' => self::text($r['amount'] ?? '', 64),
                        'unit' => self::text($r['unit'] ?? '', 60),
                        'name' => $name,
                        'notes' => self::text($r['notes'] ?? '', 600),
                        'ingredient_ids' => array_values(array_unique($ids)),
                        'operator' => $op,
                        'grams' => ($grams === '' || $grams === null) ? null : self::number($grams, 0, 1000000),
                        'food_query' => self::text($r['food_query'] ?? '', 200),
                        'optional' => (bool) $optional,
                    );
                }
                $out['groups'][] = $group;
            }

            $seen = array();
            foreach (self::rows($v['steps'], self::MAX_STEPS) as $s) {
                if (!is_array($s)) self::fail(__('Invalid method step.', 'pms-pretty-recipes'));
                self::only($s, array('id', 'group', 'title', 'text', 'html', 'timer', 'tip', 'image'), __('Invalid method step.', 'pms-pretty-recipes'));
                $key = self::identity($s['id'] ?? null, $seen);
                $text = self::text($s['text'] ?? '', 8000);
                if ($text === '') self::fail(__('A method step cannot be empty.', 'pms-pretty-recipes'));
                $image = is_scalar($s['image'] ?? 0) ? absint($s['image'] ?? 0) : 0;
                if ($image && !wp_attachment_is_image($image)) self::fail(__('A method image is not a valid image.', 'pms-pretty-recipes'));
                if (isset($s['html']) && (!is_string($s['html']) || mb_strlen($s['html']) > 16000)) self::fail(__('Formatted method text is too long.', 'pms-pretty-recipes'));
                $out['steps'][] = array(
                    'id' => $key,
                    'group' => self::text($s['group'] ?? '', 150),
                    'title' => self::text($s['title'] ?? '', 200),
                    'text' => $text,
                    'html' => wp_kses_post(is_string($s['html'] ?? null) ? $s['html'] : ''),
                    'timer' => self::number(($s['timer'] ?? 0) === '' ? 0 : ($s['timer'] ?? 0), 0, 604800),
                    'tip' => self::text($s['tip'] ?? '', 500),
                    'image' => $image,
                );
            }

            if (!is_string($v['notes']) || mb_strlen($v['notes']) > 20000) self::fail(__('Recipe notes are too long.', 'pms-pretty-recipes'));
            $out['notes'] = wp_kses_post($v['notes']);
            if (!is_string($v['video']) || ($v['video'] !== '' && Video::clean($v['video']) === '')) self::fail(__('Use a YouTube or Vimeo address, or a video file from this site.', 'pms-pretty-recipes'));
            $out['video'] = Video::clean($v['video']);
            foreach (self::rows($v['equipment'], 50) as $r) {
                $item = self::text($r, 200);
                if ($item !== '') $out['equipment'][] = $item;
            }
            foreach (self::rows($v['nutrition'], 30) as $r) {
                if (!is_array($r)) self::fail(__('Invalid nutrition row.', 'pms-pretty-recipes'));
                self::only($r, array('label', 'value'), __('Invalid nutrition row.', 'pms-pretty-recipes'));
                $out['nutrition'][] = array('label' => self::text($r['label'] ?? '', 80), 'value' => self::text($r['value'] ?? '', 80));
            }
            foreach (self::rows($v['faq'], 30) as $r) {
                if (!is_array($r)) self::fail(__('Invalid FAQ row.', 'pms-pretty-recipes'));
                self::only($r, array('q', 'a'), __('Invalid FAQ row.', 'pms-pretty-recipes'));
                $out['faq'][] = array('q' => self::text($r['q'] ?? '', 300), 'a' => self::text($r['a'] ?? '', 3000));
            }
            return $out;
        } catch (\InvalidArgumentException $e) {
            return new \WP_Error('pmsrp_recipe_data', $e->getMessage(), array('status' => 400));
        }
    }

    /** Stored card merged with defaults. Old records are upgraded in memory; nothing is written on read. */
    public static function get(int $id): array {
        $v = get_post_meta($id, Content::META, true);
        if (!is_array($v)) return self::defaults();
        return self::upgrade(array_replace(self::defaults(), array_intersect_key($v, self::defaults())), (int) get_post_meta($id, Content::SCHEMA_META, true));
    }

    public static function upgrade(array $data, int $from): array {
        return $data;
    }

    public static function available(int $id): bool {
        $p = get_post($id);
        return $p && $p->post_type === Content::TYPE && $p->post_status === 'publish' && $p->post_password === '';
    }

    /** Consecutive steps with the same group form a section; global numbering stays stable. */
    public static function method_groups(array $steps): array {
        $groups = array();
        $number = 0;
        foreach ($steps as $step) {
            $step['number'] = ++$number;
            $title = $step['group'] ?? '';
            $last = count($groups) - 1;
            if ($last < 0 || $groups[$last]['title'] !== $title) $groups[] = array('title' => $title, 'steps' => array());
            $groups[count($groups) - 1]['steps'][] = $step;
        }
        return $groups;
    }

    public static function ingredient_ids(array $data): array {
        $ids = array();
        foreach ($data['groups'] as $g) foreach ($g['items'] as $i) $ids = array_merge($ids, $i['ingredient_ids']);
        return array_values(array_unique($ids));
    }

    /** Validates, links the library and writes the card; restores the previous links when the write fails. */
    public static function save(int $id, array $data): bool {
        if (get_post_type($id) !== Content::TYPE || !current_user_can('edit_post', $id)) return false;
        $previous = self::get($id);
        $data = self::validate($data);
        if (is_wp_error($data)) return false;
        $before = wp_get_object_terms($id, Ingredients::TAXONOMY, array('fields' => 'ids'));
        if (is_wp_error($before)) return false;
        $terms = wp_set_object_terms($id, self::ingredient_ids($data), Ingredients::TAXONOMY);
        if (is_wp_error($terms)) return false;
        update_post_meta($id, Content::META, wp_slash($data));
        if (get_post_meta($id, Content::META, true) !== $data) {
            wp_set_object_terms($id, $before, Ingredients::TAXONOMY);
            return false;
        }
        update_post_meta($id, Content::SCHEMA_META, self::SCHEMA);
        /** Lets add-ons reconcile their own per-recipe data after a successful save. */
        do_action('pmsrp_recipe_saved', $id, $previous, $data);
        return true;
    }
}
