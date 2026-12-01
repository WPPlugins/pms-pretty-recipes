<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Star ratings stored as native WordPress comments (type pmsrp_rating) with moderation, duplicate, flood and
 * disallowed-word checks from core. Only approved ratings count. E-mail addresses never leave the comment record.
 */
final class Ratings {
    const TYPE = 'pmsrp_rating';
    const SCORE = '_pmsrp_score';
    const TAGS = '_pmsrp_tags';
    const LIMIT = 10;
    const WINDOW = 600;
    const PER_PAGE = 4;
    const PAGE_PARAM = 'pmsrp_rp';
    /** Score and tags from the WordPress comment form, kept between preprocess_comment and wp_insert_comment. */
    private static $pending = null;

    /** @var array<int, array> per-request summaries */
    private static $cache = array();

    public static function flush(): void {
        self::$cache = array();
    }

    public static function tags(): array {
        return array(
            'as-written' => __('Made it as written', 'pms-pretty-recipes'),
            'adapted' => __('Made it with changes', 'pms-pretty-recipes'),
            'again' => __('Would make it again', 'pms-pretty-recipes'),
        );
    }

    public static function boot(): void {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_filter('comments_template_query_args', array(__CLASS__, 'hide_from_theme'));
        add_action('pre_get_comments', array(__CLASS__, 'hide_from_blocks'));
        add_filter('get_comments_number', array(__CLASS__, 'theme_count'), 10, 2);
        add_filter('admin_comment_types_dropdown', array(__CLASS__, 'admin_type'));
        foreach (array('wp_insert_comment', 'wp_set_comment_status', 'edit_comment', 'deleted_comment') as $hook) add_action($hook, array(__CLASS__, 'flush'));
        // WordPress comment form mode: stars and tags ride along with an ordinary comment (social login plugins keep working).
        add_filter('preprocess_comment', array(__CLASS__, 'from_comment_form'), 5);
        add_action('wp_insert_comment', array(__CLASS__, 'store_pending'), 5, 2);
    }

    /** “pms”: the card's own form (no reload). “wordpress”: the WordPress comment form, so social login plugins work. */
    public static function mode(): string {
        return (Plugin::settings()['review_form'] ?? 'pms') === 'wordpress' ? 'wordpress' : 'pms';
    }

    public static function routes(): void {
        register_rest_route(Rest::NS, '/recipes/(?P<id>\d+)/reviews', array(
            'methods' => 'GET',
            'callback' => array(__CLASS__, 'page'),
            'permission_callback' => '__return_true',
            'args' => array('page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1)),
        ));
        register_rest_route(Rest::NS, '/recipes/(?P<id>\d+)/rating', array(
            'methods' => 'POST',
            'callback' => array(__CLASS__, 'save'),
            'permission_callback' => array(__CLASS__, 'permission'),
        ));
    }

    /** Ratings are shown in the recipe card; the theme's comment list keeps only ordinary comments. */
    public static function hide_from_theme(array $args): array {
        if (get_post_type((int) ($args['post_id'] ?? 0)) !== Content::TYPE) return $args;
        $args['type__not_in'] = array_merge((array) ($args['type__not_in'] ?? array()), array(self::TYPE));
        return $args;
    }

    /** Block themes query comments directly (Comments block); keep ratings out unless a query asks for them. */
    public static function hide_from_blocks(\WP_Comment_Query $query): void {
        $v = $query->query_vars;
        if (is_admin() || !empty($v['type']) || !empty($v['type__in']) || !empty($v['count'])) return;
        $post = (int) ($v['post_id'] ?? 0);
        if (!$post || get_post_type($post) !== Content::TYPE) return;
        $query->query_vars['type__not_in'] = array_merge((array) ($v['type__not_in'] ?? array()), array(self::TYPE));
    }

    public static function theme_count($count, $post_id) {
        if (is_admin() || get_post_type((int) $post_id) !== Content::TYPE) return $count;
        return max(0, (int) $count - self::summary((int) $post_id)['count']);
    }

    public static function admin_type(array $types): array {
        $types[self::TYPE] = __('Recipe ratings', 'pms-pretty-recipes');
        return $types;
    }

    private static function same_origin(\WP_REST_Request $request, bool $required): bool {
        $origin = $request->get_header('origin');
        if (!$origin) return !$required;
        $actual = wp_parse_url($origin);
        $expected = wp_parse_url(home_url());
        if (!is_array($actual) || !is_array($expected) || isset($actual['user']) || isset($actual['pass']) || !empty($actual['query']) || !empty($actual['fragment']) || !empty($actual['path'])) return false;
        $port = static function (array $u): int { return (int) ($u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80)); };
        return ($actual['scheme'] ?? '') === ($expected['scheme'] ?? '') && strtolower($actual['host'] ?? '') === strtolower($expected['host'] ?? '') && $port($actual) === $port($expected);
    }

    /** Readers may rate and review recipes (setting, on by default). */
    public static function enabled(): bool {
        return Plugin::settings()['ratings'] !== false;
    }

    /** @return true|\WP_Error */
    public static function permission(\WP_REST_Request $request) {
        if (!self::enabled()) return new \WP_Error('pmsrp_rating_closed', __('This recipe is not accepting ratings.', 'pms-pretty-recipes'), array('status' => 403));
        if (is_user_logged_in()) {
            return current_user_can('read') && self::same_origin($request, false) ? true : new \WP_Error('pmsrp_rating_permission', __('This review cannot be submitted.', 'pms-pretty-recipes'), array('status' => 403));
        }
        // REST drops a cookie session sent without its nonce. Never let a signed-in visitor write as a guest.
        if (isset($_COOKIE[LOGGED_IN_COOKIE]) && is_string($_COOKIE[LOGGED_IN_COOKIE]) && wp_validate_auth_cookie(sanitize_text_field(wp_unslash($_COOKIE[LOGGED_IN_COOKIE])), 'logged_in')) {
            return new \WP_Error('pmsrp_rating_nonce', __('Refresh the page and try again.', 'pms-pretty-recipes'), array('status' => 403));
        }
        if (!self::same_origin($request, true)) return new \WP_Error('pmsrp_rating_origin', __('Submit the review from this website.', 'pms-pretty-recipes'), array('status' => 403));
        if (get_option('comment_registration')) return new \WP_Error('pmsrp_rating_login', __('Sign in to leave a review.', 'pms-pretty-recipes'), array('status' => 403));
        return true;
    }

    private static function actor_key(int $id, int $user): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        return $user ? 'u' . $user : 'g' . hash_hmac('sha256', $ip . '|' . $id, wp_salt('nonce'));
    }

    /** Fixed window counter; at most LIMIT attempts per actor (account, or keyed IP + recipe) in WINDOW seconds. */
    private static function allow(string $actor): bool {
        $key = 'pmsrp_rl_' . substr(hash('sha256', $actor), 0, 32);
        $count = (int) get_transient($key);
        if ($count >= self::LIMIT) return false;
        set_transient($key, $count + 1, self::WINDOW);
        return true;
    }

    /** Short-lived lock row (works on MySQL and SQLite): add_option fails when the row already exists. */
    private static function lock(string $name): bool {
        $option = 'pmsrp_lock_' . substr(hash('sha256', $name), 0, 40);
        $held = get_option($option);
        if ($held && (int) $held < time() - 30) delete_option($option);
        return add_option($option, (string) time(), '', false);
    }

    private static function unlock(string $name): void {
        delete_option('pmsrp_lock_' . substr(hash('sha256', $name), 0, 40));
    }

    public static function save(\WP_REST_Request $request) {
        $id = (int) $request['id'];
        $score = $request->get_param('score');
        $body = $request->get_param('body');
        $tags = $request->get_param('tags') ?? array();
        if (is_string($score) && ctype_digit($score)) $score = (int) $score;
        $allowed = self::tags();
        if (!is_int($score) || $score < 1 || $score > 5 || !is_string($body) || trim($body) === '' || mb_strlen($body) > 3000 || !is_array($tags) || count($tags) > 3) {
            return new \WP_Error('pmsrp_rating_input', __('Choose a rating and write a short comment.', 'pms-pretty-recipes'), array('status' => 400));
        }
        foreach ($tags as $tag) if (!is_string($tag) || !isset($allowed[$tag])) return new \WP_Error('pmsrp_rating_input', __('Choose a rating and write a short comment.', 'pms-pretty-recipes'), array('status' => 400));
        if (!Model::available($id) || !comments_open($id)) return new \WP_Error('pmsrp_rating_closed', __('This recipe is not accepting ratings.', 'pms-pretty-recipes'), array('status' => 404));
        $user = get_current_user_id();
        $name = '';
        $email = '';
        if (!$user) {
            $name = $request->get_param('name') ?? '';
            $email = $request->get_param('email') ?? '';
            if (!is_string($name) || !is_string($email) || mb_strlen($name) > 200 || strlen($email) > 100) return new \WP_Error('pmsrp_rating_identity', __('Enter a valid name and e-mail address.', 'pms-pretty-recipes'), array('status' => 400));
            $name = sanitize_text_field($name);
            $email = trim($email);
            if (($email !== '' && !is_email($email)) || (get_option('require_name_email') && ($name === '' || $email === ''))) return new \WP_Error('pmsrp_rating_identity', __('Enter your name and a valid e-mail address.', 'pms-pretty-recipes'), array('status' => 400));
        }
        if (!self::allow(self::actor_key($id, $user))) return new \WP_Error('pmsrp_rating_limit', __('Please try again later.', 'pms-pretty-recipes'), array('status' => 429));
        $who = $user ? 'user-' . $user : 'guest-' . hash_hmac('sha256', $email !== '' ? mb_strtolower($email) : self::actor_key($id, 0) . $name, wp_salt('nonce'));
        $lock = $id . ':' . $who;
        if (!self::lock($lock)) return new \WP_Error('pmsrp_rating_busy', __('Please try again.', 'pms-pretty-recipes'), array('status' => 503));
        $tags = array_values(array_unique($tags));
        $filter = static function ($data) use ($id, $score, $tags) {
            if ((int) ($data['comment_post_ID'] ?? 0) === $id) {
                $data['comment_type'] = self::TYPE;
                $data['comment_meta'] = array(self::SCORE => $score, self::TAGS => $tags);
            }
            return $data;
        };
        $empty = static function () { return ''; };
        $no = static function () { return false; };
        try {
            $existing = array('post_id' => $id, 'type' => self::TYPE, 'status' => 'all', 'number' => 1, 'count' => true);
            if ($user) $existing['user_id'] = $user;
            elseif ($email !== '') $existing['author_email'] = $email;
            if (($user || $email !== '') && get_comments($existing)) return new \WP_Error('pmsrp_rating_duplicate', __('You have already rated this recipe.', 'pms-pretty-recipes'), array('status' => 409));
            add_filter('preprocess_comment', $filter, 99);
            add_filter('pre_comment_user_ip', $empty, 99);
            add_filter('pre_comment_user_agent', $empty, 99);
            add_filter('notify_moderator', $no, 99);
            add_filter('notify_post_author', $no, 99);
            $comment = wp_handle_comment_submission(array('comment_post_ID' => $id, 'author' => $name, 'email' => $email, 'url' => '', 'comment' => sanitize_textarea_field($body), 'comment_parent' => 0));
            if (is_wp_error($comment)) {
                $status = $comment->get_error_data();
                return new \WP_Error('pmsrp_rating_comment', wp_strip_all_tags($comment->get_error_message()) ?: __('Your review could not be saved.', 'pms-pretty-recipes'), array('status' => is_int($status) && $status >= 400 && $status < 600 ? $status : 400));
            }
            if (!$comment) return new \WP_Error('pmsrp_rating_store', __('Your review could not be saved.', 'pms-pretty-recipes'), array('status' => 503));
            $response = rest_ensure_response(array('state' => (string) $comment->comment_approved === '1' ? 'published' : 'pending'));
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        } finally {
            remove_filter('preprocess_comment', $filter, 99);
            remove_filter('pre_comment_user_ip', $empty, 99);
            remove_filter('pre_comment_user_agent', $empty, 99);
            remove_filter('notify_moderator', $no, 99);
            remove_filter('notify_post_author', $no, 99);
            self::unlock($lock);
        }
    }

    /** Approved, valid ratings only. Public view: name, date, stars, text and tags (never e-mail or IP). */
    public static function summary(int $id): array {
        if (isset(self::$cache[$id])) return self::$cache[$id];
        $out = array('count' => 0, 'average' => 0.0, 'distribution' => array_fill(1, 5, 0), 'reviews' => array());
        if (!Model::available($id)) return $out;
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one grouped count instead of loading every rating.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.meta_value AS score, COUNT(DISTINCT c.comment_ID) AS total FROM {$wpdb->comments} c INNER JOIN {$wpdb->commentmeta} m ON m.comment_id = c.comment_ID AND m.meta_key = %s
             WHERE c.comment_post_ID = %d AND c.comment_approved = '1' AND c.comment_type = %s AND m.meta_value IN ('1','2','3','4','5') GROUP BY m.meta_value",
            self::SCORE, $id, self::TYPE
        ));
        $sum = 0;
        foreach ((array) $rows as $r) {
            $n = (int) $r->total;
            $out['count'] += $n;
            $sum += (int) $r->score * $n;
            $out['distribution'][(int) $r->score] = $n;
        }
        $out['average'] = $out['count'] ? round($sum / $out['count'], 1) : 0.0;
        return self::$cache[$id] = $out;
    }

    /**
     * One page of reviews, newest first: ratings with a review (star-only ratings moved from other plugins only count in
     * the average) and, in WordPress comment form mode, ordinary comments too. Replies (for example from the author) are
     * listed under each one. Public fields only: name, date, stars, tags and text (never e-mail or IP).
     */
    public static function reviews(int $id, int $page = 1): array {
        $out = array('items' => array(), 'page' => 1, 'pages' => 0, 'total' => 0);
        if (!Model::available($id)) return $out;
        $page = max(1, min(1000, $page));
        $types = self::mode() === 'wordpress' ? array(self::TYPE, 'comment') : array(self::TYPE);
        $with_text = static function (array $clauses): array {
            $clauses['where'] .= " AND TRIM(comment_content) <> ''";
            return $clauses;
        };
        add_filter('comments_clauses', $with_text);
        try {
            $q = new \WP_Comment_Query(array('post_id' => $id, 'type__in' => $types, 'status' => 'approve', 'parent' => 0, 'number' => self::PER_PAGE, 'offset' => ($page - 1) * self::PER_PAGE, 'orderby' => 'comment_date_gmt', 'order' => 'DESC', 'no_found_rows' => false));
        } finally {
            remove_filter('comments_clauses', $with_text);
        }
        $out['total'] = (int) $q->found_comments;
        $out['pages'] = (int) ceil($out['total'] / self::PER_PAGE);
        // Past the last page WordPress reports no total; read page 1 for the count and show the last page instead.
        if (!$q->comments && $page > 1) {
            $first = self::reviews($id, 1);
            return $first['pages'] > 1 ? self::reviews($id, $first['pages']) : $first;
        }
        $out['page'] = min($page, max(1, $out['pages']));
        $labels = self::tags();
        foreach ((array) $q->comments as $c) {
            $score = $c->comment_type === self::TYPE ? (int) get_comment_meta((int) $c->comment_ID, self::SCORE, true) : 0;
            $names = array();
            if ($score) foreach ((array) get_comment_meta((int) $c->comment_ID, self::TAGS, true) as $tag) if (is_string($tag) && isset($labels[$tag])) $names[] = $labels[$tag];
            $replies = array();
            foreach (get_comments(array('post_id' => $id, 'parent' => (int) $c->comment_ID, 'status' => 'approve', 'number' => 10, 'orderby' => 'comment_date_gmt', 'order' => 'ASC')) as $r) {
                $replies[] = array('name' => self::author($r), 'date' => get_comment_date('', $r), 'text' => (string) $r->comment_content);
            }
            $out['items'][] = array('id' => (int) $c->comment_ID, 'name' => self::author($c), 'score' => $score >= 1 && $score <= 5 ? $score : 0, 'date' => get_comment_date('', $c), 'text' => (string) $c->comment_content, 'tags' => $names, 'replies' => $replies);
        }
        return $out;
    }

    private static function author(\WP_Comment $c): string {
        return $c->comment_author !== '' ? wp_strip_all_tags($c->comment_author) : __('Anonymous', 'pms-pretty-recipes');
    }

    /** GET /recipes/{id}/reviews?page=N for the pagination under the card (public, read-only). */
    public static function page(\WP_REST_Request $request) {
        $id = (int) $request['id'];
        if (!self::enabled() || !Model::available($id)) return new \WP_Error('pmsrp_reviews', __('This recipe is not accepting ratings.', 'pms-pretty-recipes'), array('status' => 404));
        $response = rest_ensure_response(self::reviews($id, (int) $request->get_param('page')));
        $response->header('Cache-Control', 'public, max-age=60');
        return $response;
    }

    /**
     * WordPress comment form mode: a comment sent with stars becomes a rating. Without stars, or when this person has
     * already rated the recipe, it stays an ordinary comment. No IP address or browser details are kept with a rating.
     */
    public static function from_comment_form(array $data): array {
        self::$pending = null;
        $id = (int) ($data['comment_post_ID'] ?? 0);
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the core comment form has no nonce; the values are strictly validated and only describe the sender's own comment.
        if (!isset($_POST['pmsrp_score']) || self::mode() !== 'wordpress' || !self::enabled() || get_post_type($id) !== Content::TYPE || !empty($data['comment_parent'])) return $data;
        $raw = is_string($_POST['pmsrp_score']) ? sanitize_text_field(wp_unslash($_POST['pmsrp_score'])) : '';
        $score = ctype_digit($raw) ? (int) $raw : 0;
        $tags = isset($_POST['pmsrp_tags']) && is_array($_POST['pmsrp_tags']) ? array_values(array_unique(array_filter(array_map('sanitize_key', wp_unslash($_POST['pmsrp_tags'])), static function ($t) { return isset(self::tags()[$t]); }))) : array();
        // phpcs:enable
        if ($score < 1 || $score > 5) return $data;
        $user = (int) ($data['user_id'] ?? $data['user_ID'] ?? 0);
        $email = (string) ($data['comment_author_email'] ?? '');
        $existing = array('post_id' => $id, 'type' => self::TYPE, 'status' => 'all', 'number' => 1, 'count' => true);
        if ($user) $existing['user_id'] = $user;
        elseif ($email !== '') $existing['author_email'] = $email;
        if (($user || $email !== '') && get_comments($existing)) return $data;
        $data['comment_type'] = self::TYPE;
        self::$pending = array('post' => $id, 'score' => $score, 'tags' => array_slice($tags, 0, 3));
        add_filter('pre_comment_user_ip', '__return_empty_string', 99);
        add_filter('pre_comment_user_agent', '__return_empty_string', 99);
        return $data;
    }

    public static function store_pending(int $comment_id, $comment): void {
        if (!self::$pending || !$comment instanceof \WP_Comment || (int) $comment->comment_post_ID !== self::$pending['post'] || $comment->comment_type !== self::TYPE) return;
        update_comment_meta($comment_id, self::SCORE, self::$pending['score']);
        update_comment_meta($comment_id, self::TAGS, self::$pending['tags']);
        self::$pending = null;
        remove_filter('pre_comment_user_ip', '__return_empty_string', 99);
        remove_filter('pre_comment_user_agent', '__return_empty_string', 99);
        self::flush();
    }

    /** The WordPress comment form inside the card, with stars and tags; plugins that hook into it (social login) still work. */
    public static function comment_form(int $id, string $uid): void {
        $stars = '<fieldset class="pmsrp-star-input"><legend>' . esc_html__('Your rating', 'pms-pretty-recipes') . '</legend><span class="pmsrp-star-row">';
        for ($s = 5; $s >= 1; $s--) {
            /* translators: %d: number of stars */
            $stars .= '<input type="radio" name="pmsrp_score" value="' . $s . '" id="' . esc_attr($uid . '-wpstar-' . $s) . '"><label for="' . esc_attr($uid . '-wpstar-' . $s) . '" title="' . esc_attr(sprintf(_n('%d star', '%d stars', $s, 'pms-pretty-recipes'), $s)) . '">★</label>';
        }
        $stars .= '</span></fieldset><fieldset class="pmsrp-tag-input"><legend class="screen-reader-text">' . esc_html__('How did it go?', 'pms-pretty-recipes') . '</legend>';
        foreach (self::tags() as $key => $label) $stars .= '<label><input type="checkbox" name="pmsrp_tags[]" value="' . esc_attr($key) . '"> ' . esc_html($label) . '</label>';
        $stars .= '</fieldset>';
        // No website field here: it is not shown with reviews and mostly attracts spam.
        $no_url = static function (array $fields): array { unset($fields['url']); return $fields; };
        add_filter('comment_form_default_fields', $no_url, 99);
        comment_form(array(
            'title_reply' => '',
            'title_reply_before' => '',
            'title_reply_after' => '',
            'class_form' => 'pmsrp-review-form pmsrp-review-form--wp comment-form',
            'class_submit' => 'pmsrp-button pmsrp-button--primary submit',
            'label_submit' => __('Send review', 'pms-pretty-recipes'),
            'comment_notes_before' => '',
            'comment_field' => $stars . '<p class="comment-form-comment pmsrp-field"><label for="' . esc_attr($uid . '-wpcomment') . '">' . esc_html__('Your review', 'pms-pretty-recipes') . '</label><textarea id="' . esc_attr($uid . '-wpcomment') . '" name="comment" rows="4" maxlength="3000" required></textarea></p>',
            'comment_notes_after' => '',
            'submit_button' => '<button name="%1$s" type="submit" id="%2$s" class="%3$s">%4$s</button>',
            'submit_field' => Privacy::form_note() . '<p class="form-submit pmsrp-review-form__send">%1$s %2$s</p>',
        ), $id);
        remove_filter('comment_form_default_fields', $no_url, 99);
    }

    /** Page numbers 1 … 4 5 6 … 12 for the review list; plain links (work without JavaScript), recipe.js loads them in place. */
    public static function pagination(int $page, int $pages, string $anchor): string {
        if ($pages < 2) return '';
        $url = static function (int $n) use ($anchor): string {
            $base = remove_query_arg(array(self::PAGE_PARAM, 'unapproved', 'moderation-hash'));
            return esc_url(($n > 1 ? add_query_arg(self::PAGE_PARAM, $n, $base) : $base) . '#' . $anchor);
        };
        $link = static function (int $n, string $label, string $class, string $aria = '') use ($url): string {
            return '<a class="' . esc_attr($class) . '" href="' . $url($n) . '" data-page="' . $n . '" rel="nofollow"' . ($aria !== '' ? ' aria-label="' . esc_attr($aria) . '"' : '') . '>' . esc_html($label) . '</a>';
        };
        $show = array_unique(array_filter(array(1, $page - 1, $page, $page + 1, $pages), static function ($n) use ($pages) { return $n >= 1 && $n <= $pages; }));
        sort($show);
        $h = $page > 1 ? $link($page - 1, '‹', 'pmsrp-reviews__page pmsrp-reviews__page--prev', __('Newer reviews', 'pms-pretty-recipes')) : '';
        $last = 0;
        foreach ($show as $n) {
            if ($last && $n > $last + 1) $h .= '<span class="pmsrp-reviews__gap" aria-hidden="true">…</span>';
            /* translators: %d: page number */
            $h .= $n === $page ? '<span class="pmsrp-reviews__page is-current" aria-current="page">' . (int) $n . '</span>' : $link($n, (string) $n, 'pmsrp-reviews__page', sprintf(__('Page %d', 'pms-pretty-recipes'), $n));
            $last = $n;
        }
        if ($page < $pages) $h .= $link($page + 1, '›', 'pmsrp-reviews__page pmsrp-reviews__page--next', __('Older reviews', 'pms-pretty-recipes'));
        return $h;
    }
}
