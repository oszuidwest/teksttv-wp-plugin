<?php

namespace TekstTV;

/**
 * The Statistieken page: what the loop holds now and the measured days, with a CSV download.
 */
final class CyclePage
{
    private const CSV_ACTION = 'teksttv_cycle_csv';

    private const TYPE_LABELS = [
        'text' => 'Tekst',
        'image' => 'Afbeelding',
        'weather' => 'Weer',
        'iframe' => 'Webpagina',
        'commercial' => 'Reclame',
        'commercial_transition' => 'Reclame-overgang',
    ];

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'register_menu']);
        add_action('admin_post_' . self::CSV_ACTION, [self::class, 'download_csv']);
    }

    public static function register_menu(): void
    {
        add_submenu_page('teksttv', 'Statistieken', 'Statistieken', 'manage_teksttv', 'teksttv-cycle', [self::class, 'render_page']);
    }

    public static function render_page(): void
    {
        $channels = Helpers::get_channels();
        $channel = self::selected_channel();
        $slides = SlidesBuilder::build($channel);
        $now = CycleStats::measure($slides);
        $rows = self::slide_rows($slides);
        $days = self::day_rows(CycleStats::history($channel));
        $csv_url = wp_nonce_url(admin_url('admin-post.php?action=' . self::CSV_ACTION . '&channel=' . $channel), self::CSV_ACTION);

        include TEKSTTV_PLUGIN_DIR . 'src/views/cycle-page.php';
    }

    public static function download_csv(): void
    {
        if (!current_user_can('manage_teksttv')) {
            wp_die(esc_html('Onvoldoende rechten.'), '', ['response' => 403]);
        }
        check_admin_referer(self::CSV_ACTION);

        $channel = self::selected_channel();
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="teksttv-statistieken-' . $channel . '.csv"');

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams the download, no file on disk
        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }
        // Semicolons and decimal commas open as columns and numbers in Dutch spreadsheet apps.
        fputcsv($out, ['datum', 'metingen', 'gemiddelde_duur_seconden', 'gemiddeld_aantal_artikelen', 'reclame_procent'], ';', '"', '');
        $decimal = static fn(?float $value): string => $value === null ? '' : number_format($value, 1, ',', '');
        foreach (array_reverse(self::day_rows(CycleStats::history($channel))) as $day) {
            fputcsv($out, [$day['date'], $day['samples'], $day['loop_seconds'] ?? '', $decimal($day['posts']), $decimal($day['ad_percent'])], ';', '"', '');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the output stream
        fclose($out);
        exit;
    }

    private static function selected_channel(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only channel choice
        $channel = sanitize_key(wp_unslash($_GET['channel'] ?? ''));
        $slugs = Helpers::channel_slugs();

        return in_array($channel, $slugs, true) ? $channel : $slugs[0];
    }

    /**
     * Merge the pages of one article (consecutive text slides with the same title) into one row.
     *
     * @param list<array<string, mixed>> $slides
     * @return list<array{type: string, label: string, title: string, ms: int, ad: bool}>
     */
    public static function slide_rows(array $slides): array
    {
        $rows = [];
        foreach ($slides as $slide) {
            $type = (string) ($slide['type'] ?? '');
            $url = (string) ($slide['url'] ?? '');
            $title = (string) ($slide['title'] ?? (basename((string) wp_parse_url($url, PHP_URL_PATH)) ?: $url));
            $ms = (int) ($slide['duration'] ?? 0);

            $last = array_key_last($rows);
            if ($type === 'text' && $last !== null && $rows[$last]['type'] === 'text' && $rows[$last]['title'] === $title) {
                $rows[$last]['ms'] += $ms;
                continue;
            }

            $rows[] = [
                'type' => $type,
                'label' => self::TYPE_LABELS[$type] ?? $type,
                'title' => $title,
                'ms' => $ms,
                'ad' => in_array($type, CycleStats::AD_TYPES, true),
            ];
        }

        return $rows;
    }

    /**
     * Daily averages, newest first. Averages are null on a day without a non-empty sample.
     *
     * @param array<string, array{samples: int, loop_ms: int, ad_share: float, posts: int}> $history
     * @return list<array{date: string, samples: int, loop_seconds: int|null, posts: float|null, ad_percent: float|null}>
     */
    public static function day_rows(array $history): array
    {
        krsort($history);

        $rows = [];
        foreach ($history as $date => $day) {
            $samples = $day['samples'];
            $rows[] = [
                'date' => $date,
                'samples' => $samples,
                'loop_seconds' => $samples > 0 ? (int) round($day['loop_ms'] / $samples / 1000) : null,
                'posts' => $samples > 0 ? round($day['posts'] / $samples, 1) : null,
                'ad_percent' => $samples > 0 ? round($day['ad_share'] / $samples * 100, 1) : null,
            ];
        }

        return $rows;
    }

    public static function format_duration(int|float|null $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        $seconds = (int) round($seconds);

        return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    public static function format_number(int|float|null $number, int $decimals = 1): string
    {
        return $number === null ? '—' : number_format_i18n($number, $decimals);
    }
}
