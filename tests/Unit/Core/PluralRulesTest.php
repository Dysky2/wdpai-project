<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core;

use App\Core\PluralRules;
use App\Tests\Support\FixedLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluralRulesTest extends TestCase
{
    /** @return array<string, array{int, int}> count => form index (0 one, 1 few, 2 many) */
    public static function polishCounts(): array
    {
        return [
            '0' => [0, 2], '1' => [1, 0], '2' => [2, 1], '4' => [4, 1], '5' => [5, 2], '11' => [11, 2],
            '12' => [12, 2], '14' => [14, 2], '21' => [21, 2], '22' => [22, 1], '25' => [25, 2],
            '101' => [101, 2], '104' => [104, 1], '112' => [112, 2], '122' => [122, 1],
        ];
    }

    #[DataProvider('polishCounts')]
    public function testPolishUsesOneFewMany(int $count, int $expected): void
    {
        self::assertSame($expected, (new PluralRules())->formIndex('pl', $count));
    }

    /** @return array<string, array{int, int}> count => form index (0 one, 1 other) */
    public static function englishCounts(): array
    {
        return ['0' => [0, 1], '1' => [1, 0], '2' => [2, 1], '5' => [5, 1], '12' => [12, 1], '22' => [22, 1], '112' => [112, 1]];
    }

    #[DataProvider('englishCounts')]
    public function testEnglishUsesOneOther(int $count, int $expected): void
    {
        self::assertSame($expected, (new PluralRules())->formIndex('en', $count));
    }

    public function testTextWithFewerFormsFallsBackToItsLastForm(): void
    {
        self::assertSame(':count okr.', (new PluralRules())->select(':count okr.', 'pl', 5));
        self::assertSame('b', (new PluralRules())->select('a|b', 'pl', 5));
    }

    /** @return array<string, array{int, string}> */
    public static function polishCases(): array
    {
        return [
            '0' => [0, '0 spraw'], '1' => [1, '1 sprawa'], '2' => [2, '2 sprawy'], '5' => [5, '5 spraw'],
            '12' => [12, '12 spraw'], '22' => [22, '22 sprawy'], '112' => [112, '112 spraw'],
        ];
    }

    #[DataProvider('polishCases')]
    public function testTranslatorDeclinesPolishCounts(int $count, string $expected): void
    {
        self::assertSame($expected, FixedLanguage::translator('pl')->translatePlural('standings.kpi_cases', $count));
    }

    /** @return array<string, array{int, string}> */
    public static function englishCases(): array
    {
        return [
            '0' => [0, '0 cases'], '1' => [1, '1 case'], '2' => [2, '2 cases'], '5' => [5, '5 cases'],
            '12' => [12, '12 cases'], '22' => [22, '22 cases'], '112' => [112, '112 cases'],
        ];
    }

    #[DataProvider('englishCases')]
    public function testTranslatorDeclinesEnglishCounts(int $count, string $expected): void
    {
        self::assertSame($expected, FixedLanguage::translator('en')->translatePlural('standings.kpi_cases', $count));
    }

    public function testSummaryAgreesWithTheTotal(): void
    {
        $pl = FixedLanguage::translator('pl');

        self::assertStringStartsWith('Pokazano 1 z 1 kierowcy ', $pl->translatePlural('standings.summary', 1, ['shown' => 1, 'total' => 1]));
        self::assertStringStartsWith('Pokazano 2 z 22 kierowców ', $pl->translatePlural('standings.summary', 22, ['shown' => 2, 'total' => 22]));
        self::assertSame('Showing 1 of 1 incident', FixedLanguage::translator('en')->translatePlural('incidents.summary', 1, ['shown' => 1, 'total' => 1]));
    }

    public function testUnknownKeyIsReturnedAsIs(): void
    {
        self::assertSame('no.such.key', FixedLanguage::translator('en')->translatePlural('no.such.key', 2));
    }

    public function testEveryPluralTextHasTheFormsOfItsLanguage(): void
    {
        $root = __DIR__ . '/../../../config/lang/';
        $pl = require $root . 'pl.php';
        $en = require $root . 'en.php';

        foreach ($en as $key => $text) {
            $enForms = substr_count($text, PluralRules::SEPARATOR) + 1;
            $plForms = substr_count($pl[$key], PluralRules::SEPARATOR) + 1;
            if ($enForms === 1 && $plForms === 1) {
                continue;
            }
            self::assertSame(2, $enForms, 'en.php: ' . $key . ' needs "one|other"');
            self::assertContains($plForms, [1, 3], 'pl.php: ' . $key . ' needs "one|few|many" (or one invariant form)');
        }
    }
}
