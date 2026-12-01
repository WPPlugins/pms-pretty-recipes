<?php
/**
 * Recipe card. Copy to yourtheme/pms-pretty-recipes/card.php to customise.
 *
 * @var array $card View model from PMSPrettyRecipes\Card::data()
 */
if (!defined('ABSPATH')) exit;

use PMSPrettyRecipes\Card;
use PMSPrettyRecipes\Ratings;

$pmsrp_number = static function ($n): string {
    $n = (float) $n;
    return floor($n) === $n ? number_format_i18n($n) : number_format_i18n($n, 2);
};
$pmsrp_stars = static function (float $score): string {
    $full = (int) round($score);
    return str_repeat('★', $full) . str_repeat('☆', 5 - $full);
};
$pmsrp_rating = $card['ratings'];
$pmsrp_uid = 'pmsrp-' . (int) $card['id'];
?>
<?php
$pmsrp_classes = array();
foreach (array_merge(array($card['look'] ?? ''), (array) ($card['classes'] ?? array())) as $pmsrp_class) {
    if (is_string($pmsrp_class) && $pmsrp_class !== '') $pmsrp_classes[] = 'pmsrp-recipe--' . sanitize_html_class($pmsrp_class);
}
?>
<article class="pmsrp-recipe alignwide<?php echo $pmsrp_classes ? ' ' . esc_attr(implode(' ', array_unique($pmsrp_classes))) : ''; ?>" id="recipe" data-pmsrp-recipe aria-labelledby="<?php echo esc_attr($pmsrp_uid); ?>-title">
    <script type="application/json" data-pmsrp-data><?php echo wp_json_encode(Card::script_data($card), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    <header class="pmsrp-recipe__head">
        <?php if (!empty($card['hero'])) : ?><figure class="pmsrp-recipe__hero"><?php echo wp_get_attachment_image((int) $card['hero'], 'large', false, array('class' => 'pmsrp-recipe__hero-image', 'fetchpriority' => 'high')); ?></figure><?php endif; ?>
        <p class="pmsrp-recipe__eyebrow"><?php esc_html_e('Recipe', 'pms-pretty-recipes'); ?></p>
        <h2 class="pmsrp-recipe__title" id="<?php echo esc_attr($pmsrp_uid); ?>-title"><?php echo esc_html(wp_strip_all_tags($card['title'])); ?></h2>
        <?php if ($pmsrp_rating['count'] && ($card['ratings_on'] ?? true)) : ?>
            <a class="pmsrp-recipe__rating" href="#<?php echo esc_attr($pmsrp_uid); ?>-reviews">
                <span class="pmsrp-stars" aria-hidden="true"><?php echo esc_html($pmsrp_stars((float) $pmsrp_rating['average'])); ?></span>
                <?php
                /* translators: 1: average rating, 2: number of ratings */
                echo esc_html(sprintf(_n('%1$s from %2$d rating', '%1$s from %2$d ratings', (int) $pmsrp_rating['count'], 'pms-pretty-recipes'), number_format_i18n((float) $pmsrp_rating['average'], 1), (int) $pmsrp_rating['count']));
                ?>
            </a>
        <?php endif; ?>
        <?php if ($card['summary'] !== '') : ?><p class="pmsrp-recipe__summary"><?php echo esc_html($card['summary']); ?></p><?php endif; ?>
        <?php if ($card['times'] || $card['difficulty'] !== '' || $card['servings']) : ?>
            <dl class="pmsrp-recipe__facts">
                <?php foreach ($card['times'] as $pmsrp_time) : ?>
                    <div class="pmsrp-fact pmsrp-fact--time<?php echo !empty($pmsrp_time['total']) ? ' is-total' : ''; ?>"><dt><?php echo esc_html($pmsrp_time['label']); ?></dt><dd><?php echo esc_html($pmsrp_time['value']); ?></dd></div>
                <?php endforeach; ?>
                <div class="pmsrp-fact pmsrp-fact--servings"><dt><?php esc_html_e('Servings', 'pms-pretty-recipes'); ?></dt><dd><?php echo esc_html(trim($pmsrp_number($card['servings']) . ' ' . $card['servings_unit'])); ?></dd></div>
                <?php if ($card['difficulty'] !== '') : ?><div class="pmsrp-fact pmsrp-fact--difficulty"><dt><?php esc_html_e('Difficulty', 'pms-pretty-recipes'); ?></dt><dd><?php echo esc_html($card['difficulty']); ?></dd></div><?php endif; ?>
            </dl>
        <?php endif; ?>
        <?php if ($card['terms']) : ?>
            <ul class="pmsrp-recipe__terms">
                <?php foreach ($card['terms'] as $pmsrp_term) : ?>
                    <li><?php if ($pmsrp_term['url'] !== '') : ?><a href="<?php echo esc_url($pmsrp_term['url']); ?>"><?php echo esc_html($pmsrp_term['name']); ?></a><?php else : echo esc_html($pmsrp_term['name']); endif; ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <div class="pmsrp-recipe__actions pmsrp-noprint">
            <button type="button" class="pmsrp-button" data-pmsrp-print><?php esc_html_e('Print', 'pms-pretty-recipes'); ?></button>
            <button type="button" class="pmsrp-button" data-pmsrp-cook aria-pressed="false"><?php esc_html_e('Cook mode', 'pms-pretty-recipes'); ?></button>
            <button type="button" class="pmsrp-button" data-pmsrp-share><?php esc_html_e('Copy link', 'pms-pretty-recipes'); ?></button>
            <?php if (($card['pin'] ?? '') !== '') : ?><a class="pmsrp-button pmsrp-button--pin" href="<?php echo esc_url($card['pin']); ?>" target="_blank" rel="noopener nofollow"><?php esc_html_e('Save to Pinterest', 'pms-pretty-recipes'); ?></a><?php endif; ?>
            <?php do_action('pmsrp_card_actions', $card); ?>
        </div>
    </header>

    <?php if (($card['disclosure'] ?? '') !== '') : ?><p class="pmsrp-disclosure"><?php echo esc_html($card['disclosure']); ?></p><?php endif; ?>
    <?php if (($card['video'] ?? '') !== '') echo $card['video']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in Video::html(). ?>

    <div class="pmsrp-recipe__body">
        <?php if ($card['groups']) : ?>
            <section class="pmsrp-ingredients" aria-labelledby="<?php echo esc_attr($pmsrp_uid); ?>-ingredients">
                <h3 id="<?php echo esc_attr($pmsrp_uid); ?>-ingredients"><?php esc_html_e('Ingredients', 'pms-pretty-recipes'); ?></h3>
                <div class="pmsrp-controls pmsrp-noprint">
                    <div class="pmsrp-servings" role="group" aria-label="<?php esc_attr_e('Servings', 'pms-pretty-recipes'); ?>">
                        <button type="button" data-pmsrp-servings="-1" aria-label="<?php esc_attr_e('Fewer servings', 'pms-pretty-recipes'); ?>">−</button>
                        <output data-pmsrp-servings-value aria-live="polite"><?php echo esc_html($pmsrp_number($card['servings'])); ?></output>
                        <span><?php echo esc_html($card['servings_unit'] !== '' ? $card['servings_unit'] : __('servings', 'pms-pretty-recipes')); ?></span>
                        <button type="button" data-pmsrp-servings="1" aria-label="<?php esc_attr_e('More servings', 'pms-pretty-recipes'); ?>">+</button>
                    </div>
                    <?php if ($card['has_units']) : ?>
                        <div class="pmsrp-units" role="group" aria-label="<?php esc_attr_e('Units', 'pms-pretty-recipes'); ?>">
                            <button type="button" data-pmsrp-unit="metric" aria-pressed="<?php echo $card['unit_system'] === 'us' ? 'false' : 'true'; ?>"><?php esc_html_e('Metric', 'pms-pretty-recipes'); ?></button>
                            <button type="button" data-pmsrp-unit="us" aria-pressed="<?php echo $card['unit_system'] === 'us' ? 'true' : 'false'; ?>"><?php esc_html_e('US', 'pms-pretty-recipes'); ?></button>
                        </div>
                    <?php endif; ?>
                </div>
                <?php foreach ($card['groups'] as $pmsrp_group) : ?>
                    <?php if ($pmsrp_group['title'] !== '') : ?><h4><?php echo esc_html($pmsrp_group['title']); ?></h4><?php endif; ?>
                    <ul class="pmsrp-list">
                        <?php foreach ($pmsrp_group['items'] as $pmsrp_item) : $pmsrp_field = $pmsrp_uid . '-i-' . $pmsrp_item['id']; ?>
                            <li data-pmsrp-row="<?php echo esc_attr($pmsrp_item['id']); ?>">
                                <input type="checkbox" id="<?php echo esc_attr($pmsrp_field); ?>" data-pmsrp-have>
                                <label for="<?php echo esc_attr($pmsrp_field); ?>">
                                    <?php if ($pmsrp_item['quantity'] !== '') : ?><strong data-pmsrp-qty><?php echo esc_html($pmsrp_item['quantity']); ?></strong><?php endif; ?>
                                    <span><?php echo esc_html($pmsrp_item['name']); ?></span>
                                    <?php if ($pmsrp_item['notes'] !== '' || $pmsrp_item['optional']) : ?>
                                        <em><?php echo esc_html(trim(($pmsrp_item['optional'] ? __('optional', 'pms-pretty-recipes') : '') . ($pmsrp_item['optional'] && $pmsrp_item['notes'] !== '' ? ' · ' : '') . $pmsrp_item['notes'])); ?></em>
                                    <?php endif; ?>
                                </label>
                                <?php if (!empty($card['links']['ingredients'][$pmsrp_item['id']])) : ?><a class="pmsrp-buy pmsrp-noprint" href="<?php echo esc_url($card['links']['ingredients'][$pmsrp_item['id']]); ?>" target="_blank" rel="sponsored nofollow noopener"><?php esc_html_e('Buy', 'pms-pretty-recipes'); ?></a><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
                <p class="pmsrp-ingredients__footer pmsrp-noprint">
                    <span data-pmsrp-count aria-live="polite"><?php /* translators: %d: number of ingredients */ echo esc_html(sprintf(__('%d ingredients', 'pms-pretty-recipes'), (int) $card['count'])); ?></span>
                    <button type="button" class="pmsrp-link" data-pmsrp-copy><?php esc_html_e('Copy shopping list', 'pms-pretty-recipes'); ?></button>
                </p>
                <?php do_action('pmsrp_card_after_ingredients', $card); ?>
            </section>
        <?php endif; ?>

        <?php if ($card['method']) : ?>
            <section class="pmsrp-method" aria-labelledby="<?php echo esc_attr($pmsrp_uid); ?>-method">
                <h3 id="<?php echo esc_attr($pmsrp_uid); ?>-method"><?php esc_html_e('Method', 'pms-pretty-recipes'); ?></h3>
                <?php foreach ($card['method'] as $pmsrp_section) : ?>
                    <?php if ($pmsrp_section['title'] !== '') : ?><h4><?php echo esc_html($pmsrp_section['title']); ?></h4><?php endif; ?>
                    <ol class="pmsrp-steps" start="<?php echo esc_attr((string) $pmsrp_section['steps'][0]['number']); ?>">
                        <?php foreach ($pmsrp_section['steps'] as $pmsrp_step) : ?>
                            <li class="pmsrp-step" id="step-<?php echo esc_attr((string) $pmsrp_step['number']); ?>" data-pmsrp-step="<?php echo esc_attr($pmsrp_step['id']); ?>">
                                <button type="button" class="pmsrp-step__mark" data-pmsrp-done aria-pressed="false">
                                    <span aria-hidden="true"><?php echo esc_html((string) $pmsrp_step['number']); ?></span>
                                    <span class="screen-reader-text"><?php /* translators: %d: step number */ echo esc_html(sprintf(__('Mark step %d as done', 'pms-pretty-recipes'), (int) $pmsrp_step['number'])); ?></span>
                                </button>
                                <div class="pmsrp-step__body">
                                    <?php if ($pmsrp_step['title'] !== '') : ?><p class="pmsrp-step__title"><?php echo esc_html($pmsrp_step['title']); ?></p><?php endif; ?>
                                    <div class="pmsrp-step__text"><?php echo wp_kses_post($pmsrp_step['html']); ?></div>
                                    <?php if ($pmsrp_step['tip'] !== '') : ?><p class="pmsrp-step__tip"><strong><?php esc_html_e('Tip:', 'pms-pretty-recipes'); ?></strong> <?php echo esc_html($pmsrp_step['tip']); ?></p><?php endif; ?>
                                    <?php if ($pmsrp_step['image']) echo wp_get_attachment_image((int) $pmsrp_step['image'], 'large', false, array('class' => 'pmsrp-step__image', 'loading' => 'lazy')); ?>
                                    <?php if ($pmsrp_step['timer']) : ?>
                                        <button type="button" class="pmsrp-timer pmsrp-noprint" data-pmsrp-timer="<?php echo esc_attr($pmsrp_step['id']); ?>"><?php
                                            $pmsrp_t = (int) $pmsrp_step['timer'];
                                            /* translators: %s: duration, for example 8:00 */
                                            echo esc_html(sprintf(__('Start timer · %s', 'pms-pretty-recipes'), intdiv($pmsrp_t, 60) . ':' . str_pad((string) ($pmsrp_t % 60), 2, '0', STR_PAD_LEFT)));
                                        ?></button>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </div>

    <?php if ($card['notes'] !== '' || $card['equipment'] || $card['nutrition']) : ?>
        <div class="pmsrp-recipe__extra">
            <?php if ($card['notes'] !== '') : ?><section class="pmsrp-notes"><h3><?php esc_html_e('Notes', 'pms-pretty-recipes'); ?></h3><?php echo wp_kses_post($card['notes']); ?></section><?php endif; ?>
            <?php if ($card['equipment']) : ?>
                <section class="pmsrp-equipment"><h3><?php esc_html_e('Equipment', 'pms-pretty-recipes'); ?></h3><ul><?php foreach ($card['equipment'] as $pmsrp_n => $pmsrp_tool) echo '<li>' . (!empty($card['links']['equipment'][$pmsrp_n]) ? '<a href="' . esc_url($card['links']['equipment'][$pmsrp_n]) . '" target="_blank" rel="sponsored nofollow noopener">' . esc_html($pmsrp_tool) . '</a>' : esc_html($pmsrp_tool)) . '</li>'; ?></ul></section>
            <?php endif; ?>
            <?php if ($card['nutrition']) : ?>
                <section class="pmsrp-nutrition"><h3><?php echo esc_html($card['nutrition_heading']); ?></h3>
                    <dl><?php foreach ($card['nutrition'] as $pmsrp_row) echo '<div><dt>' . esc_html($pmsrp_row['label']) . '</dt><dd>' . esc_html($pmsrp_row['value']) . '</dd></div>'; ?></dl>
                    <?php do_action('pmsrp_card_after_nutrition', $card); ?>
                </section>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($card['faq']) : ?>
        <section class="pmsrp-faq"><h3><?php esc_html_e('Questions and answers', 'pms-pretty-recipes'); ?></h3>
            <?php foreach ($card['faq'] as $pmsrp_faq) : ?>
                <details><summary><?php echo esc_html($pmsrp_faq['q']); ?></summary><p><?php echo nl2br(esc_html($pmsrp_faq['a'])); ?></p></details>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($card['ratings_on'] ?? true) : ?>
    <section class="pmsrp-reviews pmsrp-noprint" id="<?php echo esc_attr($pmsrp_uid); ?>-reviews" aria-labelledby="<?php echo esc_attr($pmsrp_uid); ?>-reviews-title">
        <h3 id="<?php echo esc_attr($pmsrp_uid); ?>-reviews-title"><?php esc_html_e('Ratings and reviews', 'pms-pretty-recipes'); ?></h3>
        <?php $pmsrp_can_review = comments_open($card['id']); ?>
        <div class="pmsrp-reviews__layout<?php echo $pmsrp_can_review ? '' : ' pmsrp-reviews__layout--single'; ?>">
            <div class="pmsrp-reviews__main">
                <?php if ($pmsrp_rating['count']) : ?>
                    <div class="pmsrp-reviews__summary">
                        <p class="pmsrp-reviews__average"><strong><?php echo esc_html(number_format_i18n((float) $pmsrp_rating['average'], 1)); ?></strong><span class="pmsrp-stars" aria-hidden="true"><?php echo esc_html($pmsrp_stars((float) $pmsrp_rating['average'])); ?></span>
                            <span><?php /* translators: %d: number of ratings */ echo esc_html(sprintf(_n('%d rating', '%d ratings', (int) $pmsrp_rating['count'], 'pms-pretty-recipes'), (int) $pmsrp_rating['count'])); ?></span></p>
                        <ul class="pmsrp-reviews__bars">
                            <?php for ($pmsrp_s = 5; $pmsrp_s >= 1; $pmsrp_s--) : $pmsrp_pct = $pmsrp_rating['count'] ? (int) round(100 * $pmsrp_rating['distribution'][$pmsrp_s] / $pmsrp_rating['count']) : 0; ?>
                                <li><span><?php echo esc_html((string) $pmsrp_s); ?> ★</span><span class="pmsrp-bar"><span style="width:<?php echo esc_attr((string) $pmsrp_pct); ?>%"></span></span><span><?php echo esc_html((string) $pmsrp_rating['distribution'][$pmsrp_s]); ?></span></li>
                            <?php endfor; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <?php $pmsrp_page = $card['reviews']; ?>
                <?php if ($pmsrp_page['items']) : ?>
                    <ul class="pmsrp-reviews__list" data-pmsrp-reviews-list tabindex="-1">
                        <?php foreach ($pmsrp_page['items'] as $pmsrp_review) : ?>
                            <li id="comment-<?php echo (int) $pmsrp_review['id']; ?>">
                                <p class="pmsrp-reviews__meta"><strong><?php echo esc_html($pmsrp_review['name']); ?></strong><?php if ($pmsrp_review['score']) : ?> <span class="pmsrp-stars" aria-label="<?php /* translators: %d: number of stars */ echo esc_attr(sprintf(_n('%d star', '%d stars', (int) $pmsrp_review['score'], 'pms-pretty-recipes'), (int) $pmsrp_review['score'])); ?>"><?php echo esc_html($pmsrp_stars((float) $pmsrp_review['score'])); ?></span><?php endif; ?> <time><?php echo esc_html($pmsrp_review['date']); ?></time></p>
                                <?php if ($pmsrp_review['tags']) : ?><p class="pmsrp-reviews__tags"><?php echo esc_html(implode(' · ', $pmsrp_review['tags'])); ?></p><?php endif; ?>
                                <p><?php echo nl2br(esc_html($pmsrp_review['text'])); ?></p>
                                <?php foreach ($pmsrp_review['replies'] as $pmsrp_reply) : ?>
                                    <div class="pmsrp-reviews__reply"><p class="pmsrp-reviews__meta"><strong><?php echo esc_html($pmsrp_reply['name']); ?></strong> <time><?php echo esc_html($pmsrp_reply['date']); ?></time></p><p><?php echo nl2br(esc_html($pmsrp_reply['text'])); ?></p></div>
                                <?php endforeach; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($pmsrp_page['pages'] > 1) : ?>
                        <nav class="pmsrp-reviews__pages" aria-label="<?php esc_attr_e('Review pages', 'pms-pretty-recipes'); ?>" data-pmsrp-reviews-pages data-pages="<?php echo (int) $pmsrp_page['pages']; ?>">
                            <?php echo PMSPrettyRecipes\Ratings::pagination((int) $pmsrp_page['page'], (int) $pmsrp_page['pages'], $pmsrp_uid . '-reviews'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Ratings::pagination(). ?>
                        </nav>
                    <?php endif; ?>
                <?php elseif (!$pmsrp_rating['count']) : ?>
                    <p class="pmsrp-muted"><?php esc_html_e('No reviews yet.', 'pms-pretty-recipes'); ?></p>
                <?php endif; ?>
            </div>
            <?php if ($pmsrp_can_review) : ?>
            <div class="pmsrp-reviews__aside">
                <?php if (PMSPrettyRecipes\Ratings::mode() === 'wordpress') : ?>
                    <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress adds this after a comment that waits for moderation.
                    if (isset($_GET['unapproved'])) : ?><p class="pmsrp-reviews__notice" role="status"><?php esc_html_e('Thank you! Your review will appear after moderation.', 'pms-pretty-recipes'); ?></p><?php endif; ?>
                    <?php PMSPrettyRecipes\Ratings::comment_form((int) $card['id'], $pmsrp_uid); ?>
                <?php elseif (comments_open($card['id']) && (is_user_logged_in() || !get_option('comment_registration'))) : ?>
                    <form class="pmsrp-review-form" data-pmsrp-review novalidate>
                        <fieldset class="pmsrp-star-input">
                            <legend><?php esc_html_e('Your rating', 'pms-pretty-recipes'); ?></legend>
                            <span class="pmsrp-star-row">
                            <?php for ($pmsrp_s = 5; $pmsrp_s >= 1; $pmsrp_s--) : ?>
                                <input type="radio" name="score" value="<?php echo esc_attr((string) $pmsrp_s); ?>" id="<?php echo esc_attr($pmsrp_uid . '-star-' . $pmsrp_s); ?>">
                                <label for="<?php echo esc_attr($pmsrp_uid . '-star-' . $pmsrp_s); ?>" title="<?php /* translators: %d: number of stars */ echo esc_attr(sprintf(_n('%d star', '%d stars', $pmsrp_s, 'pms-pretty-recipes'), $pmsrp_s)); ?>">★<span class="screen-reader-text"><?php /* translators: %d: number of stars */ echo esc_html(sprintf(_n('%d star', '%d stars', $pmsrp_s, 'pms-pretty-recipes'), $pmsrp_s)); ?></span></label>
                            <?php endfor; ?>
                            </span>
                        </fieldset>
                        <fieldset class="pmsrp-tag-input"><legend class="screen-reader-text"><?php esc_html_e('How did it go?', 'pms-pretty-recipes'); ?></legend>
                            <?php foreach (Ratings::tags() as $pmsrp_key => $pmsrp_label) : ?>
                                <label><input type="checkbox" name="tags" value="<?php echo esc_attr($pmsrp_key); ?>"> <?php echo esc_html($pmsrp_label); ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                        <label class="pmsrp-field"><span><?php esc_html_e('Your review', 'pms-pretty-recipes'); ?></span><textarea name="body" rows="4" maxlength="3000" required></textarea></label>
                        <?php if (!is_user_logged_in()) : $pmsrp_required = (bool) get_option('require_name_email'); ?>
                            <div class="pmsrp-review-form__identity">
                                <label class="pmsrp-field"><span><?php esc_html_e('Name', 'pms-pretty-recipes'); ?><?php echo $pmsrp_required ? ' *' : ''; ?></span><input type="text" name="name" maxlength="200" autocomplete="name"<?php echo $pmsrp_required ? ' required' : ''; ?>></label>
                                <label class="pmsrp-field"><span><?php esc_html_e('E-mail (not published)', 'pms-pretty-recipes'); ?><?php echo $pmsrp_required ? ' *' : ''; ?></span><input type="email" name="email" maxlength="100" autocomplete="email"<?php echo $pmsrp_required ? ' required' : ''; ?>></label>
                            </div>
                            <?php echo PMSPrettyRecipes\Privacy::form_note(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Privacy::form_note(). ?>
                        <?php endif; ?>
                        <p class="pmsrp-review-form__send"><button type="submit" class="pmsrp-button pmsrp-button--primary"><?php esc_html_e('Send review', 'pms-pretty-recipes'); ?></button> <span role="status" data-pmsrp-review-status></span></p>
                        <noscript><p><?php esc_html_e('Reviews need JavaScript.', 'pms-pretty-recipes'); ?></p></noscript>
                    </form>
                <?php elseif (comments_open($card['id'])) : ?>
                    <p><a href="<?php echo esc_url(wp_login_url($card['url'] . '#' . $pmsrp_uid . '-reviews')); ?>"><?php esc_html_e('Sign in to leave a review.', 'pms-pretty-recipes'); ?></a></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($card['more']) : ?>
        <section class="pmsrp-more pmsrp-noprint" style="--pmsrp-more:<?php echo (int) count($card['more']); ?>"><h3><?php esc_html_e('More recipes', 'pms-pretty-recipes'); ?></h3>
            <ul>
                <?php foreach ($card['more'] as $pmsrp_other) : ?>
                    <li><a href="<?php echo esc_url($pmsrp_other['url']); ?>"><?php echo $pmsrp_other['image'] ? wp_kses_post($pmsrp_other['image']) : '<span class="pmsrp-more__placeholder" aria-hidden="true"></span>'; ?><strong><?php echo esc_html(wp_strip_all_tags($pmsrp_other['title'])); ?></strong><?php if ($pmsrp_other['time'] !== '') : ?><span><?php echo esc_html($pmsrp_other['time']); ?></span><?php endif; ?></a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($card['credit']) : ?>
        <p class="pmsrp-credit"><a href="https://pmscripts.com/" rel="noopener"><?php esc_html_e('Powered by PMS', 'pms-pretty-recipes'); ?></a></p>
    <?php endif; ?>
</article>
