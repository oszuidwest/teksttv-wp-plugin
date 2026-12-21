<?php
/**
 * Statistieken page template.
 *
 * @var list<array{slug: string, label: string}> $channels
 * @var string $channel
 * @var list<array<string, mixed>> $slides
 * @var array{loop_ms: int, ad_share: float, posts: int} $now
 * @var list<array{type: string, label: string, title: string, ms: int, ad: bool}> $rows
 * @var list<array{date: string, samples: int, loop_seconds: int|null, posts: float|null, ad_percent: float|null}> $days
 * @var string $csv_url
 */

namespace TekstTV;

defined('ABSPATH') || exit;

$stat_cards = [
    'Artikelen' => (string) $now['posts'],
    'Slides' => (string) count($slides),
    'Loopduur' => CyclePage::format_duration($now['loop_ms'] / 1000),
    'Reclame' => $now['loop_ms'] > 0 ? CyclePage::format_number($now['ad_share'] * 100) . '%' : '—',
];

?>
<div class="wrap teksttv-admin">
    <h1><?php echo esc_html('Statistieken'); ?></h1>
    <div class="teksttv-tab-content teksttv-admin-column teksttv-admin-column--wide">
        <?php if (count($channels) > 1) : ?>
        <form method="get" class="teksttv-audit-month-filter">
            <input type="hidden" name="page" value="teksttv-cycle" />
            <label for="teksttv-cycle-channel"><?php echo esc_html('Kanaal'); ?></label>
            <select id="teksttv-cycle-channel" name="channel">
                <?php foreach ($channels as $option) : ?>
                <option value="<?php echo esc_attr($option['slug']); ?>" <?php selected($option['slug'], $channel); ?>><?php echo esc_html($option['label']); ?></option>
                <?php endforeach; ?>
            </select>
            <?php submit_button('Tonen', 'secondary', '', false); ?>
        </form>
        <?php endif; ?>

        <dl class="teksttv-audit-stats">
            <?php foreach ($stat_cards as $stat_label => $stat_value) : ?>
            <div class="teksttv-audit-stat-card">
                <dt class="teksttv-audit-stat-label"><?php echo esc_html($stat_label); ?></dt>
                <dd class="teksttv-audit-stat-number"><?php echo esc_html($stat_value); ?></dd>
            </div>
            <?php endforeach; ?>
        </dl>

        <section class="teksttv-card teksttv-workbench-section">
            <h2><?php echo esc_html('Nu in de loop'); ?></h2>
            <?php if ($rows === []) : ?>
                <?php AdminPage::render_empty_state('playlist-video', 'De loop is leeg', 'Er staat op dit moment niets in de loop van dit kanaal.'); ?>
            <?php else : ?>
            <div class="teksttv-table-scroll">
            <table class="widefat">
                <thead>
                    <tr>
                        <th><?php echo esc_html('Type'); ?></th>
                        <th><?php echo esc_html('Titel of bestand'); ?></th>
                        <th><?php echo esc_html('Duur (s)'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) : ?>
                    <tr>
                        <td>
                            <?php if ($row['ad']) : ?>
                            <span class="teksttv-audit-badge teksttv-audit-badge--edited"><?php echo esc_html($row['label']); ?></span>
                            <?php else : ?>
                                <?php echo esc_html($row['label']); ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($row['title']); ?></td>
                        <td><?php echo esc_html(CyclePage::format_number($row['ms'] / 1000, 0)); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>

        <section class="teksttv-card teksttv-workbench-section">
            <h2><?php echo esc_html('Per dag'); ?></h2>
            <p class="description"><?php echo esc_html('Ongeveer elk uur wordt de loop één keer gemeten; per dag staat het gemiddelde. Metingen van een lege loop tellen niet mee. Reclame telt de reclames en de reclame-overgang. Dagen blijven twee jaar bewaard.'); ?></p>
            <?php if ($days === []) : ?>
                <?php AdminPage::render_empty_state('chart-line', 'Nog geen metingen', 'De eerste meting volgt vanzelf.'); ?>
            <?php else : ?>
            <p><a class="button" href="<?php echo esc_url($csv_url); ?>"><?php echo esc_html('Download CSV'); ?></a></p>
            <div class="teksttv-table-scroll">
            <table class="widefat">
                <thead>
                    <tr>
                        <th><?php echo esc_html('Datum'); ?></th>
                        <th><?php echo esc_html('Metingen'); ?></th>
                        <th><?php echo esc_html('Loopduur'); ?></th>
                        <th><?php echo esc_html('Artikelen'); ?></th>
                        <th><?php echo esc_html('Reclame'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($days as $day) : ?>
                    <tr>
                        <td><?php echo esc_html(mysql2date(get_option('date_format'), $day['date'])); ?></td>
                        <td><?php echo esc_html((string) $day['samples']); ?></td>
                        <td><?php echo esc_html(CyclePage::format_duration($day['loop_seconds'])); ?></td>
                        <td><?php echo esc_html(CyclePage::format_number($day['posts'])); ?></td>
                        <td><?php echo esc_html($day['ad_percent'] === null ? '—' : CyclePage::format_number($day['ad_percent']) . '%'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>
    </div>
</div>
