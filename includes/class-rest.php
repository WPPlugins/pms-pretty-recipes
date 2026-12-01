<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Editor-only ingredient search and creation. Nothing here is public. */
final class Rest {
    const NS = 'pms-pretty-recipes/v1';
    const PAGE = 30;
    const CREATE_LIMIT = 60;

    public static function boot(): void {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
    }

    public static function routes(): void {
        register_rest_route(self::NS, '/ingredients', array(
            array('methods' => 'GET', 'callback' => array(__CLASS__, 'search'), 'permission_callback' => array(__CLASS__, 'can_search')),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'create'), 'permission_callback' => array(__CLASS__, 'can_create')),
        ));
    }

    public static function can_search(): bool {
        return current_user_can('edit_posts');
    }

    /** Creating library entries is a library-manager action, tied to a real recipe the user may edit. */
    public static function can_create(\WP_REST_Request $request): bool {
        $post = $request->get_param('post');
        return current_user_can('manage_categories') && is_numeric($post) && (int) $post > 0
            && get_post_type((int) $post) === Content::TYPE && current_user_can('edit_post', (int) $post);
    }

    private static function error(string $message, int $status = 400): \WP_Error {
        return new \WP_Error('pmsrp_ingredients', $message, array('status' => $status));
    }

    public static function search(\WP_REST_Request $request) {
        $q = $request->get_param('q') ?? '';
        $page = $request->get_param('page') ?? '1';
        if (!is_string($q) || mb_strlen($q) > 200 || (!is_int($page) && !is_string($page)) || !ctype_digit((string) $page) || (int) $page < 1 || (int) $page > 400) {
            return self::error(__('Invalid ingredient search.', 'pms-pretty-recipes'));
        }
        $q = trim(sanitize_text_field($q));
        global $wpdb;
        $like = '%' . $wpdb->esc_like($q) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- name or alias search with paging; get_terms cannot search term meta with OR.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT t.term_id, t.name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
             WHERE tt.taxonomy = %s AND (t.name LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->termmeta} m WHERE m.term_id = t.term_id AND m.meta_key = %s AND m.meta_value LIKE %s))
             ORDER BY t.name, t.term_id LIMIT %d OFFSET %d",
            Ingredients::TAXONOMY, $like, Ingredients::ALIASES, $like, self::PAGE + 1, ((int) $page - 1) * self::PAGE
        ), ARRAY_A);
        $rows = is_array($rows) ? $rows : array();
        $more = count($rows) > self::PAGE;
        $exact = $q !== '' && !empty(Ingredients::dictionary()[Ingredients::key($q)]);
        $items = array();
        foreach (array_slice($rows, 0, self::PAGE) as $row) $items[] = array('id' => (int) $row['term_id'], 'name' => (string) $row['name']);
        $response = rest_ensure_response(array('items' => $items, 'more' => $more, 'exact' => $exact, 'can_create' => current_user_can('manage_categories')));
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public static function create(\WP_REST_Request $request) {
        $name = $request->get_param('name');
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 200) return self::error(__('Invalid ingredient name.', 'pms-pretty-recipes'));
        $key = 'pmsrp_create_' . get_current_user_id();
        $count = (int) get_transient($key);
        if ($count >= self::CREATE_LIMIT) return self::error(__('You have added many ingredients in a short time. Try again in an hour.', 'pms-pretty-recipes'), 429);
        $id = Ingredients::resolve($name, true);
        if (is_wp_error($id)) return self::error($id->get_error_message(), $id->get_error_code() === 'pmsrp_ingredient_ambiguous' ? 409 : 400);
        set_transient($key, $count + 1, HOUR_IN_SECONDS);
        $term = get_term($id, Ingredients::TAXONOMY);
        $response = rest_ensure_response(array('id' => (int) $id, 'name' => $term && !is_wp_error($term) ? $term->name : trim($name)));
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
