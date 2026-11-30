<?php

namespace TekstTV\Tests\Unit\Blocks\Ticker;

use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Blocks\Ticker\TickerHeadlinesBlock;
use TekstTV\Tests\Unit\TestCase;

class TickerHeadlinesBlockTest extends TestCase
{
    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $expected
     */
    #[DataProvider('saveProvider')]
    public function test_save(array $raw, array $expected): void
    {
        $this->assertSame($expected, TickerHeadlinesBlock::save($raw));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function saveProvider(): array
    {
        return [
            'defaults to five headlines without prefix' => [[], ['count' => 5]],
            'count is clamped to max' => [['count' => '99'], ['count' => 20]],
            'count is clamped to min' => [['count' => '0'], ['count' => 1]],
            'prefix is stored' => [['prefix' => 'Nieuws:'], ['count' => 5, 'prefix' => 'Nieuws:']],
            'empty prefix is omitted' => [['prefix' => ''], ['count' => 5]],
            'taxonomy filters are stored' => [
                ['count' => '3', 'taxonomy_filters' => ['category' => ['1']]],
                ['count' => 3, 'taxonomy_filters' => ['category' => [1]]],
            ],
            'empty taxonomy filters are omitted' => [['taxonomy_filters' => ['category' => ['0']]], ['count' => 5]],
        ];
    }
}
