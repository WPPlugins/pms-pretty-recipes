<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Kitchen time is preparation + cooking. Resting, chilling and maturing are shown separately. */
final class Timing {
    public static function minutes(array $v): float {
        return max(0, (float) ($v['prep'] ?? 0) + (float) ($v['cook'] ?? 0));
    }

    public static function label(float $minutes): string {
        $minutes = (int) round($minutes);
        if ($minutes <= 0) return '';
        /* translators: %d: number of minutes */
        if ($minutes < 60) return sprintf(__('%d min', 'pms-pretty-recipes'), $minutes);
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        /* translators: 1: hours, 2: minutes */
        if ($rest) return sprintf(__('%1$d h %2$d min', 'pms-pretty-recipes'), $hours, $rest);
        /* translators: %d: number of hours */
        return sprintf(__('%d h', 'pms-pretty-recipes'), $hours);
    }

    /** ISO 8601 duration for structured data. */
    public static function iso(float $minutes): string {
        $minutes = (int) round(max(0, $minutes));
        return 'PT' . (intdiv($minutes, 60) ? intdiv($minutes, 60) . 'H' : '') . ($minutes % 60 || !$minutes ? ($minutes % 60) . 'M' : '');
    }
}
