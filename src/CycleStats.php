<?php

namespace TekstTV;

use TekstTV\Blocks\BuildContext;

/**
 * Hourly samples of each channel's loop, summed per site day, for the loop length and the advertising share.
 */
final class CycleStats
{
    public const CRON_HOOK = 'teksttv_cycle_sample';

    /** Slide types that count as advertising airtime, including the block's transition. */
    public const AD_TYPES = ['commercial', 'commercial_transition'];

    private const OPTION_PREFIX = 'teksttv_cycle_';
    private const RETENTION_DAYS = 730;

    public static function init(): void
    {
        add_action(self::CRON_HOOK, [self::class, 'sample_all']);
        // Also schedules on sites updated without the activation hook.
        add_action('init', [self::class, 'ensure_scheduled']);
    }

    public static function ensure_scheduled(): void
    {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            // A scattered moment in the next clock hour: late cron runs do not shift later hours,
            // and samples land on different steps of the 3-minute commercial rotation.
            // Fixed per hour, so concurrent requests pick the same time and core drops the duplicate.
            $next_hour = (intdiv(time(), HOUR_IN_SECONDS) + 1) * HOUR_IN_SECONDS;
            wp_schedule_single_event($next_hour + crc32((string) $next_hour) % HOUR_IN_SECONDS, self::CRON_HOOK);
        }
    }

    public static function sample_all(): void
    {
        // WP-Cron removes the running event first, so this queues the next one.
        self::ensure_scheduled();

        foreach (Helpers::channel_slugs() as $channel) {
            self::record($channel, self::measure(SlidesBuilder::build($channel)));
        }
    }

    /**
     * Call right after SlidesBuilder::build(): the post count comes from its build context.
     *
     * @param list<array<string, mixed>> $slides
     * @return array{loop_ms: int, ad_ms: int, posts: int, slides: int}
     */
    public static function measure(array $slides): array
    {
        $loop_ms = 0;
        $ad_ms = 0;
        foreach ($slides as $slide) {
            $duration = (int) ($slide['duration'] ?? 0);
            $loop_ms += $duration;
            if (in_array($slide['type'] ?? '', self::AD_TYPES, true)) {
                $ad_ms += $duration;
            }
        }

        return [
            'loop_ms' => $loop_ms,
            'ad_ms' => $ad_ms,
            // An empty loop config returns before the build resets the context.
            'posts' => $slides === [] ? 0 : count(BuildContext::get_seen_post_ids()),
            'slides' => count($slides),
        ];
    }

    /**
     * Add one sample to today's row. An empty loop adds a row without a sample, so the day shows as measured.
     *
     * @param array{loop_ms: int, ad_ms: int, posts: int, slides: int} $sample
     */
    public static function record(string $channel, array $sample): void
    {
        $days = self::history($channel);
        $now = current_datetime();
        $today = $now->format('Y-m-d');
        $day = $days[$today] ?? ['samples' => 0, 'loop_ms' => 0, 'ad_share' => 0.0, 'posts' => 0];

        if ($sample['loop_ms'] > 0) {
            $day['samples']++;
            $day['loop_ms'] += $sample['loop_ms'];
            // Sum shares, not milliseconds: every sample stands for the same stretch of airtime.
            $day['ad_share'] += $sample['ad_ms'] / $sample['loop_ms'];
            $day['posts'] += $sample['posts'];
        }
        $days[$today] = $day;

        // Calendar days in the site's timezone, so the cutoff does not shift with the hour or DST.
        $cutoff = $now->modify('-' . self::RETENTION_DAYS . ' days')->format('Y-m-d');
        $days = array_filter($days, static fn(string $date): bool => $date > $cutoff, ARRAY_FILTER_USE_KEY);

        update_option(self::OPTION_PREFIX . $channel, $days, false);
    }

    /**
     * Daily sums, oldest first; divide by `samples` for the averages.
     *
     * @return array<string, array{samples: int, loop_ms: int, ad_share: float, posts: int}>
     */
    public static function history(string $channel): array
    {
        $days = get_option(self::OPTION_PREFIX . $channel, []);

        return is_array($days) ? $days : [];
    }
}
