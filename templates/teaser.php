<?php
/**
 * “Featured recipe” card for blog posts. Copy to yourtheme/pms-pretty-recipes/teaser.php to customise.
 *
 * @var array  $tile   From PMSPrettyRecipes\Listing::tile()
 * @var string $layout  row|stack
 * @var string $wrapper Escaped wrapper attributes
 */
if (!defined('ABSPATH')) exit;
$pmsrp_bits = array_filter(array($tile['time'], $tile['servings'], $tile['difficulty']));
?>
<aside <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by get_block_wrapper_attributes() or esc_attr() in Listing::wrapper(). ?>>
    <a class="pmsrp-teaser__media" href="<?php echo esc_url($tile['url']); ?>" tabindex="-1" aria-hidden="true">
        <?php echo $tile['image'] ? wp_get_attachment_image($tile['image'], 'medium_large', false, array('loading' => 'lazy', 'alt' => '')) : '<span class="pmsrp-entry__placeholder"></span>'; ?>
    </a>
    <div class="pmsrp-teaser__body">
        <p class="pmsrp-teaser__eyebrow"><?php echo esc_html($tile['dish'] ? $tile['dish']['name'] : __('Recipe', 'pms-pretty-recipes')); ?></p>
        <p class="pmsrp-teaser__title"><a href="<?php echo esc_url($tile['url']); ?>"><?php echo esc_html($tile['title']); ?></a></p>
        <?php if ($tile['summary'] !== '') : ?><p class="pmsrp-teaser__summary"><?php echo esc_html(wp_trim_words($tile['summary'], 24)); ?></p><?php endif; ?>
        <p class="pmsrp-teaser__meta">
            <?php if ($tile['rating']) : ?><span class="pmsrp-teaser__rating"><span aria-hidden="true">★</span> <?php echo esc_html(number_format_i18n($tile['rating']['average'], 1)); ?></span><?php endif; ?>
            <?php echo esc_html(implode(' · ', $pmsrp_bits)); ?>
        </p>
        <a class="pmsrp-teaser__button" href="<?php echo esc_url($tile['url']); ?>"><?php esc_html_e('See the recipe', 'pms-pretty-recipes'); ?></a>
    </div>
</aside>
