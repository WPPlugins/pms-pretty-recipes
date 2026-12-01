<?php
/**
 * Recipe list (block, archive, dish/cuisine/diet pages). Copy to yourtheme/pms-pretty-recipes/tiles.php to customise.
 *
 * @var array $list tiles, settings (a), page, pages, filter state — from PMSPrettyRecipes\Listing::render()
 */
if (!defined('ABSPATH')) exit;

use PMSPrettyRecipes\Listing;

$pmsrp_a = $list['a'];
$pmsrp_icon = static function (string $name): string {
    $paths = array(
        'time' => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
        'cuisine' => '<circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.4 2.3 3.6 5.1 3.6 8.5s-1.2 6.2-3.6 8.5c-2.4-2.3-3.6-5.1-3.6-8.5s1.2-6.2 3.6-8.5z"/>',
        'servings' => '<path d="M7 3.5v7.5M4.5 3.5v4a2.5 2.5 0 0 0 5 0v-4M7 11v9.5M16.5 20.5V3.5c-2 1-3 3.6-3 6.5v3.5h3"/>',
    );
    return '<svg class="pmsrp-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">' . $paths[$name] . '</svg>';
};
/** Add-ons with other list looks may pick another image size. */
$pmsrp_image = (array) apply_filters('pmsrp_tile_image', array('size' => 'medium_large', 'sizes' => '(max-width: 600px) 100vw, 400px'), $pmsrp_a);
$pmsrp_allowed_svg = array('svg' => array('class' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'aria-hidden' => true, 'focusable' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true), 'circle' => array('cx' => true, 'cy' => true, 'r' => true), 'path' => array('d' => true));
?>
<div <?php echo $list['wrapper']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by get_block_wrapper_attributes() or esc_attr() in Listing::wrapper(). ?> data-pmsrp-collection>
    <?php if ($pmsrp_a['filter'] !== '') :
        $pmsrp_terms = get_terms(array('taxonomy' => $pmsrp_a['filter'], 'hide_empty' => true, 'number' => 30));
        if (is_array($pmsrp_terms) && $pmsrp_terms) : ?>
        <nav class="pmsrp-collection__filter" aria-label="<?php esc_attr_e('Filter recipes', 'pms-pretty-recipes'); ?>">
            <a href="<?php echo esc_url(Listing::page_url($list, 1, '')); ?>" data-pmsrp-collection-link<?php echo $list['picked'] === '' ? ' aria-current="true"' : ''; ?>><?php esc_html_e('All', 'pms-pretty-recipes'); ?></a>
            <?php foreach ($pmsrp_terms as $pmsrp_term) : ?>
                <a href="<?php echo esc_url(Listing::page_url($list, 1, $pmsrp_term->slug)); ?>" data-pmsrp-collection-link<?php echo $list['picked'] === $pmsrp_term->slug ? ' aria-current="true"' : ''; ?>><?php echo esc_html($pmsrp_term->name); ?></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; endif; ?>
    <?php if (!$list['tiles']) : ?>
        <p class="pmsrp-collection__empty"><?php esc_html_e('No recipes here yet.', 'pms-pretty-recipes'); ?></p>
    <?php else : ?>
    <ul class="pmsrp-collection__grid">
        <?php foreach ($list['tiles'] as $pmsrp_tile) : ?>
            <li class="pmsrp-entry">
                <a class="pmsrp-entry__media" href="<?php echo esc_url($pmsrp_tile['url']); ?>" tabindex="-1" aria-hidden="true">
                    <?php echo $pmsrp_tile['image'] ? wp_get_attachment_image($pmsrp_tile['image'], (string) ($pmsrp_image['size'] ?? 'medium_large'), false, array('loading' => 'lazy', 'alt' => '', 'class' => 'pmsrp-entry__image', 'sizes' => (string) ($pmsrp_image['sizes'] ?? ''))) : '<span class="pmsrp-entry__placeholder"></span>'; ?>
                    <?php if ($pmsrp_tile['rating']) : ?><span class="pmsrp-entry__rating"><span aria-hidden="true">★</span> <?php echo esc_html(number_format_i18n($pmsrp_tile['rating']['average'], 1)); ?></span><?php endif; ?>
                </a>
                <?php do_action('pmsrp_tile_actions', $pmsrp_tile, $pmsrp_a); ?>
                <div class="pmsrp-entry__body">
                    <?php if ($pmsrp_tile['dish']) : ?><p class="pmsrp-entry__cat"><?php echo esc_html($pmsrp_tile['dish']['name']); ?></p><?php endif; ?>
                    <h3 class="pmsrp-entry__title"><a href="<?php echo esc_url($pmsrp_tile['url']); ?>"><?php echo esc_html($pmsrp_tile['title']); ?></a></h3>
                    <?php do_action('pmsrp_tile_after_title', $pmsrp_tile, $pmsrp_a); ?>
                    <?php if ($pmsrp_a['meta'] && ($pmsrp_tile['time'] !== '' || $pmsrp_tile['cuisine'] || $pmsrp_tile['servings'] !== '')) : ?>
                        <ul class="pmsrp-entry__meta">
                            <?php if ($pmsrp_tile['time'] !== '') : ?><li><?php echo wp_kses($pmsrp_icon('time'), $pmsrp_allowed_svg); ?><span class="screen-reader-text"><?php esc_html_e('Kitchen time', 'pms-pretty-recipes'); ?>:</span> <?php echo esc_html($pmsrp_tile['time']); ?></li><?php endif; ?>
                            <?php if ($pmsrp_tile['cuisine']) : ?><li><?php echo wp_kses($pmsrp_icon('cuisine'), $pmsrp_allowed_svg); ?><span class="screen-reader-text"><?php esc_html_e('Cuisine', 'pms-pretty-recipes'); ?>:</span> <?php echo esc_html($pmsrp_tile['cuisine']['name']); ?></li><?php endif; ?>
                            <?php if ($pmsrp_tile['servings'] !== '') : ?><li><?php echo wp_kses($pmsrp_icon('servings'), $pmsrp_allowed_svg); ?><span class="screen-reader-text"><?php esc_html_e('Servings', 'pms-pretty-recipes'); ?>:</span> <?php echo esc_html($pmsrp_tile['servings']); ?></li><?php endif; ?>
                        </ul>
                    <?php endif; ?>
                    <?php do_action('pmsrp_tile_after_meta', $pmsrp_tile, $pmsrp_a); ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($pmsrp_a['pagination'] && $list['pages'] > 1) : ?>
        <nav class="pmsrp-collection__pages" aria-label="<?php esc_attr_e('Recipe pages', 'pms-pretty-recipes'); ?>">
            <?php if ($list['page'] > 1) : ?><a href="<?php echo esc_url(Listing::page_url($list, $list['page'] - 1)); ?>" data-pmsrp-collection-link rel="prev"><?php esc_html_e('Previous', 'pms-pretty-recipes'); ?></a><?php endif; ?>
            <?php for ($pmsrp_p = 1; $pmsrp_p <= $list['pages']; $pmsrp_p++) :
                if ($pmsrp_p !== 1 && $pmsrp_p !== $list['pages'] && abs($pmsrp_p - $list['page']) > 2) { if (abs($pmsrp_p - $list['page']) === 3) echo '<span class="pmsrp-collection__gap" aria-hidden="true">…</span>'; continue; } ?>
                <?php if ($pmsrp_p === $list['page']) : ?><span aria-current="page"><?php echo esc_html(number_format_i18n($pmsrp_p)); ?></span><?php else : ?><a href="<?php echo esc_url(Listing::page_url($list, $pmsrp_p)); ?>" data-pmsrp-collection-link><?php echo esc_html(number_format_i18n($pmsrp_p)); ?></a><?php endif; ?>
            <?php endfor; ?>
            <?php if ($list['page'] < $list['pages']) : ?><a href="<?php echo esc_url(Listing::page_url($list, $list['page'] + 1)); ?>" data-pmsrp-collection-link rel="next"><?php esc_html_e('Next', 'pms-pretty-recipes'); ?></a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
