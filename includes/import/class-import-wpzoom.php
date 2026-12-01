<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Recipe Card Blocks by WPZOOM: the recipe card block inside a post, or a wpzoom_rcb recipe post that a post shows
 * with the “recipe from posts” block or the [wpzoom_rcb_post] shortcode. All data is in block attributes.
 */
final class Import_Wpzoom extends Import_Source {
    const CARD = 'wpzoom-recipe-card/block-recipe-card';
    const NUTRITION = 'wpzoom-recipe-card/block-nutrition';
    const FROM_POSTS = 'wpzoom-recipe-card/recipe-block-from-posts';

    public function key(): string {
        return 'wpzoom';
    }

    public function label(): string {
        return 'Recipe Card Blocks (WPZOOM)';
    }

    public function candidates(): array {
        return self::scan(array('wp:wpzoom-recipe-card/block-recipe-card', 'wp:wpzoom-recipe-card/recipe-block-from-posts', '[wpzoom_rcb_post'));
    }

    /** Content that holds the card: the post itself, or the wpzoom_rcb post it embeds. [content, source ID, count]. */
    private static function holder(\WP_Post $post): array {
        $cards = count(self::block_attrs($post->post_content, array(self::CARD)));
        $ids = array();
        foreach (self::block_attrs($post->post_content, array(self::FROM_POSTS)) as $a) if (is_scalar($a['postId'] ?? null) && ctype_digit((string) $a['postId'])) $ids[] = (int) $a['postId'];
        $ids = array_values(array_unique(array_merge($ids, self::shortcode_ids($post->post_content, 'wpzoom_rcb_post'))));
        if ($cards + count($ids) !== 1) return array('', 0, $cards + count($ids));
        if ($cards) return array($post->post_content, 0, 1);
        $source = get_post($ids[0]);
        return $source && $source->post_type === 'wpzoom_rcb' ? array($source->post_content, (int) $source->ID, 1) : array('', -1, 1);
    }

    public function owns(\WP_Post $post): bool {
        if (!in_array($post->post_type, array('post', 'page'), true)) return false;
        return self::block_attrs($post->post_content, array(self::CARD, self::FROM_POSTS)) !== array() || self::shortcode_ids($post->post_content, 'wpzoom_rcb_post') !== array();
    }

    public function blocks(): array {
        return array(self::CARD, self::NUTRITION, self::FROM_POSTS);
    }

    public function strip(string $content): string {
        return self::remove($content, array(self::CARD, self::NUTRITION, self::FROM_POSTS), array('wpzoom_rcb_post'));
    }

    /** Text of a rich text value: a string, or a React element list of strings and {type, props: {children}}. */
    public static function rich($value, int $depth = 0): string {
        if (is_string($value)) return $value;
        if (!is_array($value) || $depth > 20) return '';
        if (isset($value['type'])) {
            $type = is_string($value['type']) ? strtolower($value['type']) : '';
            if ($type === 'br') return "\n";
            $inner = self::rich($value['props']['children'] ?? '', $depth + 1);
            return in_array($type, array('strong', 'b', 'em', 'i', 'u', 'sub', 'sup'), true) ? '<' . $type . '>' . $inner . '</' . $type . '>' : $inner;
        }
        $out = '';
        foreach (array_slice($value, 0, 500) as $part) $out .= self::rich($part, $depth + 1);
        return $out;
    }

    public function read(\WP_Post $post): array {
        list($content, $source, $count) = self::holder($post);
        if ($count !== 1) return array('issues' => array($count ? __('The post contains more than one recipe card. Convert it by hand.', 'pms-pretty-recipes') : __('No recipe card found in this post.', 'pms-pretty-recipes')));
        if ($source < 0) return array('issues' => array(__('The recipe referenced by this post no longer exists.', 'pms-pretty-recipes')));
        $cards = self::block_attrs($content, array(self::CARD));
        if (count($cards) !== 1) return array('issues' => array(__('No recipe card found in this post.', 'pms-pretty-recipes')));
        $a = $cards[0];
        $details = is_array($a['details'] ?? null) ? array_values($a['details']) : array();
        $detail = static function (int $i) use ($details) { $d = $details[$i] ?? array(); return is_array($d) && is_scalar($d['value'] ?? null) ? (string) $d['value'] : ''; };
        $groups = array();
        $title = '';
        foreach (is_array($a['ingredients'] ?? null) ? array_slice($a['ingredients'], 0, Model::MAX_ITEMS + 1) : array() as $i) {
            if (!is_array($i)) continue;
            $name = self::plain(self::rich($i['name'] ?? ''));
            if (!empty($i['isGroup'])) { $title = mb_substr($name, 0, 150); continue; }
            if ($name === '') continue;
            $amount = self::plain($i['parse']['amount'] ?? '');
            $unit = self::plain($i['parse']['unit'] ?? '');
            $parsed = self::plain($i['parse']['ingredient'] ?? '');
            $row = self::line($name);
            if ($parsed !== '') {
                // Newer cards keep the parts separately; the display name also holds the notes.
                $row = array('amount' => $amount, 'unit' => $unit, 'name' => $parsed, 'notes' => self::plain($i['parse']['notes'] ?? ''));
            } elseif ($amount !== '') {
                // The name may already start with the amount and unit.
                $rest = trim((string) preg_replace('/^' . preg_quote(trim($amount . ' ' . $unit), '/') . '\s*/u', '', $name));
                $row = array_merge(self::line($rest), array('amount' => $amount, 'unit' => $unit));
            }
            $last = count($groups) - 1;
            if ($last < 0 || $groups[$last]['title'] !== $title) $groups[] = array('title' => $title, 'items' => array());
            $groups[count($groups) - 1]['items'][] = $row;
        }
        $steps = array();
        $group = '';
        foreach (is_array($a['steps'] ?? null) ? array_slice($a['steps'], 0, Model::MAX_STEPS + 1) : array() as $s) {
            if (!is_array($s)) continue;
            $html = self::rich($s['text'] ?? '');
            $text = self::plain($html);
            if (!empty($s['isGroup'])) { $group = mb_substr($text, 0, 150); continue; }
            if ($text === '') continue;
            $gallery = is_array($s['gallery']['ids'] ?? null) ? $s['gallery']['ids'] : array();
            $steps[] = array('group' => $group, 'title' => '', 'text' => $text, 'html' => nl2br($html), 'image' => self::image(reset($gallery)));
        }
        $nutrition = array();
        $reference = '';
        // Newer cards keep nutrition in the card itself; older posts use a separate nutrition block.
        $sets = is_array($a['nutrition'] ?? null) ? array(array('data' => $a['nutrition'])) : array();
        foreach (array_merge($sets, self::block_attrs($content . "\n" . ($source ? $post->post_content : ''), array(self::NUTRITION))) as $n) {
            $data = is_array($n['data'] ?? null) ? $n['data'] : array();
            if (!array_filter($data, static function ($v) { return is_scalar($v) && is_numeric($v); })) continue;
            foreach (array('calories' => 'calories', 'total-carbohydrate' => 'carbohydrates', 'protein' => 'protein', 'total-fat' => 'fat', 'saturated-fat' => 'saturated_fat', 'sugars' => 'sugar', 'dietary-fiber' => 'fiber', 'sodium' => 'sodium', 'cholesterol' => 'cholesterol') as $k => $key) {
                if (is_scalar($data[$k] ?? null) && is_numeric($data[$k])) $nutrition[$key] = (float) $data[$k];
            }
            $reference = self::plain(trim((string) ($data['serving-size'] ?? '') . ' ' . (string) ($data['serving-size-unit'] ?? '')));
            break;
        }
        if (!isset($nutrition['calories']) && is_numeric($detail(3))) $nutrition['calories'] = (float) $detail(3);
        $video = '';
        if (!empty($a['hasVideo']) && is_array($a['video'] ?? null)) {
            $video = ($a['video']['type'] ?? '') === 'self-hosted' ? (string) wp_get_attachment_url((int) ($a['video']['id'] ?? 0)) : (string) ($a['video']['url'] ?? '');
        }
        $equipment = array();
        $links = array();
        foreach (is_array($a['equipment'] ?? null) ? array_slice($a['equipment'], 0, 50) : array() as $e) {
            $name = is_array($e) ? self::plain(self::rich($e['name'] ?? '')) : '';
            if ($name === '' || in_array($name, $equipment, true)) continue;
            $equipment[] = $name;
            if (is_string($e['link']['url'] ?? null) && $e['link']['url'] !== '') $links[$name] = $e['link']['url'];
        }
        $notes = is_string($a['notes'] ?? null) ? str_replace(array('u003c', 'u003e'), array('<', '>'), $a['notes']) : self::rich($a['notes'] ?? '');
        $total = self::minutes($detail(8));
        $prep = self::minutes($detail(1));
        $cook = self::minutes($detail(2));
        return array(
            'source' => $source,
            'recipe' => array(
                'servings' => self::minutes($detail(0)), 'servings_unit' => self::plain(is_array($details[0] ?? null) ? ($details[0]['unit'] ?? '') : ''),
                'prep' => $prep, 'cook' => $cook, 'rest' => $total > $prep + $cook ? $total - $prep - $cook : 0,
                'summary' => self::plain(is_string($a['jsonSummary'] ?? null) ? $a['jsonSummary'] : self::rich($a['summary'] ?? '')),
                'notes' => wp_kses_post($notes), 'video' => Video::clean($video), 'units' => '',
                'nutrition' => $nutrition, 'nutrition_reference' => $reference,
                'groups' => $groups, 'steps' => $steps, 'equipment' => $equipment, 'equipment_links' => $links,
                'terms' => array('pmsrp_dish' => self::names(is_array($a['course'] ?? null) ? $a['course'] : array()), 'pmsrp_cuisine' => self::names(is_array($a['cuisine'] ?? null) ? $a['cuisine'] : array())),
                'image' => !empty($a['hasImage']) ? self::image($a['image']['id'] ?? 0) : 0,
            ),
        );
    }

    public function ratings(\WP_Post $post, int $source): array {
        $out = self::comment_ratings((int) $post->ID, array_merge(array('wpzoom-rcb-comment-rating'), self::COMMENT_KEYS));
        // WPZOOM's own WPRM importer moves comment ratings into its table and leaves the comments without its key.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks whether the other plugin's table exists.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'wpzoom_rating_stars'))) !== $wpdb->prefix . 'wpzoom_rating_stars') return $out;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the other plugin's own table.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT r.comment_id, r.rating FROM {$wpdb->prefix}wpzoom_rating_stars r JOIN {$wpdb->comments} c ON c.comment_ID = r.comment_id WHERE c.comment_post_ID = %d AND r.approved = '1' AND r.comment_id > 0 ORDER BY r.id LIMIT 2000", $post->ID), ARRAY_A);
        foreach ((array) $rows as $r) {
            $score = (int) round((float) ($r['rating'] ?? 0));
            if ($score >= 1 && $score <= 5 && !isset($out[(int) $r['comment_id']])) $out[(int) $r['comment_id']] = $score;
        }
        return $out;
    }

    public function table_ratings(\WP_Post $post, int $source): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the other plugin's own table once per preview.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'wpzoom_rating_stars'))) !== $wpdb->prefix . 'wpzoom_rating_stars') return array();
        // Ratings with a comment are moved from the comment itself.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the other plugin's own table.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT rating, rate_date, user_id FROM {$wpdb->prefix}wpzoom_rating_stars WHERE (post_id = %d OR recipe_id = %d) AND approved = '1' AND (comment_id IS NULL OR comment_id = 0) ORDER BY id LIMIT 2000", $post->ID, $source ?: $post->ID), ARRAY_A);
        $out = array();
        foreach ((array) $rows as $r) {
            $user = (int) ($r['user_id'] ?? 0);
            $who = $user ? get_userdata($user) : false;
            $one = self::table_rating($r['rating'] ?? 0, $r['rate_date'] ?? '', $who ? $who->display_name : '', '', $who ? $user : 0);
            if ($one) $out[] = $one;
        }
        return $out;
    }
}
