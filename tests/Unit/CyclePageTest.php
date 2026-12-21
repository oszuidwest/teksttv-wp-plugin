<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use TekstTV\CyclePage;

class CyclePageTest extends TestCase
{
    public function test_slide_rows_merge_the_pages_of_one_article(): void
    {
        Functions\when('wp_parse_url')->alias(static fn(string $url, int $component): mixed => parse_url($url, $component));
        $this->assertSame(
            [
                ['type' => 'text', 'label' => 'Tekst', 'title' => 'Kop A', 'ms' => 20000, 'ad' => false],
                ['type' => 'image', 'label' => 'Afbeelding', 'title' => 'foto.jpg', 'ms' => 8000, 'ad' => false],
                ['type' => 'text', 'label' => 'Tekst', 'title' => 'Kop A', 'ms' => 10000, 'ad' => false],
                ['type' => 'text', 'label' => 'Tekst', 'title' => 'Kop B', 'ms' => 10000, 'ad' => false],
                ['type' => 'commercial', 'label' => 'Reclame', 'title' => 'spot.png', 'ms' => 7000, 'ad' => true],
                ['type' => 'weather', 'label' => 'Weer', 'title' => 'Roosendaal', 'ms' => 15000, 'ad' => false],
            ],
            CyclePage::slide_rows([
                ['type' => 'text', 'duration' => 10000, 'title' => 'Kop A'],
                ['type' => 'text', 'duration' => 10000, 'title' => 'Kop A'],
                ['type' => 'image', 'duration' => 8000, 'url' => 'https://example.test/foto.jpg?ver=2'],
                ['type' => 'text', 'duration' => 10000, 'title' => 'Kop A'],
                ['type' => 'text', 'duration' => 10000, 'title' => 'Kop B'],
                ['type' => 'commercial', 'duration' => 7000, 'url' => 'https://example.test/spot.png'],
                ['type' => 'weather', 'duration' => 15000, 'title' => '', 'location' => 'Roosendaal'],
            ])
        );
    }

    public function test_day_rows_average_per_sample(): void
    {
        $this->assertSame(
            [
                ['date' => '2026-12-20', 'samples' => 4, 'loop_seconds' => 330, 'posts' => 12.5, 'ad_percent' => 12.5],
                ['date' => '2026-12-21', 'samples' => 0, 'loop_seconds' => null, 'posts' => null, 'ad_percent' => null],
            ],
            CyclePage::day_rows([
                '2026-12-20' => ['samples' => 4, 'loop_ms' => 1320000, 'ad_share' => 0.5, 'posts' => 50],
                '2026-12-21' => ['samples' => 0, 'loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0],
            ])
        );
        $this->assertSame('5:27', CyclePage::format_duration(327.4));
    }
}
