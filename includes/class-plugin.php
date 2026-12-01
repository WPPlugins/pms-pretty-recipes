<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

final class Plugin {
    const OPTION = 'pmsrp_settings';
    const ACCENT = '#b4532a';

    public static function boot(): void {
        add_action('init', array(__CLASS__, 'load_textdomain'), 1);
        add_action('init', array(Content::class, 'register'), 5);
        add_action('init', array(Ingredients::class, 'register'), 6);
        add_action('init', array(__CLASS__, 'maybe_flush'), 99);
        Ingredients::boot();
        Editor::boot();
        Rest::boot();
        Ratings::boot();
        Privacy::boot();
        Schema::boot();
        Frontend::boot();
        Blocks::boot();
        Search::boot();
        Import::boot();
        Transfer::boot();
        Admin::boot();
        Onboarding::boot();
        Screens::boot();
    }

    /**
     * Bundled translations (PMScripts.com packages). The WordPress.org package carries none: its language packs load
     * automatically from translate.wordpress.org.
     */
    public static function load_textdomain(): void {
        $locale = determine_locale();
        $file = dirname(PLUGIN_FILE) . '/languages/pms-pretty-recipes-' . $locale . '.mo';
        // WordPress reads the .l10n.php file next to the .mo path when it exists.
        if (is_readable($file) || is_readable(substr($file, 0, -3) . '.l10n.php')) load_textdomain('pms-pretty-recipes', $file, $locale);
    }

    /** One flush when asked, or when the language moved the recipe addresses. */
    public static function maybe_flush(): void {
        $signature = Content::rewrite_signature();
        if (!get_option('pmsrp_flush_rewrite') && get_option('pmsrp_rewrite_signature') === $signature) return;
        delete_option('pmsrp_flush_rewrite');
        update_option('pmsrp_rewrite_signature', $signature, false);
        flush_rewrite_rules(false);
    }

    /** Whether the owner typed an own address (otherwise it follows the site language). */
    public static function slug_custom(): bool {
        $s = self::settings();
        if (is_bool($s['slug_custom'])) return $s['slug_custom'];
        $slug = sanitize_title((string) $s['slug']);
        return $slug !== '' && !in_array($slug, Content::language_slugs(), true);
    }

    public static function settings(): array {
        $saved = get_option(self::OPTION, array());
        $defaults = array('slug' => '', 'slug_custom' => null, 'accent' => self::ACCENT, 'credit' => null, 'in_feed' => true, 'theme_extras' => false, 'archive_list' => true, 'archive_page' => 0, 'jump' => true, 'pinterest' => true, 'ratings' => true, 'review_form' => 'pms', 'delete_on_uninstall' => false);
        return is_array($saved) ? array_replace($defaults, array_intersect_key($saved, $defaults)) : $defaults;
    }

    /** Whether the owner may switch the “Powered by PMS” link off: always on WordPress.org; in the free store edition the add-on decides. */
    public static function credit_optional(): bool {
        return true;
    }

    /** “Powered by PMS” link: locked on in the free PMScripts.com edition; opt-in (off by default) on WordPress.org. */
    public static function credit(): bool {
        if (!self::credit_optional()) return true;
        $choice = self::settings()['credit'];
        return $choice === null ? DISTRIBUTION_CHANNEL === 'store' : (bool) $choice;
    }

    public static function activate(): void {
        self::load_textdomain();
        Content::register();
        Ingredients::register();
        flush_rewrite_rules(false);
        update_option('pmsrp_rewrite_signature', Content::rewrite_signature(), false);
    }

    public static function deactivate(): void {
        flush_rewrite_rules(false);
    }
}
