import { getBrowserErrors, openFixturePostEditor, showGutenbergMetaBoxes } from './helpers';
import { reseedFixtures } from './reseed-fixtures';
import { expect, type Page, test } from './test';

test.afterEach(async ({ page }) => {
    expect(await getBrowserErrors(page)).toEqual([]);
});

/** The preview URL carries the slide as base64 JSON. */
async function previewSlide(page: Page): Promise<{ title?: string; body?: string; image?: { url: string } } | null> {
    const src = (await page.locator('#teksttv-preview-iframe').getAttribute('src')) ?? '';
    const data = new URL(src, 'http://localhost').searchParams.get('data');
    return data ? JSON.parse(Buffer.from(data, 'base64').toString('utf8')) : null;
}

async function previewImage(page: Page): Promise<string | null> {
    return (await previewSlide(page))?.image?.url ?? null;
}

function editPost(page: Page, edits: Record<string, unknown>): Promise<void> {
    return page.evaluate((values) => {
        const browser = window as unknown as {
            wp: { data: { dispatch(store: string): { editPost(values: Record<string, unknown>): void } } };
        };
        browser.wp.data.dispatch('core/editor').editPost(values);
    }, edits);
}

test.describe('administrator admin screens', () => {
    test('settings page renders core controls', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=teksttv-settings');
        await expect(page.locator('input[name="teksttv_duration_text"]')).toBeVisible();
        await expect(page.locator('#submit')).toBeVisible();
    });

    test.describe('option mutation', () => {
        test.afterEach(reseedFixtures);

        test('administrator can save settings', async ({ page }) => {
            await page.goto('/wp-admin/admin.php?page=teksttv-settings');
            await page.fill('input[name="teksttv_duration_text"]', '42');
            await page.fill('input[name="teksttv_channels[0][slug]"]', 'tv_one');
            const copyEndpoint = page.locator('#teksttv-channels .teksttv-copy-endpoint').first();
            await expect(copyEndpoint).toBeEnabled();
            await expect(copyEndpoint).toHaveAttribute('data-endpoint', /[?&]channel=tv_one$/);
            const saveResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/options.php'),
            );
            await page.click('#submit');
            // The value must survive the Settings API reload.
            expect((await saveResponse).status()).toBeLessThan(400);
            await expect(page.locator('input[name="teksttv_duration_text"]')).toHaveValue('42');
            await expect(page.locator('input[name="teksttv_channels[0][slug]"]')).toHaveValue('tv_one');
        });

        test('core offers a newer release through the Update URI header', async ({ runWordPressPHP }) => {
            const zip = 'https://example.test/teksttv.zip';
            const offered = await runWordPressPHP(`
                add_filter('pre_http_request', static fn($pre, $args, $url) => [
                    'response' => ['code' => 200],
                    'body' => str_ends_with($url, '/releases/latest/download/teksttv.json')
                        ? '{"slug":"teksttv","version":"99.0.0","requires":"7.0","requires_php":"8.4","package":"${zip}"}'
                        : '{"plugins":[],"translations":[],"no_update":[]}',
                ], 10, 3);
                delete_site_transient('update_plugins');
                wp_update_plugins();
                echo wp_json_encode(get_site_transient('update_plugins')->response['teksttv/teksttv.php']);
            `);
            expect(JSON.parse(offered)).toMatchObject({ slug: 'teksttv', new_version: '99.0.0', package: zip });
        });

        test('saving settings keeps an enabled taxonomy that is not listed', async ({ page, runWordPressPHP }) => {
            await runWordPressPHP("update_option('teksttv_enabled_taxonomies', ['category', 'regio']);");
            await page.goto('/wp-admin/admin.php?page=teksttv-settings');
            await expect(page.getByLabel('regio (niet beschikbaar)')).toBeChecked();
            const saved = page.waitForResponse((response) => response.url().endsWith('/options.php'));
            await page.click('#submit');
            await saved;
            expect(await runWordPressPHP("echo wp_json_encode(get_option('teksttv_enabled_taxonomies'));")).toBe(
                '["category","regio"]',
            );
        });

        test('post editor uses a plain textarea when rich text options are disabled', async ({
            page,
            runWordPressPHP,
        }) => {
            await runWordPressPHP("update_option('teksttv_features', ['custom_title', 'page_separator']);");

            await openFixturePostEditor(page);

            const editor = page.locator('#teksttv_content');
            await expect(editor).toBeVisible();
            await expect(page.locator('#teksttv_content_ifr')).toHaveCount(0);
            await expect(page.locator('#wp-teksttv_content-editor-container')).toHaveCount(0);
            await expect(page.locator('#teksttv-title')).toHaveAttribute(
                'placeholder',
                'Laat leeg om de titel van het artikel te gebruiken.',
            );

            await editor.fill('Eerste slide');
            await page.locator('.teksttv-plain-separator').click();
            await expect(editor).toHaveValue('Eerste slide\n---\n');
            await editor.pressSequentially('Tweede slide');
            await expect(editor).toHaveValue('Eerste slide\n---\nTweede slide');

            await editor.fill('Eerste slide\nTweede slide');
            await editor.evaluate((element) => {
                const textarea = element as HTMLTextAreaElement;
                const separatorPosition = 'Eerste slide'.length;
                textarea.setSelectionRange(separatorPosition, separatorPosition);
            });
            await page.locator('.teksttv-plain-separator').click();
            await editor.pressSequentially('Nieuwe ');
            await expect(editor).toHaveValue('Eerste slide\n---\nNieuwe Tweede slide');
        });

        test('preview shows line breaks and typed tags in plain text the way playout does', async ({
            page,
            runWordPressPHP,
        }) => {
            await runWordPressPHP("update_option('teksttv_features', ['custom_title', 'page_separator']);");

            await openFixturePostEditor(page);
            await page.locator('#teksttv_content').fill('Regel een\nRegel twee\n\nAlinea <br> & slot\n---\nSlide twee');

            await expect
                .poll(async () => (await previewSlide(page))?.body)
                .toBe('<p>Regel een<br />\nRegel twee</p>\n<p>Alinea &lt;br&gt; &amp; slot</p>\n');
            // The typed <br> counts as a word: it is text on air too.
            await expect(page.locator('#teksttv-wordcount')).toHaveText(/^10(?: \/ \d+)? woorden · 2 slides$/);
        });

        test('post editor keeps the counter and preview on one slide when separators are disabled', async ({
            page,
            runWordPressPHP,
        }) => {
            await runWordPressPHP("update_option('teksttv_features', ['custom_title']);");

            await openFixturePostEditor(page);
            await page.locator('#teksttv_content').fill('Eerste slide\n---\nTweede slide');

            await expect(page.locator('#teksttv-wordcount')).toHaveText(/^5(?: \/ \d+)? woorden$/);
            await expect(page.locator('#teksttv-preview-counter')).toHaveText('1 / 1');
            await expect(page.locator('#teksttv-preview-nav')).toBeHidden();
            await expect(page.locator('#teksttv-preview-thumbs')).toBeHidden();
            await expect(page.locator('#teksttv-preview-thumbs iframe')).toHaveCount(0);
        });

        test('post editor contains the empty preview at narrow widths', async ({ page, runWordPressPHP }) => {
            await runWordPressPHP("delete_option('teksttv_preview_url');");
            await page.setViewportSize({ width: 390, height: 844 });
            await openFixturePostEditor(page);

            const emptyPreview = page.locator('.teksttv-no-preview');
            await expect(emptyPreview).toBeVisible();
            const overflow = await emptyPreview.evaluate((element) => element.scrollHeight - element.clientHeight);

            expect(overflow).toBeLessThanOrEqual(1);
        });
    });

    test('loop page renders the blocks workbench', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=teksttv-loop-tv1');
        await expect(page.locator('#teksttv-blocks')).toBeVisible();
    });

    test('legacy campaign URL redirects to the commercials page', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=teksttv-campaigns');
        await expect(page).toHaveURL(/admin\.php\?page=teksttv-commercials$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Reclame');
    });

    test('workbench screens share section, heading and action sizing', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=teksttv-loop-tv1');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Kanaal: TV 1');
        const loopSections = page.locator('.teksttv-workbench-section');
        await expect(loopSections).toHaveCount(2);
        await expect(loopSections.locator(':scope > h2')).toHaveText(['Loop', 'Tickerberichten']);

        const loopActionWidths = await page
            .locator('#teksttv-add-block-toggle, #teksttv-add-ticker-toggle')
            .evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().width));
        expect(loopActionWidths.length).toBeGreaterThan(0);
        expect(Math.max(...loopActionWidths)).toBeLessThan(190);

        await page.goto('/wp-admin/admin.php?page=teksttv-commercials');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Reclame');
        const campaignSections = page.locator('.teksttv-workbench-section');
        await expect(campaignSections).toHaveCount(2);
        await expect(campaignSections.locator(':scope > h2')).toHaveText(['Reclameblokken', 'Campagnes']);
        const campaignActionWidths = await page
            .locator('#teksttv-add-commercial-block, #teksttv-add-campaign')
            .evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().width));
        expect(campaignActionWidths).toHaveLength(2);
        expect(Math.max(...campaignActionWidths)).toBeLessThan(190);
    });

    test('campaign layout uses one width contract and responsive field grid', async ({ page }) => {
        await page.goto('/wp-admin/admin.php?page=teksttv-commercials');

        const commercialBlocksPanel = page.locator('.teksttv-commercial-blocks');
        const campaignPanel = page.locator('.teksttv-campaign-workbench');
        const campaignList = page.locator('#teksttv-campaigns');
        await expect(commercialBlocksPanel).toBeVisible();
        await expect(campaignPanel).toBeVisible();
        await expect(campaignList).toBeVisible();

        const desktopWidths = await Promise.all([
            commercialBlocksPanel.evaluate((element) => element.getBoundingClientRect().width),
            campaignPanel.evaluate((element) => element.getBoundingClientRect().width),
        ]);
        expect(desktopWidths[0]).toBeLessThanOrEqual(800);
        expect(Math.abs(desktopWidths[0] - desktopWidths[1])).toBeLessThan(1);

        const firstCampaign = campaignList.locator(':scope > .teksttv-block').first();
        await firstCampaign.locator('.teksttv-block-toggle-control').click();
        await expect(firstCampaign.locator('.teksttv-block-body')).toBeVisible();
        const fields = firstCampaign.locator('.teksttv-block-section--content .teksttv-field');
        await expect(fields).toHaveCount(2);

        const desktopFields = await fields.evaluateAll((elements) =>
            elements.map((element) => element.getBoundingClientRect().width),
        );
        expect(Math.abs(desktopFields[0] - desktopFields[1])).toBeLessThan(1);

        const firstRowLabels = fields.locator(':scope > label');
        await expect(firstRowLabels).toHaveCount(2);
        const labelTops = await firstRowLabels.evaluateAll((elements) =>
            elements.map((element) => element.getBoundingClientRect().top),
        );
        expect(Math.max(...labelTops) - Math.min(...labelTops)).toBeLessThan(1);

        const nameInput = fields.first().locator('input');
        const startDateLabel = firstCampaign.locator('input[name$="[date_start]"]').locator('..').locator('label');
        const [nameInputBottom, startDateLabelTop] = await Promise.all([
            nameInput.evaluate((element) => element.getBoundingClientRect().bottom),
            startDateLabel.evaluate((element) => element.getBoundingClientRect().top),
        ]);
        expect(startDateLabelTop - nameInputBottom).toBeGreaterThanOrEqual(11);

        const durationRow = firstCampaign.locator('.teksttv-block-section--duration .teksttv-input-with-unit');
        const [durationInputBox, durationUnitBox] = await Promise.all([
            durationRow.locator('input').evaluate((element) => element.getBoundingClientRect().toJSON()),
            durationRow.locator('.teksttv-unit').evaluate((element) => element.getBoundingClientRect().toJSON()),
        ]);
        const durationCenterOffset = Math.abs(
            (durationUnitBox.top + durationUnitBox.bottom) / 2 - (durationInputBox.top + durationInputBox.bottom) / 2,
        );
        expect(durationCenterOffset).toBeLessThanOrEqual(1);
        await expect(durationRow.locator('input')).toHaveAccessibleName('Per slide (seconden)');

        await page.setViewportSize({ width: 760, height: 900 });
        const mobileFields = await fields.evaluateAll((elements) =>
            elements.map((element) => {
                const box = element.getBoundingClientRect();
                return { left: box.left, right: box.right, width: box.width };
            }),
        );
        expect(mobileFields.every(({ width }) => Math.abs(width - mobileFields[0].width) < 1)).toBe(true);
        const mobilePanelBox = await campaignPanel.evaluate((element) => element.getBoundingClientRect().toJSON());
        expect(
            mobileFields.every(({ left, right }) => left >= mobilePanelBox.left && right <= mobilePanelBox.right),
        ).toBe(true);
    });

    test('post editor fills the available tablet width', async ({ page }) => {
        await page.setViewportSize({ width: 1024, height: 900 });
        await openFixturePostEditor(page);

        const layout = page.locator('.teksttv-editor-layout');
        const [layoutWidth, mainWidth] = await Promise.all([
            layout.evaluate((element) => element.getBoundingClientRect().width),
            layout.locator('.teksttv-editor-main').evaluate((element) => element.getBoundingClientRect().width),
        ]);

        expect(Math.abs(layoutWidth - mainWidth)).toBeLessThan(1);
    });

    test('post editor uses an equal split studio on desktop', async ({ page }) => {
        await page.setViewportSize({ width: 1600, height: 1000 });
        await openFixturePostEditor(page);

        const layout = page.locator('.teksttv-editor-layout');
        const main = layout.locator('.teksttv-editor-main');
        const preview = layout.locator('.teksttv-editor-preview');
        const [mainBox, previewBox] = await Promise.all([
            main.evaluate((element) => element.getBoundingClientRect().toJSON()),
            preview.evaluate((element) => element.getBoundingClientRect().toJSON()),
        ]);

        expect(Math.abs(mainBox.width - previewBox.width)).toBeLessThan(1);
        expect(Math.abs(previewBox.left - mainBox.right)).toBeLessThanOrEqual(1);
        await expect(main).toHaveCSS('border-right-style', 'solid');
        await expect(page.getByRole('heading', { name: 'Schrijven', exact: true })).toBeVisible();
    });

    test('post editor sections and controls stay within the mobile viewport', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openFixturePostEditor(page);

        const metaBox = page.locator('.teksttv-meta-box');
        const [overflow, bounds, panelBounds] = await Promise.all([
            metaBox.evaluate((element) => element.scrollWidth - element.clientWidth),
            metaBox.evaluate((element) => element.getBoundingClientRect().toJSON()),
            metaBox
                .locator(
                    '.teksttv-content-section, .teksttv-editor-preview, .teksttv-media-section, .teksttv-collapsible',
                )
                .evaluateAll((panels) => panels.map((panel) => panel.getBoundingClientRect().toJSON())),
        ]);
        expect(overflow).toBeLessThanOrEqual(1);
        expect(panelBounds.every((panel) => panel.left >= bounds.left && panel.right <= bounds.right + 1)).toBe(true);

        const imageCards = page.locator('.teksttv-image-card');
        await expect(imageCards).toHaveCount(3);
        const cardWidths = await imageCards.evaluateAll((cards) =>
            cards.map((card) => card.getBoundingClientRect().width),
        );
        expect(cardWidths.every((width) => width >= 80)).toBe(true);

        await expect(page.locator('#teksttv-active')).toHaveAccessibleName(/Toon op Tekst TV/);
        await expect(page.locator('#teksttv-add-images .dashicons')).toHaveCount(0);
        await expect(page.locator('#teksttv_content-html')).toHaveCount(0);
        await expect(page.getByText('Nieuwe slide', { exact: true })).toBeVisible();
        const editorToolbarHeight = await page
            .locator('#wp-teksttv_content-editor-container .mce-toolbar-grp')
            .evaluate((element) => element.getBoundingClientRect().height);
        expect(editorToolbarHeight).toBeLessThanOrEqual(60);
        const controlHeights = await Promise.all([
            page.locator('#teksttv-title').evaluate((element) => element.getBoundingClientRect().height),
            page.locator('#teksttv-add-images').evaluate((element) => element.getBoundingClientRect().height),
        ]);
        expect(controlHeights.every((height) => height >= 40)).toBe(true);

        const titleFooter = page.locator('.teksttv-title-footer');
        await expect(titleFooter).toBeHidden();
        await page.locator('#teksttv-title').fill('Korte kop');
        await expect(titleFooter).toBeVisible();
    });

    test('post editor updates the word count from TinyMCE keyup', async ({ page }) => {
        await openFixturePostEditor(page);
        const wordCount = page.locator('#teksttv-wordcount');

        await page.waitForFunction(() => Boolean(window.tinymce?.get('teksttv_content')));
        await expect(wordCount).toHaveText(/^5(?: \/ \d+)? woorden$/);

        // Settle initial timers so only keyup changes the count.
        await page.waitForTimeout(1_000);

        await page.evaluate(() => {
            // Exercise keyup without other editor events.
            const tinyMceEditor = window.tinymce?.get('teksttv_content');
            if (!tinyMceEditor) throw new Error('TinyMCE editor teksttv_content not found.');
            tinyMceEditor.setContent('<p>Twee woorden</p>', { no_events: true });
            tinyMceEditor.fire('keyup');
        });
        await expect(wordCount).toHaveText(/^2(?: \/ \d+)? woorden$/);
    });

    test('post editor exposes the preview enlargement control on keyboard focus', async ({ page }) => {
        await openFixturePostEditor(page);
        const enlarge = page.locator('#teksttv-preview-enlarge');
        await enlarge.focus();
        await expect(enlarge).toBeFocused();
        await expect(enlarge).toHaveCSS('opacity', '1');
    });

    test('live preview follows the Gutenberg post title', async ({ page }) => {
        await openFixturePostEditor(page);
        const previewTitle = async () => (await previewSlide(page))?.title;

        await page.locator('#teksttv-title').fill('');
        await editPost(page, { title: 'Eerste titel' });
        await expect.poll(previewTitle).toBe('Eerste titel');

        // No field update is pending now, so only the store subscription can update the preview.
        await editPost(page, { title: 'Live preview titel' });
        await expect.poll(previewTitle).toBe('Live preview titel');

        await page.locator('#teksttv-title').fill('Eigen kop');
        await expect.poll(previewTitle).toBe('Eigen kop');
    });

    test('end date reset follows the unsaved start date', async ({ page }) => {
        await openFixturePostEditor(page);
        await page.getByRole('button', { name: 'Planning' }).click();
        const reset = page.locator('#teksttv-date-end-reset');
        await expect(reset).toBeHidden();
        await page.locator('#teksttv-date-start').fill('2099-01-01');
        await expect(reset).toBeVisible();
        await reset.click();
        await expect(page.locator('#teksttv-date-end')).toHaveValue('2099-01-08');
    });

    test('live preview follows the Gutenberg featured image', async ({ page }) => {
        await openFixturePostEditor(page);
        const attachmentId = Number(
            await page.locator('#teksttv-images-list .teksttv-image-item').getAttribute('data-id'),
        );

        await editPost(page, { featured_media: attachmentId });
        await expect.poll(() => previewImage(page)).toMatch(/\.(jpe?g|png)$/);
        await expect(page.locator('#teksttv-sidebar-default-img')).toBeVisible();

        await editPost(page, { featured_media: 0 });
        await expect.poll(() => previewImage(page)).toBeNull();
    });

    test.describe('category image', () => {
        test.afterEach(reseedFixtures);

        test('preview default follows the category image that playout uses', async ({ page, runWordPressPHP }) => {
            const [category, url] = JSON.parse(
                await runWordPressPHP(`
                    $post = get_page_by_path('teksttv-smoke-post', OBJECT, 'post');
                    $image = get_post_meta($post->ID, '_teksttv_images', true)[0];
                    $category = wp_get_post_categories($post->ID)[0];
                    update_term_meta($category, \\TekstTV\\CategoryMeta::META_KEY, $image);
                    echo wp_json_encode([$category, \\TekstTV\\ArticleContent::get_sidebar_image_data($post->ID)['url']]);
                `),
            );
            expect(url).toMatch(/\.(jpe?g|png)$/);
            await openFixturePostEditor(page);
            const card = page.locator('#teksttv-sidebar-default-img');
            await expect.poll(() => previewImage(page)).toBe(url);
            await expect(card).toHaveAttribute('src', url);

            // Without the category the featured image is next, here none; with it the category image is back.
            await editPost(page, { categories: [] });
            await expect.poll(() => previewImage(page)).toBeNull();
            await expect(card).toHaveAttribute('src', '');
            await editPost(page, { categories: [category] });
            await expect(card).toHaveAttribute('src', url);
        });
    });

    test.describe('new post', () => {
        test.afterEach(reseedFixtures);

        test('AI generation is offered and sends the latest unsaved state after saving a new Gutenberg post without a reload', async ({
            page,
            runWordPressPHP,
        }) => {
            const regionTermId = Number(
                await runWordPressPHP(`
                    update_option('teksttv_ai_prompts', ['region_taxonomy' => 'category']);
                    $image = get_post_meta(get_page_by_path('teksttv-smoke-post', OBJECT, 'post')->ID, '_teksttv_images', true)[0];
                    update_term_meta(get_option('default_category'), \\TekstTV\\CategoryMeta::META_KEY, $image);
                    echo (term_exists('E2E Regio', 'category') ?: wp_insert_term('E2E Regio', 'category'))['term_id'];
                `),
            );
            await page.goto('/wp-admin/post-new.php');
            await showGutenbergMetaBoxes(page);

            const generateUrl = /\/teksttv\/v1\/generate/;
            await page.route(generateUrl, (route) =>
                route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        title: 'AI kop',
                        body: 'AI tekst',
                        checks: ['Zaterdag moet vrijdag zijn.'],
                    }),
                }),
            );

            await editPost(page, { title: 'Nieuw E2E concept', content: '<p>Opgeslagen E2E artikeltekst</p>' });
            await page.evaluate(() => {
                const browser = window as unknown as {
                    wp: { data: { dispatch(store: string): { savePost(): Promise<void> } } };
                };
                return browser.wp.data.dispatch('core/editor').savePost();
            });
            // The first save assigns the default category, whose image is now the default.
            await expect(page.locator('#teksttv-sidebar-default-img')).toHaveAttribute('src', /\.png$/);
            await editPost(page, {
                title: 'Onopgeslagen E2E titel',
                content: '<p>Onopgeslagen E2E artikeltekst</p>',
                categories: [regionTermId],
            });

            // Switching TekstTV on after the save offers to generate.
            const offer = page.waitForEvent('dialog');
            await page.getByText('Toon op Tekst TV').click();
            const dialog = await offer;
            expect(dialog.message()).toMatch(/^Wil je automatisch /);
            await dialog.dismiss();

            const requestPromise = page.waitForRequest(generateUrl, { timeout: 5000 });
            await page.getByRole('button', { name: 'Genereer kop & tekst' }).click();
            const request = await requestPromise;
            expect(request.postDataJSON()).toMatchObject({
                source_title: 'Onopgeslagen E2E titel',
                source_content: '<p>Onopgeslagen E2E artikeltekst</p>',
                region_terms: [regionTermId],
            });
            const finding = page.getByText('Zaterdag moet vrijdag zijn.');
            await expect(finding).toBeAttached();
            await expect(finding).toBeHidden();
            await page.getByText('Factcheck: 1 punt om te controleren').click();
            await expect(finding).toBeVisible();
        });
    });
});
