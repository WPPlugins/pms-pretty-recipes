<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/**
 * Recipe video: YouTube, Vimeo or a video file from this site. The player loads only after a click; until then
 * the recipe picture is shown, so no request goes to the video service before the visitor asks for it.
 */
final class Video {
    /** Valid video address or an empty string. */
    public static function clean($url): string {
        if (!is_string($url)) return '';
        $url = trim($url);
        if ($url === '' || strlen($url) > 500 || !preg_match('~^https?://~i', $url)) return '';
        $url = esc_url_raw($url, array('http', 'https'));
        return self::parse($url) ? $url : '';
    }

    /** ['type' => youtube|vimeo|file, 'id' => …, 'embed' => …] or null. */
    public static function parse(string $url): ?array {
        if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
            return array('type' => 'youtube', 'id' => $m[1], 'embed' => 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?autoplay=1&rel=0');
        }
        if (preg_match('~^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{6,12})(?:/([0-9a-f]{6,20}))?~', $url, $m)) {
            return array('type' => 'vimeo', 'id' => $m[1], 'embed' => 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1&dnt=1' . (!empty($m[2]) ? '&h=' . $m[2] : ''));
        }
        if (preg_match('~\.(mp4|webm|ogv|mov)(?:\?.*)?$~i', $url, $m)) {
            $host = wp_parse_url($url, PHP_URL_HOST);
            if ($host && $host === wp_parse_url(home_url(), PHP_URL_HOST)) return array('type' => 'file', 'id' => '', 'embed' => $url);
        }
        return null;
    }

    /** Player markup for the card: a button with the poster, swapped for the player by recipe.js. */
    public static function html(string $url, int $poster, string $title): string {
        $v = self::parse($url);
        if (!$v) return '';
        $image = $poster ? wp_get_attachment_image($poster, 'large', false, array('class' => 'pmsrp-video__poster', 'alt' => '', 'loading' => 'lazy', 'decoding' => 'async')) : '';
        /* translators: %s: recipe title */
        $label = sprintf(__('Play video: %s', 'pms-pretty-recipes'), $title);
        $out = '<div class="pmsrp-video pmsrp-noprint" data-pmsrp-video="' . esc_attr($v['type']) . '" data-src="' . esc_url($v['embed']) . '">';
        $out .= '<button type="button" class="pmsrp-video__play" data-pmsrp-video-play aria-label="' . esc_attr($label) . '">' . $image . '<span class="pmsrp-video__icon" aria-hidden="true"></span></button>';
        if ($v['type'] !== 'file') {
            /* translators: %s: video service name */
            $out .= '<p class="pmsrp-video__note">' . esc_html(sprintf(__('The video is played by %s after you click.', 'pms-pretty-recipes'), $v['type'] === 'youtube' ? 'YouTube' : 'Vimeo')) . '</p>';
        }
        return $out . '</div>';
    }

    /** schema.org VideoObject (Google needs a name, a picture and a date). */
    public static function schema(string $url, int $post, string $name, string $description): array {
        $v = self::parse($url);
        if (!$v) return array();
        $thumb = get_post_thumbnail_id($post) ? (string) wp_get_attachment_image_url((int) get_post_thumbnail_id($post), 'full') : '';
        if ($v['type'] === 'youtube') $thumb = $thumb ?: 'https://i.ytimg.com/vi/' . $v['id'] . '/hqdefault.jpg';
        if ($thumb === '') return array();
        $out = array('@type' => 'VideoObject', 'name' => $name, 'description' => $description !== '' ? $description : $name, 'thumbnailUrl' => array($thumb), 'uploadDate' => (string) get_post_time('c', true, $post));
        if ($v['type'] === 'file') $out['contentUrl'] = $url;
        else $out['embedUrl'] = $v['type'] === 'youtube' ? 'https://www.youtube.com/embed/' . $v['id'] : 'https://player.vimeo.com/video/' . $v['id'];
        return $out;
    }
}
