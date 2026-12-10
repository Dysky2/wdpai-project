<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Looks up UI texts by dotted key (e.g. "nav.incidents") in config/lang/{pl,en}.php.
 * The active language comes from a LanguageProviderInterface (the session in production); a key missing in the active language falls back
 * to Polish and finally to the key itself, so a gap is visible but never fatal.
 */
final class Translator
{
    public const DEFAULT_LANG = 'pl';
    public const SUPPORTED = ['pl', 'en'];

    /** @var array<string, array<string, string>> */
    private array $dictionaries = [];

    public function __construct(
        private readonly LanguageProviderInterface $language,
        private readonly string $langDir,
        private readonly PluralRules $plurals = new PluralRules(),
    ) {
    }

    public function getLang(): string
    {
        return $this->language->getLang();
    }

    /** @param array<string, scalar> $params values replace ":name" placeholders */
    public function translate(string $key, array $params = []): string
    {
        return $this->replace($this->lookup($key)[0], $params);
    }

    /**
     * Plural text ("one|few|many" in Polish, "one|other" in English, see PluralRules) in the form for $count.
     * $count is also available as the ":count" placeholder unless $params sets it.
     *
     * @param array<string, scalar> $params
     */
    public function translatePlural(string $key, int $count, array $params = []): string
    {
        [$text, $lang] = $this->lookup($key);

        return $this->replace($this->plurals->select($text, $lang, $count), $params + ['count' => $count]);
    }

    /** @return array{0: string, 1: string} text and the language it was found in (the key itself when missing) */
    private function lookup(string $key): array
    {
        $lang = $this->getLang();
        if (isset($this->dictionary($lang)[$key])) {
            return [$this->dictionary($lang)[$key], $lang];
        }

        return [$this->dictionary(self::DEFAULT_LANG)[$key] ?? $key, self::DEFAULT_LANG];
    }

    /** @param array<string, scalar> $params */
    private function replace(string $text, array $params): string
    {
        foreach ($params as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    /**
     * Every entry whose key starts with $prefix, in the active language (Polish fills any gap).
     * Used to hand the texts needed by scripts to the browser.
     *
     * @return array<string, string>
     */
    public function forPrefix(string $prefix): array
    {
        $matching = static fn (array $dictionary): array => array_filter(
            $dictionary,
            static fn (string $key): bool => str_starts_with($key, $prefix),
            ARRAY_FILTER_USE_KEY,
        );

        return $matching($this->dictionary($this->getLang())) + $matching($this->dictionary(self::DEFAULT_LANG));
    }

    /** @return array<string, string> */
    private function dictionary(string $lang): array
    {
        if (!isset($this->dictionaries[$lang])) {
            $file = $this->langDir . '/' . $lang . '.php';
            $this->dictionaries[$lang] = is_file($file) ? (require $file) : [];
        }

        return $this->dictionaries[$lang];
    }
}
