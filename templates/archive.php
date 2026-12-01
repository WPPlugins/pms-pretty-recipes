<?php
/**
 * Recipe archive and dish/cuisine/diet pages for classic themes.
 * Copy to yourtheme/pms-pretty-recipes/archive.php to customise.
 */
if (!defined('ABSPATH')) exit;

get_header();
?>
<main id="primary" class="site-main pmsrp-archive">
    <header class="pmsrp-archive__head">
        <h1 class="pmsrp-archive__title"><?php echo esc_html(wp_strip_all_tags(get_the_archive_title())); ?></h1>
        <?php the_archive_description('<div class="pmsrp-archive__description">', '</div>'); ?>
    </header>
    <?php
    // Rendered by the plugin; every value inside is escaped in templates/tiles.php.
    echo PMSPrettyRecipes\Listing::render(array('inherit' => true, 'pagination' => true, 'columns' => 3)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?>
</main>
<?php
get_footer();
