<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Export and import of recipes as a file: JSON keeps everything a card holds (for backups and moving sites),
 * CSV is one recipe per row for spreadsheets. Imported recipes are new posts (drafts by default) and every
 * import can be undone (its recipes go to the trash).
 */
final class Transfer {
    const FORMAT = 'pms-pretty-recipes';
    const BATCH = '_pmsrp_import_batch';
    const BATCHES = 'pmsrp_import_batches';
    const MAX_BYTES = 10485760;
    const MAX_RECIPES = 500;
    const COLUMNS = array('title', 'summary', 'servings', 'servings_unit', 'prep', 'cook', 'rest', 'difficulty', 'ingredients', 'steps', 'notes', 'dish', 'cuisine', 'diet', 'image', 'video');

    public static function boot(): void {
        add_action('admin_post_pmsrp_export', array(__CLASS__, 'handle_export'));
        add_action('admin_post_pmsrp_transfer_import', array(__CLASS__, 'handle_import'));
        add_action('admin_post_pmsrp_transfer_undo', array(__CLASS__, 'handle_undo'));
    }

    private static function names(int $id, string $taxonomy): array {
        $names = wp_get_object_terms($id, $taxonomy, array('fields' => 'names'));
        return is_wp_error($names) ? array() : array_values($names);
    }

    private static function url(int $attachment): string {
        return $attachment ? (string) wp_get_attachment_url($attachment) : '';
    }

    /** One recipe in the neutral shape (see Import_Source) plus post fields. */
    public static function record(int $id): array {
        $post = get_post($id);
        $card = Model::get($id);
        $groups = array();
        foreach ($card['groups'] as $g) {
            $items = array();
            foreach ($g['items'] as $i) {
                $term = $i['ingredient_ids'] ? get_term((int) $i['ingredient_ids'][0], Ingredients::TAXONOMY) : null;
                $items[] = array('amount' => $i['amount'], 'unit' => $i['unit'], 'name' => $i['name'], 'notes' => $i['notes'], 'optional' => (bool) $i['optional'], 'library' => $term && !is_wp_error($term) ? $term->name : '');
            }
            $groups[] = array('title' => $g['title'], 'items' => $items);
        }
        $steps = array();
        foreach ($card['steps'] as $s) $steps[] = array('group' => $s['group'], 'title' => $s['title'], 'text' => $s['text'], 'html' => $s['html'], 'timer' => $s['timer'], 'tip' => $s['tip'], 'image' => self::url((int) $s['image']));
        $ratings = array();
        foreach (get_comments(array('post_id' => $id, 'type' => Ratings::TYPE, 'status' => 'approve', 'number' => 500)) as $c) {
            $score = (int) get_comment_meta((int) $c->comment_ID, Ratings::SCORE, true);
            if ($score >= 1 && $score <= 5) $ratings[] = array('name' => $c->comment_author, 'score' => $score, 'text' => $c->comment_content, 'date' => $c->comment_date_gmt);
        }
        return array(
            'title' => $post->post_title, 'slug' => $post->post_name, 'status' => $post->post_status, 'date' => $post->post_date_gmt, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt,
            'image' => self::url((int) get_post_thumbnail_id($id)),
            'terms' => array('pmsrp_dish' => self::names($id, 'pmsrp_dish'), 'pmsrp_cuisine' => self::names($id, 'pmsrp_cuisine'), 'pmsrp_diet' => self::names($id, 'pmsrp_diet')),
            'recipe' => array(
                'servings' => $card['servings'], 'servings_unit' => $card['servings_unit'], 'prep' => $card['prep'], 'cook' => $card['cook'], 'rest' => $card['rest'],
                'units' => $card['unit_system'] === 'unspecified' ? '' : $card['unit_system'], 'difficulty' => $card['difficulty'], 'summary' => $card['summary'], 'notes' => $card['notes'], 'video' => $card['video'],
                'nutrition_rows' => $card['nutrition'], 'nutrition_reference' => $card['nutrition_reference'], 'faq' => $card['faq'], 'equipment' => $card['equipment'],
                'groups' => $groups, 'steps' => $steps,
            ),
            'ratings' => $ratings,
        );
    }

    private static function ids(): array {
        return array_map('intval', get_posts(array('post_type' => Content::TYPE, 'post_status' => array('publish', 'draft', 'pending', 'private', 'future'), 'numberposts' => 5000, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'ASC')));
    }

    public static function export_json(): string {
        $recipes = array();
        foreach (self::ids() as $id) $recipes[] = self::record($id);
        return (string) wp_json_encode(array('format' => self::FORMAT, 'version' => 1, 'exported' => gmdate('c'), 'site' => home_url('/'), 'recipes' => $recipes), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** Lines for the CSV ingredient and step cells: "# Group" starts a group. */
    private static function lines(array $groups, string $key, callable $text): string {
        $out = array();
        $title = '';
        foreach ($groups as $g) {
            if ($g['title'] !== $title && $g['title'] !== '') $out[] = '# ' . $g['title'];
            $title = $g['title'];
            foreach ($g[$key] as $item) $out[] = $text($item);
        }
        return implode("\n", $out);
    }

    /** Spreadsheet programs run cells that start with = + - @ as formulas; such cells get a leading apostrophe. */
    private static function cell($value): string {
        $value = is_scalar($value) ? (string) $value : '';
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /** One CSV line (RFC 4180 quoting). */
    private static function csv_line(array $cells, string $sep = ','): string {
        $out = array();
        foreach ($cells as $cell) {
            $cell = (string) $cell;
            $out[] = preg_match('/[' . preg_quote($sep, '/') . '"\r\n]/', $cell) ? '"' . str_replace('"', '""', $cell) . '"' : $cell;
        }
        return implode($sep, $out) . "\r\n";
    }

    /** Rows of a CSV text: quoted cells may hold separators, quotes ("") and line breaks. */
    public static function csv_rows(string $text, string $sep): array {
        $rows = array();
        $row = array();
        $cell = '';
        $quoted = false;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quoted) {
                if ($c === '"') {
                    if ($i + 1 < $len && $text[$i + 1] === '"') { $cell .= '"'; $i++; }
                    else $quoted = false;
                } else {
                    $cell .= $c;
                }
                continue;
            }
            if ($c === '"' && $cell === '') { $quoted = true; continue; }
            if ($c === $sep) { $row[] = $cell; $cell = ''; continue; }
            if ($c === "\r") continue;
            if ($c === "\n") {
                $row[] = $cell;
                $rows[] = $row;
                $row = array();
                $cell = '';
                if (count($rows) > self::MAX_RECIPES + 1) break;
                continue;
            }
            $cell .= $c;
        }
        if ($cell !== '' || $row) { $row[] = $cell; $rows[] = $row; }
        return $rows;
    }

    public static function export_csv(): string {
        $csv = self::csv_line(self::COLUMNS);
        foreach (self::ids() as $id) {
            $r = self::record($id);
            $c = $r['recipe'];
            $steps = array();
            foreach (Model::method_groups(Model::get($id)['steps']) as $g) $steps[] = array('title' => $g['title'], 'steps' => $g['steps']);
            $row = array(
                $r['title'], $c['summary'], $c['servings'], $c['servings_unit'], $c['prep'], $c['cook'], $c['rest'], $c['difficulty'],
                self::lines($c['groups'], 'items', static function ($i) { return trim($i['amount'] . ' ' . $i['unit'] . ' ' . $i['name'] . ($i['notes'] !== '' ? ', ' . $i['notes'] : '')); }),
                self::lines($steps, 'steps', static function ($s) { return str_replace("\n", ' ', $s['text']); }),
                Import_Source::plain($c['notes']), implode(', ', $r['terms']['pmsrp_dish']), implode(', ', $r['terms']['pmsrp_cuisine']), implode(', ', $r['terms']['pmsrp_diet']), $r['image'], $c['video'],
            );
            $csv .= self::csv_line(array_map(array(__CLASS__, 'cell'), $row));
        }
        return "\xEF\xBB\xBF" . $csv;
    }

    public static function handle_export(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_export');
        $csv = isset($_POST['format']) && $_POST['format'] === 'csv';
        $body = $csv ? self::export_csv() : self::export_json();
        nocache_headers();
        header('Content-Type: ' . ($csv ? 'text/csv' : 'application/json') . '; charset=utf-8');
        header('Content-Disposition: attachment; filename="recipes-' . gmdate('Y-m-d') . ($csv ? '.csv' : '.json') . '"');
        header('X-Content-Type-Options: nosniff');
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- file download, not HTML.
        exit;
    }

    /** Recipes from a CSV text (comma or semicolon; header row with the COLUMNS names). */
    public static function parse_csv(string $text): array {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $first = strtok($text, "\n");
        $sep = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : ',';
        $rows = self::csv_rows($text, $sep);
        $head = array_map(static function ($h) { return strtolower(trim((string) $h)); }, (array) array_shift($rows));
        $out = array();
        foreach ($rows as $row) {
            if (count($out) > self::MAX_RECIPES) break;
            if ($row === array('')) continue;
            $v = array();
            foreach ($head as $k => $name) $v[$name] = (string) preg_replace("/^'(?=[=+\-@])/", '', trim((string) ($row[$k] ?? '')));
            if (($v['title'] ?? '') === '') continue;
            $split = static function (string $cell, bool $ingredients): array {
                $groups = array();
                $title = '';
                foreach (preg_split('/\r\n|\r|\n/', $cell) as $line) {
                    $line = trim((string) $line);
                    if ($line === '') continue;
                    if (strpos($line, '#') === 0) { $title = trim(ltrim($line, '#')); continue; }
                    if ($ingredients) {
                        $last = count($groups) - 1;
                        if ($last < 0 || $groups[$last]['title'] !== $title) $groups[] = array('title' => $title, 'items' => array());
                        $groups[count($groups) - 1]['items'][] = Import_Source::line($line);
                    } else {
                        $groups[] = array('group' => $title, 'title' => '', 'text' => $line, 'html' => '', 'image' => '');
                    }
                }
                return $groups;
            };
            $out[] = array(
                'title' => $v['title'], 'status' => 'draft', 'content' => '', 'image' => $v['image'] ?? '',
                'terms' => array('pmsrp_dish' => Import_Source::names($v['dish'] ?? ''), 'pmsrp_cuisine' => Import_Source::names($v['cuisine'] ?? ''), 'pmsrp_diet' => Import_Source::names($v['diet'] ?? '')),
                'recipe' => array(
                    'servings' => (float) str_replace(',', '.', $v['servings'] ?? '0'), 'servings_unit' => $v['servings_unit'] ?? '', 'prep' => Import_Source::duration($v['prep'] ?? ''), 'cook' => Import_Source::duration($v['cook'] ?? ''), 'rest' => Import_Source::duration($v['rest'] ?? ''),
                    'difficulty' => $v['difficulty'] ?? '', 'summary' => $v['summary'] ?? '', 'notes' => isset($v['notes']) && $v['notes'] !== '' ? wpautop(esc_html($v['notes'])) : '', 'video' => $v['video'] ?? '',
                    'groups' => $split($v['ingredients'] ?? '', true), 'steps' => $split($v['steps'] ?? '', false),
                ),
                'ratings' => array(),
            );
        }
        return $out;
    }

    /** Recipes from a file of this plugin (JSON) or a spreadsheet (CSV); null when the file is not recognised. */
    public static function parse(string $text): ?array {
        $trimmed = ltrim((string) preg_replace('/^\xEF\xBB\xBF/', '', $text));
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $data = json_decode($trimmed, true, 64);
            if (!is_array($data) || ($data['format'] ?? '') !== self::FORMAT || !is_array($data['recipes'] ?? null)) return null;
            return array_values(array_filter($data['recipes'], 'is_array'));
        }
        $first = strtolower((string) strtok($trimmed, "\n"));
        return strpos($first, 'title') !== false ? self::parse_csv($text) : null;
    }

    /** Attachment for a picture address: from this site's library, or downloaded when allowed. */
    private static function picture($url, bool $download, int $post): int {
        if (!is_string($url) || $url === '' || !preg_match('~^https?://~i', $url)) return 0;
        if (Import_Page::local_url($url) !== '') {
            $id = attachment_url_to_postid($url);
            if ($id) return Import_Source::image($id);
        }
        if (!$download) return 0;
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $id = media_sideload_image(esc_url_raw($url), $post, null, 'id');
        return is_wp_error($id) ? 0 : Import_Source::image($id);
    }

    /**
     * Creates the recipes. Options: drafts (bool), skip (skip titles that exist), download (pictures from other sites).
     *
     * @return array{created: int, skipped: string[], failed: string[], batch: string}
     */
    public static function import(array $recipes, array $options): array {
        $result = array('created' => 0, 'skipped' => array(), 'failed' => array(), 'batch' => 'b' . gmdate('YmdHis') . wp_generate_password(6, false, false));
        if (!current_user_can('manage_options')) return $result;
        foreach (array_slice($recipes, 0, self::MAX_RECIPES) as $n => $item) {
            $title = mb_substr(Import_Source::plain($item['title'] ?? ''), 0, 200);
            if ($title === '' || !is_array($item['recipe'] ?? null)) { $result['failed'][] = '#' . ($n + 1); continue; }
            if (!empty($options['skip'])) {
                $same = get_posts(array('post_type' => Content::TYPE, 'title' => $title, 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids'));
                if ($same) { $result['skipped'][] = $title; continue; }
            }
            $status = !empty($options['drafts']) ? 'draft' : (in_array($item['status'] ?? '', array('publish', 'draft', 'pending', 'private'), true) ? $item['status'] : 'draft');
            // A file may come from another site, so its content is always filtered, also for administrators.
            $content = wp_kses_post(is_string($item['content'] ?? null) ? $item['content'] : '');
            $id = wp_insert_post(wp_slash(array('post_type' => Content::TYPE, 'post_status' => 'draft', 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => wp_strip_all_tags(is_string($item['excerpt'] ?? null) ? $item['excerpt'] : ''))), true);
            if (is_wp_error($id)) { $result['failed'][] = $title; continue; }
            $id = (int) $id;
            $r = $item['recipe'];
            foreach ($r['steps'] ?? array() as $k => $step) if (is_array($step)) $r['steps'][$k]['image'] = self::picture($step['image'] ?? '', !empty($options['download']), $id);
            $plan = Import::build($r, '', 'imp-file-' . $id . '-', array('issues' => array(), 'warnings' => array(), 'data' => Model::defaults(), 'rows' => array(), 'units' => '', 'terms' => array()));
            if (!$plan['issues']) {
                // Keep the library ingredient the recipe was linked to in the exported file.
                $n2 = 0;
                foreach ($r['groups'] ?? array() as $g) foreach (is_array($g['items'] ?? null) ? $g['items'] : array() as $i) {
                    if (!is_array($i) || Import_Source::plain($i['name'] ?? '') === '') continue;
                    $library = is_string($i['library'] ?? null) ? trim($i['library']) : '';
                    if ($library !== '' && isset($plan['rows'][$n2])) {
                        $term = Ingredients::resolve(mb_substr($library, 0, 200), true);
                        if (!is_wp_error($term)) $plan['rows'][$n2]['library'] = $term;
                    }
                    $n2++;
                }
            }
            $created = array();
            $data = $plan['issues'] ? new \WP_Error('pmsrp_file', implode(' ', $plan['issues'])) : Import::bind($plan['data'], $plan['rows'], $created);
            if (is_wp_error($data) || !Model::save($id, $data)) {
                wp_delete_post($id, true);
                $result['failed'][] = $title . (is_wp_error($data) ? ' — ' . $data->get_error_message() : '');
                continue;
            }
            $image = self::picture($item['image'] ?? '', !empty($options['download']), $id);
            if ($image) set_post_thumbnail($id, $image);
            foreach (array('pmsrp_dish', 'pmsrp_cuisine', 'pmsrp_diet') as $taxonomy) {
                $ids = array();
                foreach (array_slice(Import_Source::names($item['terms'][$taxonomy] ?? array()), 0, Classification::MAX_TERMS) as $name) {
                    $term = term_exists($name, $taxonomy);
                    if (!$term) $term = wp_insert_term($name, $taxonomy);
                    if (!is_wp_error($term)) $ids[] = (int) $term['term_id'];
                }
                if ($ids) wp_set_object_terms($id, $ids, $taxonomy);
            }
            foreach (array_slice(is_array($item['ratings'] ?? null) ? $item['ratings'] : array(), 0, 500) as $rating) {
                $score = is_array($rating) ? (int) ($rating['score'] ?? 0) : 0;
                if ($score < 1 || $score > 5) continue;
                $comment = wp_insert_comment(wp_slash(array('comment_post_ID' => $id, 'comment_author' => mb_substr(Import_Source::plain($rating['name'] ?? ''), 0, 100), 'comment_content' => mb_substr(Import_Source::plain($rating['text'] ?? ''), 0, 5000), 'comment_type' => Ratings::TYPE, 'comment_approved' => 1)));
                if ($comment) add_comment_meta((int) $comment, Ratings::SCORE, $score);
            }
            if ($status !== 'draft') wp_update_post(array('ID' => $id, 'post_status' => $status));
            update_post_meta($id, self::BATCH, $result['batch']);
            $result['created']++;
        }
        Ratings::flush();
        if ($result['created']) {
            $batches = get_option(self::BATCHES, array());
            $batches = is_array($batches) ? array_slice($batches, -9, 9, true) : array();
            $batches[$result['batch']] = array('time' => time(), 'count' => $result['created']);
            update_option(self::BATCHES, $batches, false);
        }
        return $result;
    }

    /** Moves the recipes of one import to the trash. */
    public static function undo(string $batch): int {
        if (!current_user_can('manage_options') || !preg_match('/^b\d{14}[A-Za-z0-9]{6}$/', $batch)) return 0;
        $ids = get_posts(array('post_type' => Content::TYPE, 'post_status' => 'any', 'numberposts' => self::MAX_RECIPES, 'fields' => 'ids', 'meta_key' => self::BATCH, 'meta_value' => $batch)); // phpcs:ignore WordPress.DB.SlowDBQuery -- one import batch.
        $n = 0;
        foreach ($ids as $id) if (current_user_can('delete_post', $id) && wp_trash_post((int) $id)) $n++;
        $batches = get_option(self::BATCHES, array());
        if (is_array($batches)) { unset($batches[$batch]); update_option(self::BATCHES, $batches, false); }
        return $n;
    }

    private static function back(array $args): void {
        wp_safe_redirect(add_query_arg($args, Admin::url('import')));
        exit;
    }

    public static function handle_import(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_transfer_import');
        $file = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the temporary path and size are used.
        $tmp = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
        if ($tmp === '' || !is_uploaded_file($tmp) || (int) ($file['size'] ?? 0) > self::MAX_BYTES) self::back(array('pmsrp_file' => 'invalid'));
        $recipes = self::parse((string) file_get_contents($tmp));
        if ($recipes === null || !$recipes) self::back(array('pmsrp_file' => 'invalid'));
        $result = self::import($recipes, array('drafts' => !empty($_POST['drafts']), 'skip' => !empty($_POST['skip']), 'download' => !empty($_POST['download'])));
        set_transient('pmsrp_file_result_' . get_current_user_id(), $result, 600);
        self::back(array('pmsrp_file' => 'done'));
    }

    public static function handle_undo(): void {
        if (!current_user_can('manage_options')) wp_die(esc_html__('You are not allowed to manage PMS Pretty Recipes.', 'pms-pretty-recipes'), '', array('response' => 403));
        check_admin_referer('pmsrp_transfer_undo');
        $batch = isset($_POST['batch']) && is_string($_POST['batch']) ? sanitize_text_field(wp_unslash($_POST['batch'])) : '';
        self::back(array('pmsrp_file' => 'undone', 'count' => self::undo($batch)));
    }

    /** Export and import section of the Import tab. */
    public static function render(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result notices.
        $state = isset($_GET['pmsrp_file']) && is_string($_GET['pmsrp_file']) ? sanitize_key(wp_unslash($_GET['pmsrp_file'])) : '';
        if ($state === 'invalid') echo '<div class="notice notice-error"><p>' . esc_html__('The file was not recognised. Use a JSON file exported by PMS Pretty Recipes or a CSV file with the columns listed below.', 'pms-pretty-recipes') . '</p></div>';
        if ($state === 'undone') {
            $count = isset($_GET['count']) ? absint($_GET['count']) : 0;
            /* translators: %d: number of recipes */
            echo '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('%d recipe moved to the trash.', '%d recipes moved to the trash.', $count, 'pms-pretty-recipes'), $count)) . '</p></div>';
        }
        // phpcs:enable
        if ($state === 'done') {
            $r = get_transient('pmsrp_file_result_' . get_current_user_id());
            delete_transient('pmsrp_file_result_' . get_current_user_id());
            if (is_array($r)) {
                /* translators: %d: number of recipes */
                echo '<div class="notice notice-success"><p>' . esc_html(sprintf(_n('%d recipe imported.', '%d recipes imported.', (int) $r['created'], 'pms-pretty-recipes'), (int) $r['created']));
                /* translators: %s: recipe titles */
                if ($r['skipped']) echo ' ' . esc_html(sprintf(__('Skipped because they already exist: %s', 'pms-pretty-recipes'), implode(', ', array_slice($r['skipped'], 0, 20))));
                echo '</p>';
                /* translators: %s: recipe titles and reasons */
                if ($r['failed']) echo '<p>' . esc_html(sprintf(__('Not imported: %s', 'pms-pretty-recipes'), implode('; ', array_slice($r['failed'], 0, 20)))) . '</p>';
                echo '</div>';
            }
        }
        echo '<section class="pmsrp-card"><h3>' . esc_html__('Export and import a file', 'pms-pretty-recipes') . '</h3>';
        echo '<p>' . esc_html__('JSON keeps everything on the recipe cards and is best for backups and moving to another site. CSV opens in a spreadsheet.', 'pms-pretty-recipes') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="pmsrp-inline-form">';
        wp_nonce_field('pmsrp_export');
        echo '<input type="hidden" name="action" value="pmsrp_export"><button class="button" name="format" value="json">' . esc_html__('Export JSON', 'pms-pretty-recipes') . '</button> <button class="button" name="format" value="csv">' . esc_html__('Export CSV', 'pms-pretty-recipes') . '</button></form>';
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('pmsrp_transfer_import');
        echo '<input type="hidden" name="action" value="pmsrp_transfer_import">';
        echo '<p><label for="pmsrp-transfer-file"><strong>' . esc_html__('File to import', 'pms-pretty-recipes') . '</strong></label><br><span class="pmsrp-file" data-pmsrp-file><input type="file" id="pmsrp-transfer-file" name="file" accept=".json,.csv,application/json,text/csv" required><label for="pmsrp-transfer-file" class="button">' . esc_html__('Choose a file', 'pms-pretty-recipes') . '</label><span class="pmsrp-file__name" data-pmsrp-file-name data-empty="' . esc_attr__('No file chosen', 'pms-pretty-recipes') . '">' . esc_html__('No file chosen', 'pms-pretty-recipes') . '</span></span><br>';
        /* translators: %s: list of column names */
        echo '<span class="description">' . esc_html(sprintf(__('CSV: first row with the columns %s. Ingredients and steps one per line; a line starting with # is a group title. Comma or semicolon.', 'pms-pretty-recipes'), implode(', ', self::COLUMNS))) . '</span></p>';
        echo '<p><label class="pmsrp-check"><input type="checkbox" name="drafts" value="1" checked> ' . esc_html__('Import as drafts', 'pms-pretty-recipes') . '</label><br><label class="pmsrp-check"><input type="checkbox" name="skip" value="1" checked> ' . esc_html__('Skip recipes whose title already exists', 'pms-pretty-recipes') . '</label><br><label class="pmsrp-check"><input type="checkbox" name="download" value="1"> ' . esc_html__('Download pictures from other sites', 'pms-pretty-recipes') . '</label></p>';
        submit_button(__('Import file', 'pms-pretty-recipes'), 'secondary', 'submit', false);
        echo '</form>';
        $batches = get_option(self::BATCHES, array());
        if (is_array($batches) && $batches) {
            echo '<h4>' . esc_html__('Recent imports', 'pms-pretty-recipes') . '</h4><table class="widefat striped pmsrp-table"><tbody>';
            foreach (array_reverse($batches, true) as $batch => $info) {
                /* translators: 1: date, 2: number of recipes */
                echo '<tr><td>' . esc_html(sprintf(_n('%1$s — %2$d recipe', '%1$s — %2$d recipes', (int) ($info['count'] ?? 0), 'pms-pretty-recipes'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) ($info['time'] ?? 0)), (int) ($info['count'] ?? 0))) . '</td><td><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('pmsrp_transfer_undo');
                echo '<input type="hidden" name="action" value="pmsrp_transfer_undo"><input type="hidden" name="batch" value="' . esc_attr((string) $batch) . '"><button class="button" type="submit">' . esc_html__('Undo import', 'pms-pretty-recipes') . '</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</section>';
    }
}
