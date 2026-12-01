<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Create by Mediavine: recipes in its own table (mv_creations), shown in a post by the mv/recipe block or the
 * [mv_create] shortcode. Ingredients and nutrition are read from the published snapshot of the recipe.
 */
final class Import_Create extends Import_Source {
    const BLOCK = 'mv/recipe';

    public function key(): string {
        return 'create';
    }

    public function label(): string {
        return 'Create by Mediavine';
    }

    /** Whether the other plugin's table exists. */
    private static function has(string $name): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks whether the other plugin's table exists.
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . $name))) === $wpdb->prefix . $name;
    }

    public function candidates(): array {
        return self::has('mv_creations') ? self::scan(array('wp:mv/recipe', '[mv_create')) : array();
    }

    public static function ids(string $content): array {
        $ids = array();
        foreach (self::block_attrs($content, array(self::BLOCK)) as $a) if (is_scalar($a['id'] ?? null) && ctype_digit((string) $a['id'])) $ids[] = (int) $a['id'];
        preg_match_all('/\[mv_create\b[^\]]*\bkey\s*=\s*["\']?(\d+)["\']?[^\]]*\]/i', $content, $m);
        foreach ($m[0] ?? array() as $k => $tag) if (!preg_match('/\btype\s*=\s*["\']?(?!recipe\b)\w+/i', $tag)) $ids[] = (int) $m[1][$k];
        return array_values(array_unique($ids));
    }

    public function owns(\WP_Post $post): bool {
        return in_array($post->post_type, array('post', 'page'), true) && self::ids($post->post_content) !== array();
    }

    public function blocks(): array {
        return array(self::BLOCK);
    }

    public function strip(string $content): string {
        return self::remove($content, array(self::BLOCK), array('mv_create', 'mv_recipe'));
    }

    private static function json($value): array {
        $data = is_string($value) ? json_decode($value, true, 32) : null;
        return is_array($data) ? $data : array();
    }

    /** Step items from the instructions HTML; [mv_img id="N"] becomes the step picture. */
    private static function steps(string $html): array {
        // The shortcode may be stored with encoded quotes.
        $html = (string) preg_replace('/\[mv_img\b[^\]]*\bid=["\']?(\d+)["\']?[^\]]*\]/i', '<img data-mv="$1">', str_replace(array('&quot;', '&#8221;', '&#8243;'), '"', $html));
        $steps = array();
        foreach (self::html_items($html) as $item) {
            $image = preg_match('/<img data-mv="(\d+)">/', $item['html'], $m) ? self::image($m[1]) : 0;
            if ($item['text'] === '' && $image && $steps) { $steps[count($steps) - 1]['image'] = $steps[count($steps) - 1]['image'] ?: $image; continue; }
            $steps[] = array('group' => $item['group'], 'title' => '', 'text' => $item['text'], 'html' => (string) preg_replace('/<img data-mv="\d+">/', '', $item['html']), 'image' => $image);
        }
        return $steps;
    }

    public function read(\WP_Post $post): array {
        global $wpdb;
        $ids = self::ids($post->post_content);
        if (count($ids) !== 1) return array('issues' => array(count($ids) ? __('The post contains more than one recipe card. Convert it by hand.', 'pms-pretty-recipes') : __('No recipe card found in this post.', 'pms-pretty-recipes')));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the other plugin's own table.
        $row = self::has('mv_creations') ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mv_creations WHERE id = %d AND type = 'recipe'", $ids[0]), ARRAY_A) : null;
        if (!is_array($row)) return array('issues' => array(__('The recipe referenced by this post no longer exists.', 'pms-pretty-recipes')));
        $published = self::json($row['published'] ?? '');
        $groups = array();
        foreach (is_array($published['ingredients'] ?? null) ? $published['ingredients'] : array() as $name => $items) {
            if (!is_array($items)) continue;
            $group = array('title' => $name === 'mv-has-no-group' || is_int($name) ? '' : self::plain($name), 'items' => array());
            foreach (array_slice($items, 0, Model::MAX_ITEMS + 1) as $i) {
                if (!is_array($i)) continue;
                $text = str_replace(array('[', ']'), '', self::plain($i['original_text'] ?? ''));
                if ($text === '') continue;
                $line = self::line($text);
                if (is_scalar($i['note'] ?? null) && trim((string) $i['note']) !== '' && $line['notes'] === '') $line['notes'] = self::plain($i['note']);
                if (is_string($i['link'] ?? null) && $i['link'] !== '') $line['link'] = $i['link'];
                $group['items'][] = $line;
            }
            if ($group['items']) $groups[] = $group;
        }
        $nutrition = array();
        $n = is_array($published['nutrition'] ?? null) ? $published['nutrition'] : array();
        foreach (array('calories' => 'calories', 'carbohydrates' => 'carbohydrates', 'protein' => 'protein', 'total_fat' => 'fat', 'saturated_fat' => 'saturated_fat', 'sugar' => 'sugar', 'fiber' => 'fiber', 'sodium' => 'sodium', 'cholesterol' => 'cholesterol') as $k => $key) {
            if (is_scalar($n[$k] ?? null) && is_numeric($n[$k])) $nutrition[$key] = (float) $n[$k];
        }
        list($servings, $unit) = self::servings((string) ($row['yield'] ?? ''));
        if (!$servings && is_numeric($n['number_of_servings'] ?? null)) $servings = (float) $n['number_of_servings'];
        $equipment = array();
        $links = array();
        foreach (array('tools', 'products') as $kind) {
            foreach (is_array($published[$kind] ?? null) ? array_slice($published[$kind], 0, 50) : array() as $t) {
                $name = is_array($t) ? str_replace(array('[', ']'), '', self::plain($t['title'] ?? ($t['original_text'] ?? ''))) : '';
                if ($name === '' || in_array($name, $equipment, true)) continue;
                $equipment[] = $name;
                if (is_string($t['link'] ?? null) && $t['link'] !== '') $links[$name] = $t['link'];
            }
        }
        $equipment = array_slice($equipment, 0, 50);
        $video = self::json($row['external_video'] ?? '');
        $object = (int) ($row['object_id'] ?? 0);
        $seconds = static function ($v) { return is_numeric($v) ? self::minutes((float) $v / 60) : 0.0; };
        return array(
            'source' => (int) $row['id'],
            'recipe' => array(
                'servings' => $servings, 'servings_unit' => $unit,
                'prep' => $seconds($row['prep_time'] ?? 0), 'cook' => $seconds($row['active_time'] ?? 0), 'rest' => $seconds($row['additional_time'] ?? 0),
                'summary' => self::plain($row['description'] ?? ''), 'notes' => (string) preg_replace('/\[mv_img\b[^\]]*\]/i', '', (string) ($row['notes'] ?? '')),
                'video' => Video::clean((string) ($video['contentUrl'] ?? '')), 'units' => '',
                'nutrition' => $nutrition, 'nutrition_reference' => self::plain($n['serving_size'] ?? ''),
                'groups' => $groups, 'steps' => self::steps((string) ($row['instructions'] ?? '')), 'equipment' => $equipment, 'equipment_links' => $links,
                'terms' => array('pmsrp_dish' => $object ? self::term_names($object, 'category') : array(), 'pmsrp_cuisine' => $object ? self::term_names($object, 'mv_cuisine') : array()),
                'image' => self::image($row['thumbnail_id'] ?? 0),
            ),
        );
    }

    /** Approved reviews of the recipe from Create's own table. */
    private static function reviews(int $source): array {
        global $wpdb;
        if (!$source || !self::has('mv_reviews')) return array();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the other plugin's own table.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mv_reviews WHERE creation = %d ORDER BY id LIMIT 2000", $source), ARRAY_A);
        return array_values(array_filter((array) $rows, static function ($r) { return !isset($r['type']) || $r['type'] === '' || $r['type'] === 'review'; }));
    }

    /**
     * Create's importers copy comment ratings into its table and keep the comments. Such a review becomes a rating on
     * its own comment (matched by author and text), so nothing is shown twice. Comment ID => score.
     */
    private static function matched(\WP_Post $post, array $reviews): array {
        $comments = array();
        foreach (get_comments(array('post_id' => (int) $post->ID, 'status' => 'approve', 'number' => 2000, 'type' => 'comment')) as $c) {
            $comments[(int) $c->comment_ID] = array(trim((string) $c->comment_author), trim(self::plain($c->comment_content)));
        }
        $out = array();
        foreach ($reviews as $n => $r) {
            $text = trim(self::plain($r['review_content'] ?? ''));
            $score = is_numeric($r['rating'] ?? null) ? (int) round((float) $r['rating']) : 0;
            if ($text === '' || $score < 1 || $score > 5) continue;
            foreach ($comments as $id => $c) {
                if ($c[1] === $text && $c[0] === trim((string) ($r['author_name'] ?? '')) && !isset($out['c' . $id])) { $out['c' . $id] = array($id, $score, $n); break; }
            }
        }
        return $out;
    }

    public function ratings(\WP_Post $post, int $source): array {
        $out = self::comment_ratings((int) $post->ID, self::COMMENT_KEYS);
        foreach (self::matched($post, self::reviews($source)) as $m) if (!isset($out[$m[0]])) $out[$m[0]] = $m[1];
        return $out;
    }

    public function table_ratings(\WP_Post $post, int $source): array {
        $reviews = self::reviews($source);
        $skip = array();
        foreach (self::matched($post, $reviews) as $m) $skip[$m[2]] = true;
        // Comments that already carry a rating key were imported by Create too.
        $rated = array();
        foreach (array_keys(self::comment_ratings((int) $post->ID, self::COMMENT_KEYS)) as $id) {
            $c = get_comment($id);
            if ($c) $rated[] = array(trim((string) $c->comment_author), trim(self::plain($c->comment_content)));
        }
        $out = array();
        foreach ($reviews as $n => $r) {
            if (isset($skip[$n]) || in_array(array(trim((string) ($r['author_name'] ?? '')), trim(self::plain($r['review_content'] ?? ''))), $rated, true)) continue;
            $title = trim(self::plain($r['review_title'] ?? ''));
            $text = trim(self::plain($r['review_content'] ?? ''));
            $one = self::table_rating($r['rating'] ?? 0, $r['created'] ?? '', $r['author_name'] ?? '', $r['author_email'] ?? '', 0, trim($title . ($title !== '' && $text !== '' ? "\n" : '') . $text));
            if ($one) $out[] = $one;
        }
        return $out;
    }
}
