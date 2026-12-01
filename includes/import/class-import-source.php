<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * One recipe plugin that PMS Pretty Recipes can convert from. A source only reads: it finds posts that hold
 * one of its recipes and returns them in a neutral shape. Converting, keeping the address, ratings and undo are
 * shared (Import). Every read is bounded and treats the stored data as untrusted.
 *
 * Neutral recipe: servings, servings_unit, prep, cook, rest (minutes), summary, notes (HTML), video (URL),
 * units ('metric'|'us'|''), nutrition (key => number, keys from Import::NUTRIENTS), nutrition_reference,
 * groups [[title, items [[amount, unit, name, notes]]]], steps [[group, title, text, html, image]],
 * equipment [string], terms [taxonomy => [names]], image (attachment ID for posts without a featured image).
 */
abstract class Import_Source {
    const LIMIT = 500;

    abstract public function key(): string;

    abstract public function label(): string;

    /** Post types whose own posts are the recipe (besides posts and pages that embed a card). */
    public function own_types(): array {
        return array();
    }

    /** Posts, pages or own recipe posts that hold a recipe from this plugin (newest first, bounded). */
    abstract public function candidates(): array;

    /** True when this post holds exactly one or more recipes of this plugin. */
    abstract public function owns(\WP_Post $post): bool;

    /**
     * Neutral recipe for the post, or a list of problems.
     *
     * @return array{recipe?: array, source?: int, issues?: string[], warnings?: string[]}
     */
    abstract public function read(\WP_Post $post): array;

    /** The post introduction without this plugin's card. */
    public function strip(string $content): string {
        return $content;
    }

    /** Approved star ratings kept in comments: comment ID => score 1–5. */
    public function ratings(\WP_Post $post, int $source): array {
        return array();
    }

    /**
     * Approved ratings kept in the other plugin's own table, without a comment. They become new rating comments.
     * List of {score 1–5, date (local Y-m-d H:i:s), name, email, user, text}.
     */
    public function table_ratings(\WP_Post $post, int $source): array {
        return array();
    }

    /** One table rating in the neutral shape, or null when the score is not 1–5. */
    protected static function table_rating($score, $date, $name = '', $email = '', $user = 0, $text = ''): ?array {
        $score = is_numeric($score) ? (int) round((float) $score) : 0;
        if ($score < 1 || $score > 5) return null;
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date) && strpos($date, '0000') !== 0 ? $date : '';
        $email = is_string($email) ? (string) sanitize_email($email) : '';
        return array('score' => $score, 'date' => $date, 'name' => mb_substr(self::plain($name), 0, 100), 'email' => is_email($email) ? $email : '', 'user' => is_numeric($user) ? max(0, (int) $user) : 0, 'text' => mb_substr(self::plain($text), 0, 5000));
    }

    /** Ratings stored outside comments that cannot be moved; shown as a warning. */
    public function lost_ratings(\WP_Post $post, int $source): int {
        return 0;
    }

    /** Block names of this plugin that must not be inserted into a recipe. */
    public function blocks(): array {
        return array();
    }

    /* ---- Shared helpers ---- */

    /** Posts and pages whose content contains any of the needles (bounded LIKE scan). */
    protected static function scan(array $needles, array $types = array('post', 'page')): array {
        global $wpdb;
        $needles = array_values(array_filter($needles));
        if (!$needles || !$types) return array();
        $like = implode(' OR ', array_fill(0, count($needles), 'post_content LIKE %s'));
        $in = implode(',', array_fill(0, count($types), '%s'));
        $args = array_merge($types, array_map(static function ($n) use ($wpdb) { return '%' . $wpdb->esc_like($n) . '%'; }, $needles), array(self::LIMIT));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- bounded admin scan; placeholders built above.
        $ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status IN ('publish','draft','pending','private','future') AND ($like) ORDER BY post_date DESC LIMIT %d", ...$args));
        return array_map('intval', (array) $ids);
    }

    /** Own recipe posts of a post type (bounded). */
    protected static function posts_of(string $type): array {
        if (!post_type_exists($type)) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin that registers the type may be inactive.
            return array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','draft','pending','private','future') ORDER BY post_date DESC LIMIT %d", $type, self::LIMIT)));
        }
        return array_map('intval', get_posts(array('post_type' => $type, 'post_status' => array('publish', 'draft', 'pending', 'private', 'future'), 'numberposts' => self::LIMIT, 'fields' => 'ids')));
    }

    /** Block attribute values (also in nested blocks) of the given block names. */
    protected static function block_attrs(string $content, array $names): array {
        if (strlen($content) > 2000000) return array();
        $out = array();
        $walk = static function (array $blocks) use (&$walk, &$out, $names): void {
            foreach ($blocks as $b) {
                if (in_array($b['blockName'] ?? '', $names, true)) $out[] = is_array($b['attrs'] ?? null) ? $b['attrs'] : array();
                if (!empty($b['innerBlocks'])) $walk($b['innerBlocks']);
            }
        };
        $walk(parse_blocks($content));
        return $out;
    }

    /** Numeric "id" attributes of shortcodes, e.g. [tasty-recipe id="12"]. */
    protected static function shortcode_ids(string $content, string $tag, string $attr = 'id'): array {
        preg_match_all('/\[' . preg_quote($tag, '/') . '\b[^\]]*\b' . preg_quote($attr, '/') . '\s*=\s*["\']?(\d+)["\']?[^\]]*\]/i', $content, $m);
        return array_map('intval', $m[1] ?? array());
    }

    /** Removes blocks by name (also nested) and the given shortcodes; every other block stays as it was. */
    protected static function remove(string $html, array $blocks, array $shortcodes = array()): string {
        $pattern = $shortcodes ? '/\[(?:' . implode('|', array_map(static function ($s) { return preg_quote($s, '/'); }, $shortcodes)) . ')\b[^\]]*\](?:[^\[]*\[\/(?:' . implode('|', array_map(static function ($s) { return preg_quote($s, '/'); }, $shortcodes)) . ')\])?/i' : '';
        $filter = static function (array $list) use (&$filter, $blocks, $pattern): array {
            $clean = array();
            foreach ($list as $block) {
                if (in_array($block['blockName'], $blocks, true)) continue;
                if (!empty($block['innerBlocks'])) {
                    $children = $block['innerBlocks'];
                    $kept = array();
                    $offset = 0;
                    foreach ($block['innerContent'] as $part) {
                        if ($part === null) {
                            $child = $children[$offset++] ?? null;
                            if ($child && in_array($child['blockName'], $blocks, true)) continue;
                        }
                        $kept[] = $part;
                    }
                    $block['innerContent'] = $kept;
                    $block['innerBlocks'] = $filter(array_values(array_filter($children, static function ($c) use ($blocks) { return !in_array($c['blockName'], $blocks, true); })));
                }
                if ($pattern !== '') {
                    $block['innerHTML'] = (string) preg_replace($pattern, '', (string) $block['innerHTML']);
                    foreach ($block['innerContent'] ?? array() as $k => $s) if (is_string($s)) $block['innerContent'][$k] = (string) preg_replace($pattern, '', $s);
                }
                $clean[] = $block;
            }
            return $clean;
        };
        return serialize_blocks($filter(parse_blocks($html)));
    }

    /** Plain text from stored HTML: paragraphs and line breaks become new lines, entities decoded. */
    public static function plain($html): string {
        if (!is_scalar($html)) return '';
        $text = str_replace(array('</p>', '</li>', '<br>', '<br/>', '<br />'), "\n", (string) $html);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8')));
    }

    /** Minutes from a number of minutes. */
    public static function minutes($v): float {
        return is_scalar($v) && is_numeric($v) && (float) $v > 0 && (float) $v <= 10080 ? (float) $v : 0.0;
    }

    /** Minutes from "PT1H30M", "1 hour 30 minutes", "1:30", "90", "90 min", "1 godz. 30 min". */
    public static function duration($v): float {
        if (is_int($v) || is_float($v)) return self::minutes($v);
        if (!is_string($v)) return 0.0;
        $s = strtolower(trim($v));
        if ($s === '') return 0.0;
        if (is_numeric($s)) return self::minutes($s);
        if (preg_match('/^p(?:(\d+)d)?(?:t(?:(\d+(?:\.\d+)?)h)?(?:(\d+(?:\.\d+)?)m)?(?:(\d+(?:\.\d+)?)s)?)?$/', $s, $m)) {
            return self::minutes((float) ($m[1] ?? 0) * 1440 + (float) ($m[2] ?? 0) * 60 + (float) ($m[3] ?? 0) + (float) ($m[4] ?? 0) / 60);
        }
        if (preg_match('/^(\d+):(\d{2})$/', $s, $m)) return self::minutes((int) $m[1] * 60 + (int) $m[2]);
        $total = 0.0;
        $found = false;
        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(d(?:ay|ays|ni|zień|ag|agar)?|h(?:r|rs|our|ours|ours?)?|godz\w*|tim(?:me|mar)?|std\w*|stunde\w*|heure\w*|hora\w*|m(?:in\w*|inut\w*)?)\b/u', $s, $all, PREG_SET_ORDER)) {
            foreach ($all as $p) {
                $n = (float) str_replace(',', '.', $p[1]);
                $u = $p[2];
                $found = true;
                if ($u[0] === 'd') $total += $n * 1440;
                elseif ($u[0] === 'h' || strpos($u, 'godz') === 0 || strpos($u, 'tim') === 0 || strpos($u, 'std') === 0 || strpos($u, 'stunde') === 0 || strpos($u, 'heure') === 0 || strpos($u, 'hora') === 0) $total += $n * 60;
                else $total += $n;
            }
        }
        return $found ? self::minutes($total) : 0.0;
    }

    /** Servings number and unit from "4", "4 people", "Makes 12 buns", "4-6 portions". */
    public static function servings($v): array {
        if (is_array($v)) $v = reset($v);
        if (is_int($v) || is_float($v)) return array(self::minutes($v) ?: 0.0, '');
        $s = trim(self::plain($v));
        if (preg_match('/(\d+(?:[.,]\d+)?)(?:\s*[-–]\s*\d+(?:[.,]\d+)?)?\s*(.*)$/u', $s, $m)) {
            $n = (float) str_replace(',', '.', $m[1]);
            return array($n > 0 && $n <= 1000 ? $n : 0.0, mb_substr(trim($m[2]), 0, 80));
        }
        return array(0.0, '');
    }

    /** Words that count as units at the start of an ingredient line (besides the convertible ones). */
    const UNIT_WORDS = array(
        'pinch', 'clove', 'handful', 'splash', 'knob', 'spray', 'can', 'cans', 'tin', 'tins', 'package', 'packages', 'pkg', 'slice', 'slices', 'bunch', 'bunches', 'sprig', 'sprigs', 'stick', 'sticks', 'dash', 'jar', 'jars',
        'szklanka', 'szklanki', 'szklanek', 'puszka', 'puszki', 'puszek', 'opakowanie', 'opakowania', 'plaster', 'plastry', 'pęczek', 'pęczki', 'gałązka', 'gałązki', 'kostka', 'kostki', 'słoik', 'słoiki',
        'krm', 'st', 'förp', 'burk', 'paket', 'skiva', 'skivor', 'kvist', 'kvistar', 'el', 'tl', 'prise', 'bund', 'dose', 'scheibe', 'scheiben', 'zehe', 'zehen', 'becher',
        'c', 'cs', 'cc', 'càs', 'càc', 'pincée', 'gousse', 'gousses', 'tranche', 'tranches', 'boîte', 'cda', 'cdta', 'pizca', 'diente', 'dientes', 'lata', 'rebanada', 'taza', 'tazas',
    );

    /** Splits "250 g twarogu, rozgniecionego" into amount, unit, name and notes. Text that does not start with a number stays a name. */
    public static function line(string $text): array {
        $text = trim((string) preg_replace('/\s+/u', ' ', self::plain($text)));
        $out = array('amount' => '', 'unit' => '', 'name' => $text, 'notes' => '');
        if (preg_match('/^((?:\d+\s+\d+\/\d+|\d+\/\d+|\d+(?:[.,]\d+)?|[½¼¾⅓⅔⅛⅜⅝⅞]|\d+\s*[½¼¾⅓⅔⅛⅜⅝⅞])(?:\s*[-–]\s*(?:\d+(?:[.,]\d+)?|\d+\/\d+))?)\s*(.*)$/u', $text, $m)) {
            $out['amount'] = trim($m[1]);
            $rest = trim($m[2]);
            if (preg_match('/^([^\s\d]+\.?(?:\s(?:oz|ounces?))?)\s+(.+)$/u', $rest, $u)) {
                $word = rtrim(mb_strtolower($u[1]), '.');
                $key = Quantity::key($word);
                if (isset(Quantity::UNITS[$key]) || in_array($key, self::UNIT_WORDS, true) || in_array($word, self::UNIT_WORDS, true)) {
                    $out['unit'] = $u[1];
                    $rest = trim($u[2]);
                }
            } elseif (preg_match('/^(g|kg|ml|l|dl|cl|oz|lb)$/iu', $rest)) {
                $out['unit'] = $rest;
                $rest = '';
            }
            $out['name'] = $rest;
        }
        if (preg_match('/^(.+?)\s*\(([^()]{1,200})\)$/u', $out['name'], $n)) {
            $out['name'] = $n[1];
            $out['notes'] = $n[2];
        } elseif (preg_match('/^([^,]{1,200}),\s*(.{1,400})$/u', $out['name'], $n)) {
            $out['name'] = $n[1];
            $out['notes'] = $n[2];
        }
        if ($out['name'] === '') {
            $out['name'] = $out['unit'] !== '' ? $out['unit'] : $text;
            $out['unit'] = '';
        }
        return $out;
    }

    /**
     * Items from stored HTML lists, in order: headings become group titles, list items and paragraphs become items.
     * Plain text without tags is split into lines; a line ending with ":" is a heading.
     *
     * @return array<int, array{group: string, text: string, html: string}>
     */
    public static function html_items($html): array {
        if (!is_string($html) || trim($html) === '' || strlen($html) > 500000) return array();
        $out = array();
        $group = '';
        if (!preg_match('/<(?:li|p|h[1-6])\b/i', $html)) {
            foreach (preg_split('/\r\n|\r|\n/', self::plain($html)) as $line) {
                $line = trim((string) $line);
                if ($line === '') continue;
                if (substr($line, -1) === ':' && mb_strlen($line) <= 150) { $group = rtrim($line, ':'); continue; }
                $out[] = array('group' => $group, 'text' => $line, 'html' => '');
            }
            return $out;
        }
        preg_match_all('/<(h[1-6]|li|p)\b[^>]*>(.*?)<\/\1>/is', $html, $m, PREG_SET_ORDER);
        foreach ($m as $part) {
            $text = self::plain($part[2]);
            if ($text === '') continue;
            $tag = strtolower($part[1]);
            $only_strong = $tag === 'p' && preg_match('/^\s*<(strong|b)\b[^>]*>.*<\/\1>\s*:?\s*$/is', $part[2]);
            if ($tag[0] === 'h' || $only_strong) { $group = mb_substr(rtrim($text, ':'), 0, 150); continue; }
            $out[] = array('group' => $group, 'text' => $text, 'html' => trim($part[2]));
        }
        return $out;
    }

    /** Ingredient groups from items of html_items() or plain lines. */
    public static function groups_from(array $items): array {
        $groups = array();
        foreach ($items as $item) {
            $title = (string) $item['group'];
            $last = count($groups) - 1;
            if ($last < 0 || $groups[$last]['title'] !== $title) $groups[] = array('title' => $title, 'items' => array());
            $groups[count($groups) - 1]['items'][] = self::line($item['text']);
        }
        return $groups;
    }

    /** Method steps from items of html_items(). */
    public static function steps_from(array $items): array {
        $steps = array();
        foreach ($items as $item) $steps[] = array('group' => (string) $item['group'], 'title' => '', 'text' => $item['text'], 'html' => $item['html'], 'image' => 0);
        return $steps;
    }

    /** Attachment ID when it is an image in this site's media library. */
    public static function image($id): int {
        $id = is_scalar($id) ? absint($id) : 0;
        return $id && wp_attachment_is_image($id) ? $id : 0;
    }

    /** Term names of a taxonomy on a post, also when the plugin that registered it is inactive. */
    public static function term_names(int $post, string $taxonomy): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads terms of a taxonomy that may no longer be registered.
        $names = $wpdb->get_col($wpdb->prepare("SELECT t.name FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY t.name LIMIT 20", $post, $taxonomy));
        return array_values(array_filter(array_map(static function ($n) { return mb_substr(html_entity_decode((string) $n, ENT_QUOTES, 'UTF-8'), 0, 100); }, (array) $names)));
    }

    /** Names from a comma separated text ("Dinner, Lunch"). */
    public static function names($text): array {
        if (is_array($text)) $text = implode(',', array_filter($text, 'is_scalar'));
        if (!is_scalar($text)) return array();
        return array_values(array_filter(array_map(static function ($n) { return mb_substr(trim(self::plain($n)), 0, 100); }, explode(',', (string) $text))));
    }

    /** Rating keys other recipe plugins leave on comments (WPRM, Tasty/EasyRecipe, Cookbook, Simple Recipe Pro, Zip Recipes). */
    const COMMENT_KEYS = array('wprm-comment-rating', 'ERRating', 'cookbook_comment_rating', 'recipe_rating', 'zrdn_post_recipe_rating');

    /** Comment IDs with a numeric rating 1–5 in one of the comment meta keys (the first key with a value wins). */
    protected static function comment_ratings(int $post, $keys): array {
        $out = array();
        foreach ((array) $keys as $key) {
            foreach (get_comments(array('post_id' => $post, 'meta_key' => $key, 'status' => 'all', 'number' => 2000)) as $c) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one post.
                if (isset($out[(int) $c->comment_ID])) continue;
                $score = (int) round((float) get_comment_meta((int) $c->comment_ID, $key, true));
                if ($score >= 1 && $score <= 5) $out[(int) $c->comment_ID] = $score;
            }
        }
        return $out;
    }
}
