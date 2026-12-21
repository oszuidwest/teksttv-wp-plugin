import { expect, test } from './test';

test('samples the served loop and offers the day as CSV on the Statistieken page', async ({
    request,
    runWordPressPHP,
}) => {
    const sample = JSON.parse(
        await runWordPressPHP(`
            delete_option('teksttv_cycle_tv1');
            wp_clear_scheduled_hook(\\TekstTV\\CycleStats::CRON_HOOK);
            $before = intdiv(time(), HOUR_IN_SECONDS);
            do_action(\\TekstTV\\CycleStats::CRON_HOOK);
            $next = intdiv(wp_next_scheduled(\\TekstTV\\CycleStats::CRON_HOOK), HOUR_IN_SECONDS);
            echo wp_json_encode([
                // Either side of an hour change during the callback.
                'next_hour' => in_array($next, [$before + 1, intdiv(time(), HOUR_IN_SECONDS) + 1], true),
                'days' => array_values(\\TekstTV\\CycleStats::history('tv1')),
            ]);
        `),
    );
    // The next sample falls in the next clock hour.
    expect(sample.next_hour).toBe(true);

    const { slides } = await (await request.get('/wp-json/teksttv/v1/slides?channel=tv1')).json();
    const loopMs = slides.reduce((sum: number, slide: { duration: number }) => sum + slide.duration, 0);
    expect(sample.days).toEqual([expect.objectContaining({ samples: 1, loop_ms: loopMs })]);

    const pageResponse = await request.get('/wp-admin/admin.php?page=teksttv-cycle');
    expect(pageResponse.status()).toBe(200);
    const html = await pageResponse.text();
    expect(html).toContain('<h1>Statistieken</h1>');
    expect(html).toMatch(/Slides<\/dt>\s*<dd[^>]*>\d+<\/dd>/);

    const csvHref = html.match(/href="([^"]*action=teksttv_cycle_csv[^"]*)"/)?.[1];
    expect(csvHref, 'the CSV link is present').toBeTruthy();
    const csv = await request.get((csvHref as string).replaceAll('&#038;', '&'));
    expect(csv.headers()['content-type']).toContain('text/csv');
    const lines = (await csv.text()).trim().split('\n');
    expect(lines[0]).toBe('datum;metingen;gemiddelde_duur_seconden;gemiddeld_aantal_artikelen;reclame_procent');
    expect(lines[1]).toMatch(new RegExp(`^\\d{4}-\\d{2}-\\d{2};1;${Math.round(loopMs / 1000)};`));
});
