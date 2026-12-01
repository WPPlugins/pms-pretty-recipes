<?php
namespace PMSPrettyRecipes;

if (!defined('ABSPATH')) exit;

/** Amounts and units. Same rules as assets/recipe.js; never guesses a density or a unit system. */
final class Quantity {
    const MAX = 1000000;
    const UNITS = array(
        'g' => array('mass', 1), 'kg' => array('mass', 1000), 'oz' => array('mass', 28.349523125), 'lb' => array('mass', 453.59237),
        'ml' => array('volume', 1), 'l' => array('volume', 1000), 'dl' => array('volume', 100), 'cl' => array('volume', 10),
        'tsp' => array('volume', 5), 'tbsp' => array('volume', 15), 'cup' => array('volume', 236.5882365), 'fl oz' => array('volume', 29.5735295625),
        'pint' => array('volume', 473.176473), 'quart' => array('volume', 946.352946), 'gallon' => array('volume', 3785.411784),
    );
    const US_ONLY = array('cup', 'fl oz', 'pint', 'quart', 'gallon');
    const SPOONS = array('tsp', 'tbsp');
    const ALIASES = array(
        'tsk' => 'tsp', 'msk' => 'tbsp', 'łyżeczka' => 'tsp', 'łyżeczki' => 'tsp', 'łyżeczek' => 'tsp', 'łyżka' => 'tbsp', 'łyżki' => 'tbsp', 'łyżek' => 'tbsp',
        'gram' => 'g', 'grams' => 'g', 'gramy' => 'g', 'gramów' => 'g', 'kilogram' => 'kg', 'kilograms' => 'kg', 'kgs' => 'kg',
        'ounce' => 'oz', 'ounces' => 'oz', 'ozs' => 'oz', 'pound' => 'lb', 'pounds' => 'lb', 'lbs' => 'lb',
        'milliliter' => 'ml', 'milliliters' => 'ml', 'millilitre' => 'ml', 'millilitres' => 'ml', 'mililitr' => 'ml', 'mililitrów' => 'ml',
        'liter' => 'l', 'liters' => 'l', 'litre' => 'l', 'litres' => 'l', 'litr' => 'l', 'litry' => 'l', 'litrów' => 'l',
        'teaspoon' => 'tsp', 'teaspoons' => 'tsp', 'tsps' => 'tsp', 'tablespoon' => 'tbsp', 'tablespoons' => 'tbsp', 'tbs' => 'tbsp', 'tbsps' => 'tbsp',
        'cups' => 'cup', 'fluid ounce' => 'fl oz', 'fluid ounces' => 'fl oz', 'fl ounces' => 'fl oz', 'fl ozs' => 'fl oz', 'floz' => 'fl oz',
        'pints' => 'pint', 'pt' => 'pint', 'quarts' => 'quart', 'qt' => 'quart', 'gallons' => 'gallon', 'gal' => 'gallon',
        'nypa' => 'pinch', 'nypor' => 'pinch', 'pinches' => 'pinch', 'szczypta' => 'pinch', 'szczypty' => 'pinch',
        'klyfta' => 'clove', 'klyftor' => 'clove', 'cloves' => 'clove', 'ząbek' => 'clove', 'ząbki' => 'clove', 'ząbków' => 'clove',
        'handfuls' => 'handful', 'näve' => 'handful', 'garść' => 'handful', 'skvätt' => 'splash', 'klick' => 'knob', 'sprays' => 'spray',
    );
    const FRACTIONS = array('½' => ' 1/2', '¼' => ' 1/4', '¾' => ' 3/4', '⅓' => ' 1/3', '⅔' => ' 2/3', '⅛' => ' 1/8', '⅜' => ' 3/8', '⅝' => ' 5/8', '⅞' => ' 7/8');

    /** One number, or an ascending range of two; null for anything else ("to taste", "a few"). */
    public static function parse(string $text): ?array {
        $s = trim(strtr($text, self::FRACTIONS + array(',' => '.')));
        if ($s === '') return null;
        $parts = preg_split('/\s*[–—-]\s*/u', $s);
        if (!is_array($parts) || count($parts) > 2) return null;
        $out = array();
        foreach ($parts as $p) {
            $p = trim($p);
            if (preg_match('/^(?:(\d+)\s+)?(\d+)\/(\d+)$/D', $p, $m)) {
                if (!(float) $m[3]) return null;
                $n = (float) ($m[1] ?? 0) + (float) $m[2] / (float) $m[3];
            } elseif (preg_match('/^\d+(?:\.\d+)?$/D', $p)) {
                $n = (float) $p;
            } else {
                return null;
            }
            if (!is_finite($n) || $n > self::MAX) return null;
            $out[] = $n;
        }
        if (count($out) === 2 && $out[0] > $out[1]) return null;
        return $out;
    }

    /** Normalise spelling only; never infer a recipe's unit system from it. */
    public static function key(string $unit): string {
        $key = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace('.', '', $unit))));
        return self::ALIASES[$key] ?? $key;
    }

    /** [dimension, factor to g or ml] or null when the unit is unknown or ambiguous for the recipe's unit system. */
    public static function unit(string $unit, string $system = 'unspecified'): ?array {
        $key = self::key($unit);
        $v = self::UNITS[$key] ?? null;
        if (!$v) return null;
        if (in_array($key, self::US_ONLY, true) && $system !== 'us') return null;
        if (in_array($key, self::SPOONS, true)) {
            if ($system === 'unspecified') return null;
            if ($system === 'us') $v[1] = $key === 'tsp' ? 4.92892159375 : 14.78676478125;
        }
        return $v;
    }

    public static function number($value): bool {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && is_finite((float) $value);
    }

    /**
     * Edible grams of one ingredient use. Mass converts directly; volume needs a verified product-specific
     * density or household weight ($food), never 1 ml = 1 g.
     */
    public static function grams(array $row, string $system, array $food = array()): ?float {
        if (isset($row['grams'])) return self::number($row['grams']) ? (float) $row['grams'] : null;
        $amount = self::parse((string) ($row['amount'] ?? ''));
        if (!$amount || count($amount) !== 1) return null;
        $key = self::key((string) ($row['unit'] ?? ''));
        $measure = self::unit($key, $system);
        if ($measure && $measure[0] === 'mass') return $amount[0] * $measure[1];
        $weights = $food['portion_source'] ?? $food;
        if ($measure && $measure[0] === 'volume') {
            $density = $weights['grams_per_ml'] ?? null;
            if (self::number($density) && (float) $density > 0) return $amount[0] * $measure[1] * (float) $density;
            $per = $weights['grams_per_unit'][$key] ?? null;
            $us = self::unit($key, 'us');
            // Household weights are US measures: rescale, never reuse a US cup as a metric one.
            if (self::number($per) && (float) $per > 0 && $us) return $amount[0] * (float) $per * $measure[1] / $us[1];
            return null;
        }
        // A known but ambiguous cup or spoon must not bypass the unit-system check.
        if (isset(self::UNITS[$key])) return null;
        $per = $weights['grams_per_unit'][$key] ?? ($weights['grams_per_unit'][Ingredients::key((string) ($row['unit'] ?? ''))] ?? null);
        return self::number($per) && (float) $per > 0 ? $amount[0] * (float) $per : null;
    }

    /** Amount on the food's own basis: grams for per-100 g data, millilitres for per-100 ml data. */
    public static function nutrition_amount(array $row, string $system, array $food): ?float {
        if (($food['per100_unit'] ?? 'g') === 'g') return self::grams($row, $system, $food);
        $amount = self::parse((string) ($row['amount'] ?? ''));
        $measure = self::unit((string) ($row['unit'] ?? ''), $system);
        if (!isset($row['grams']) && $amount && count($amount) === 1 && $measure && $measure[0] === 'volume') return $amount[0] * $measure[1];
        $grams = self::grams($row, $system, $food);
        $density = ($food['portion_source'] ?? $food)['grams_per_ml'] ?? null;
        return $grams !== null && self::number($density) && (float) $density > 0 ? $grams / (float) $density : null;
    }

    /** Household weights from USDA Foundation measureUnit and SR Legacy modifier records; conflicting values are dropped. */
    public static function portions(array $rows): array {
        $out = array();
        $conflicts = array();
        $densities = array();
        foreach (array_slice($rows, 0, 50) as $r) {
            if (!is_array($r) || !self::number($r['gramWeight'] ?? null) || !self::number($r['amount'] ?? null) || (float) $r['gramWeight'] <= 0 || (float) $r['amount'] <= 0) continue;
            $modifier = $r['modifier'] ?? '';
            $name = $r['measureUnit']['name'] ?? '';
            $description = $r['portionDescription'] ?? '';
            if (!is_string($modifier) || !is_string($name) || !is_string($description) || mb_strlen($modifier) > 100 || mb_strlen($name) > 100) continue;
            $measure = self::unit($name, 'us');
            if ($measure) {
                // Qualified portions (packed, chopped) are not a universal density.
                if (trim($modifier) !== '' || trim($description) !== '') continue;
                $key = self::key($name);
            } else {
                $key = self::key($modifier);
                $measure = self::unit($key, 'us');
            }
            if ($key === '' || $key === 'undetermined') continue;
            $grams = (float) $r['gramWeight'] / (float) $r['amount'];
            if (!is_finite($grams)) continue;
            if (isset($out[$key]) && abs($out[$key] - $grams) > max(.01, $grams * .02)) $conflicts[$key] = true;
            else $out[$key] = $grams;
            if ($measure && $measure[0] === 'volume') $densities[] = $grams / $measure[1];
        }
        foreach (array_keys($conflicts) as $key) unset($out[$key]);
        $density = ($densities && max($densities) <= min($densities) * 1.02) ? $densities[0] : null;
        return array('grams_per_unit' => $out, 'grams_per_ml' => $density);
    }

    public static function view(array $row, string $system = 'unspecified'): array {
        $row['numbers'] = self::parse((string) ($row['amount'] ?? ''));
        $row['measure'] = self::unit((string) ($row['unit'] ?? ''), $system);
        return $row;
    }
}
