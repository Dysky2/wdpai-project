<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Chooses the plural form of a dictionary text for a number (CLDR rules for integers).
 *
 * A plural text holds its forms separated by "|":
 *  - pl: "one|few|many"  (1 | 2–4, 22–24, … but not 12–14 | 0, 5–21, 25–31, …)
 *  - en: "one|other"     (1 | everything else)
 * public/js/i18n.js applies the same rules to the "js.*" texts.
 */
final class PluralRules
{
    public const SEPARATOR = '|';

    /** Index of the form to use for $count in $lang (unknown languages follow the English rule). */
    public function formIndex(string $lang, int $count): int
    {
        $n = abs($count);

        if ($lang === 'pl') {
            if ($n === 1) {
                return 0;
            }
            $lastDigit = $n % 10;
            $lastTwo = $n % 100;

            return $lastDigit >= 2 && $lastDigit <= 4 && ($lastTwo < 12 || $lastTwo > 14) ? 1 : 2;
        }

        return $n === 1 ? 0 : 1;
    }

    /** Picks the form of a "|"-separated text; a text with fewer forms falls back to its last one. */
    public function select(string $text, string $lang, int $count): string
    {
        $forms = explode(self::SEPARATOR, $text);
        $index = min($this->formIndex($lang, $count), count($forms) - 1);

        return $forms[$index];
    }
}
