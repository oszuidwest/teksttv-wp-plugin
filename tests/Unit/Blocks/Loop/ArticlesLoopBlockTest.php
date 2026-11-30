<?php

namespace TekstTV\Tests\Unit\Blocks\Loop;

use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Blocks\Loop\ArticlesLoopBlock;
use TekstTV\Tests\Unit\TestCase;

class ArticlesLoopBlockTest extends TestCase
{
    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $expected
     */
    #[DataProvider('saveProvider')]
    public function test_save(array $raw, array $expected): void
    {
        $this->assertSame($expected, ArticlesLoopBlock::save($raw));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function saveProvider(): array
    {
        return [
            'defaults' => [[], ['count' => 3, 'taxonomy_filters' => []]],
            'count is stored' => [['count' => '10'], ['count' => 10, 'taxonomy_filters' => []]],
            'count is clamped to UI max' => [['count' => '9999'], ['count' => 50, 'taxonomy_filters' => []]],
            'durations are stored' => [
                ['duration_text' => '15', 'duration_image' => '5'],
                ['count' => 3, 'taxonomy_filters' => [], 'duration_text' => 15, 'duration_image' => 5],
            ],
            'durations are clamped to UI max' => [
                ['duration_text' => '9999', 'duration_image' => '9999'],
                ['count' => 3, 'taxonomy_filters' => [], 'duration_text' => 120, 'duration_image' => 120],
            ],
            'empty durations are omitted' => [
                ['duration_text' => '', 'duration_image' => ''],
                ['count' => 3, 'taxonomy_filters' => []],
            ],
            'taxonomy filters are stored' => [
                ['count' => '5', 'taxonomy_filters' => ['category' => ['1', '3']]],
                ['count' => 5, 'taxonomy_filters' => ['category' => [1, 3]]],
            ],
        ];
    }
}
