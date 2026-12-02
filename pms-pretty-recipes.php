<?php
/**
 * Plugin Name:       PMS Pretty Recipes
 * Plugin URI:        https://pmscripts.com/pretty-recipes/
 * Description:       Recipe cards with an ingredient library, scalable servings, metric and US units, cook mode and recipe structured data.
 * Version:           0.2.2
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Author:            PMS
 * Author URI:        https://pmscripts.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pms-pretty-recipes
 * Domain Path:       /languages
 */

namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/includes/pms-admin-theme.php';

const VERSION = '0.2.2';
const DISTRIBUTION_CHANNEL = 'wordpressorg';
const PLUGIN_FILE = __FILE__;

/** Asset version: plugin version plus the file's change time, so browsers fetch a changed file at once. */
function asset_version(string $relative): string {
    $path = __DIR__ . '/' . ltrim($relative, '/');
    $time = is_file($path) ? filemtime($path) : false;
    return $time ? VERSION . '.' . $time : VERSION;
}

require_once __DIR__ . '/includes/pms-admin-menu.php';
require_once __DIR__ . '/includes/class-content.php';
require_once __DIR__ . '/includes/class-quantity.php';
require_once __DIR__ . '/includes/class-timing.php';
require_once __DIR__ . '/includes/class-ingredients.php';
require_once __DIR__ . '/includes/class-video.php';
require_once __DIR__ . '/includes/class-model.php';
require_once __DIR__ . '/includes/class-classification.php';
require_once __DIR__ . '/includes/class-editor.php';
require_once __DIR__ . '/includes/class-rest.php';
require_once __DIR__ . '/includes/class-ratings.php';
require_once __DIR__ . '/includes/class-privacy.php';
require_once __DIR__ . '/includes/class-schema.php';
require_once __DIR__ . '/includes/class-card.php';
require_once __DIR__ . '/includes/class-frontend.php';
require_once __DIR__ . '/includes/class-listing.php';
require_once __DIR__ . '/includes/class-blocks.php';
require_once __DIR__ . '/includes/class-search.php';
require_once __DIR__ . '/includes/class-import.php';
require_once __DIR__ . '/includes/class-transfer.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-onboarding.php';
require_once __DIR__ . '/includes/class-screens.php';
require_once __DIR__ . '/includes/class-plugin.php';

register_activation_hook(__FILE__, array(Plugin::class, 'activate'));
register_deactivation_hook(__FILE__, array(Plugin::class, 'deactivate'));

Plugin::boot();
