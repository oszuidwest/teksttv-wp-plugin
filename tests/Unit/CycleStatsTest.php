<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use TekstTV\Blocks\BuildContext;
use TekstTV\CycleStats;
use TekstTV\SlidesBuilder;

class CycleStatsTest extends TestCase
{
    public function test_measure_counts_advertising_and_posts_from_the_build(): void
    {
        BuildContext::reset();
        BuildContext::mark_post_seen(11);
        BuildContext::mark_post_seen(12);

        $this->assertSame(
            ['loop_ms' => 40000, 'ad_share' => 0.3, 'posts' => 2],
            CycleStats::measure([
                ['type' => 'text', 'duration' => 10000],
                ['type' => 'commercial_transition', 'duration' => 5000],
                ['type' => 'commercial', 'duration' => 7000],
                ['type' => 'weather', 'duration' => 18000],
            ])
        );
        // An empty loop config still clears the posts of the previous build.
        Functions\when('get_option')->justReturn([]);
        $this->assertSame(['loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0], CycleStats::measure(SlidesBuilder::build('tv1')));
    }

    public function test_record_adds_to_today_and_drops_days_past_retention(): void
    {
        // Late evening right after the DST change: fixed seconds would land a day off here.
        $today = '2026-10-26';
        $kept = '2024-10-27';
        $expired = '2024-10-26';
        $later = '2026-10-27';
        $stored = [
            $expired => ['samples' => 1, 'loop_ms' => 1, 'ad_share' => 0.0, 'posts' => 1],
            $kept => ['samples' => 1, 'loop_ms' => 1, 'ad_share' => 0.0, 'posts' => 1],
            $later => ['samples' => 1, 'loop_ms' => 1, 'ad_share' => 0.0, 'posts' => 1],
        ];
        Functions\when('current_datetime')->justReturn(new \DateTimeImmutable('2026-10-26 23:30', new \DateTimeZone('Europe/Amsterdam')));
        Functions\when('get_option')->alias(static function (string $name) use (&$stored): array {
            return $name === 'teksttv_cycle_tv1' ? $stored : [];
        });
        Functions\when('update_option')->alias(static function (string $name, array $value, bool $autoload) use (&$stored): bool {
            self::assertSame(['teksttv_cycle_tv1', false], [$name, $autoload]);
            $stored = $value;
            return true;
        });

        CycleStats::record('tv1', ['loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0]);
        $this->assertSame(['samples' => 0, 'loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0], $stored[$today]);
        CycleStats::record('tv1', ['loop_ms' => 300000, 'ad_share' => 0.1, 'posts' => 10]);
        CycleStats::record('tv1', ['loop_ms' => 200000, 'ad_share' => 0.3, 'posts' => 6]);
        CycleStats::record('tv1', ['loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0]);

        $this->assertSame([$kept, $today, $later], array_keys($stored));
        $this->assertSame(['samples' => 2, 'loop_ms' => 500000, 'ad_share' => 0.4, 'posts' => 16], $stored[$today]);
    }
}
