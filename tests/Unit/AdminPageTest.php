<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use TekstTV\AdminPage;
use TekstTV\Helpers;

class AdminPageTest extends TestCase
{
    /**
     * @param list<string> $features
     */
    #[DataProvider('contentMenuProvider')]
    public function test_register_menu_adds_content_page_only_with_ai_and_capability(bool $can_manage_content, array $features, bool $expected): void
    {
        $submenu_slugs = $this->stubMenuRegistration($can_manage_content, $features);

        AdminPage::register_menu();

        if ($expected) {
            $this->assertContains('teksttv-content', $submenu_slugs());
        } else {
            $this->assertNotContains('teksttv-content', $submenu_slugs());
        }
    }

    /**
     * @return array<string, array{bool, list<string>, bool}>
     */
    public static function contentMenuProvider(): array
    {
        return [
            'AI on and capability: page is added' => [true, ['ai_generate'], true],
            'AI feature off: page is skipped' => [true, [], false],
            'no content capability: page is skipped' => [false, ['ai_generate'], false],
        ];
    }

    #[DataProvider('previewOriginProvider')]
    public function test_preview_url_shares_site_origin(string $preview_url, string $site_url, bool $expected): void
    {
        Functions\when('wp_parse_url')->alias(fn ($url, $comp = -1) => parse_url($url, $comp));

        $this->assertSame($expected, AdminPage::preview_url_shares_site_origin($preview_url, $site_url));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function previewOriginProvider(): array
    {
        return [
            'exact origin' => ['https://bredanu.nl/preview', 'https://bredanu.nl', true],
            'different scheme' => ['http://bredanu.nl/preview', 'https://bredanu.nl', false],
            'different port' => ['https://bredanu.nl:8443/preview', 'https://bredanu.nl', false],
            'explicit default https port' => ['https://bredanu.nl:443/preview', 'https://bredanu.nl', true],
            'explicit default http port' => ['http://bredanu.nl:80/preview', 'http://bredanu.nl', true],
            'separate host' => ['https://bredanu.teksttv.pages.dev/bredanu/preview', 'https://bredanu.nl', false],
            'empty preview URL' => ['', 'https://bredanu.nl', false],
            'invalid URL' => ['not a valid URL', 'https://bredanu.nl', false],
            'host case is ignored' => ['https://BredaNU.nl/preview', 'https://bredanu.nl', true],
            'percent-encoded host is decoded' => ['https://%62redanu.nl/preview', 'https://bredanu.nl', true],
            'Unicode host matches its punycode form' => ['https://bücher.example/preview', 'https://xn--bcher-kva.example', true],
            'nontransitional IDN processing' => ['https://faß.de/preview', 'https://xn--fa-hia.de', true],
        ];
    }

    /** @return array<string, array{string, string, bool}> */
    public static function savedAiChoices(): array
    {
        return [
            'not listed' => ['gone', 'openai/ft-model', true],
            'listed' => ['openai', 'openai/gpt-4.1-mini', false],
            'automatic' => ['', '', false],
        ];
    }

    /**
     * @param array<string, string> $saved
     * @param list<array{name: string, label: string, terms: array<int, string>}> $all_taxonomies
     */
    private function renderPromptsPage(array $saved, array $all_taxonomies): string
    {
        $this->stubPromptsPage($saved);
        $prompts = Helpers::get_ai_prompts();
        $ai_models = ['openai' => ['label' => 'OpenAI', 'models' => ['gpt-4.1-mini' => 'GPT-4.1 mini']]];

        ob_start();
        include dirname(__DIR__, 2) . '/src/views/prompts-page.php';
        return (string) ob_get_clean();
    }

    /** @param array<string, string> $saved */
    private function stubPromptsPage(array $saved): void
    {
        Functions\stubEscapeFunctions();
        Functions\when('get_option')->alias(fn ($key, $default = false) => $key === 'teksttv_ai_prompts' ? $saved : $default);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('wp_kses')->returnArg();
        Functions\when('settings_fields')->justReturn(null);
        Functions\when('checked')->justReturn(null);
        Functions\when('submit_button')->justReturn(null);
        Functions\when('selected')->alias(static function (mixed $selected, mixed $current = true): void {
            echo $selected === $current ? ' selected' : '';
        });
    }

    #[DataProvider('savedAiChoices')]
    public function test_prompts_page_keeps_a_saved_provider_and_model_that_discovery_does_not_list(string $provider, string $model, bool $unlisted): void
    {
        $html = $this->renderPromptsPage(['provider' => $provider, 'model' => $model], []);

        if ($unlisted) {
            $this->assertStringContainsString('<option value="gone" selected>gone (niet beschikbaar)</option>', $html);
            $this->assertStringContainsString('<option value="openai/ft-model" selected>openai/ft-model (niet beschikbaar)</option>', $html);
        } else {
            $this->assertStringNotContainsString('(niet beschikbaar)', $html);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function savedRegionTaxonomies(): array
    {
        return [
            'not listed' => ['regio', true],
            'listed' => ['category', false],
        ];
    }

    #[DataProvider('savedRegionTaxonomies')]
    public function test_prompts_page_keeps_a_saved_region_taxonomy_that_is_not_listed(string $region, bool $unlisted): void
    {
        $html = $this->renderPromptsPage(['region_taxonomy' => $region], [['name' => 'category', 'label' => 'Category', 'terms' => [1 => 'Nieuws']]]);

        if ($unlisted) {
            $this->assertStringContainsString('<option value="regio" selected>regio (niet beschikbaar)</option>', $html);
        } else {
            $this->assertStringNotContainsString('(niet beschikbaar)', $html);
        }
    }

    public function test_prompts_page_shows_a_stored_zero_photo_limit(): void
    {
        // The runtime config resolves 0 to the general limit; the form must not save that back.
        $this->stubPromptsPage(['word_limit' => '100', 'word_limit_photo' => '0']);
        Functions\when('wp_supports_ai')->justReturn(false);
        Functions\when('get_object_taxonomies')->justReturn([]);
        Functions\when('admin_url')->returnArg();

        ob_start();
        AdminPage::render_prompts_page();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('name="teksttv_ai_prompts[word_limit_photo]" value="0"', $html);
    }

    public function test_sanitize_ai_prompts_preserves_omitted_technical_fields(): void
    {
        Functions\when('sanitize_textarea_field')->alias(fn ($s) => $s);
        Functions\expect('current_user_can')->once()->with('manage_teksttv')->andReturn(false);

        $stored = [
            'provider' => 'openai',
            'model' => 'openai/gpt-5',
            'region_taxonomy' => 'regio',
            'temperature' => 0.7,
            'top_p' => 0.9,
            'max_tokens' => 4096,
            'system' => 'Oude system prompt',
        ];
        Functions\expect('get_option')->once()->with('teksttv_ai_prompts', [])->andReturn($stored);

        // Simulate the reduced form for an editorial role.
        $result = AdminPage::sanitize_ai_prompts([
            'system' => 'Nieuwe system prompt',
            'prompt_title' => 'Titel prompt',
            'prompt_body' => 'Body prompt',
        ]);

        $this->assertSame('Nieuwe system prompt', $result['system']);
        // Omitted privileged fields keep their values.
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('openai/gpt-5', $result['model']);
        $this->assertSame('regio', $result['region_taxonomy']);
        $this->assertArrayNotHasKey('temperature', $result);
        $this->assertArrayNotHasKey('top_p', $result);
        $this->assertArrayNotHasKey('max_tokens', $result);
    }

    public function test_sanitize_ai_prompts_rejects_privileged_fields_without_manage_capability(): void
    {
        Functions\when('sanitize_textarea_field')->alias(fn ($s) => $s);
        Functions\expect('current_user_can')->once()->with('manage_teksttv')->andReturn(false);

        $stored = [
            'region_taxonomy' => 'regio',
            'provider' => 'openai',
            'model' => 'openai/gpt-5',
            'system' => 'Oude system prompt',
        ];
        Functions\expect('get_option')->once()->with('teksttv_ai_prompts', [])->andReturn($stored);

        $result = AdminPage::sanitize_ai_prompts([
            'system' => 'Nieuwe system prompt',
            'region_taxonomy' => 'verborgen-regio',
            'provider' => 'other-provider',
            'model' => 'other-provider/expensive-model',
        ]);

        $this->assertSame('Nieuwe system prompt', $result['system']);
        $this->assertSame('regio', $result['region_taxonomy']);
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('openai/gpt-5', $result['model']);
    }

    public function test_sanitize_ai_prompts_accepts_privileged_fields_with_manage_capability(): void
    {
        Functions\when('sanitize_textarea_field')->alias(fn ($s) => $s);
        Functions\expect('current_user_can')->once()->with('manage_teksttv')->andReturn(true);
        Functions\expect('get_option')->once()->with('teksttv_ai_prompts', [])->andReturn([]);

        $result = AdminPage::sanitize_ai_prompts([
            'region_taxonomy' => 'regio',
            'provider' => 'openai',
            'model' => 'openai/gpt-5',
        ]);

        $this->assertSame('regio', $result['region_taxonomy']);
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('openai/gpt-5', $result['model']);
    }

    public function test_sanitize_ai_prompts_non_array_input_keeps_current(): void
    {
        $stored = ['provider' => 'openai', 'model' => 'openai/gpt-5'];
        Functions\expect('get_option')->once()->with('teksttv_ai_prompts', [])->andReturn($stored);

        $this->assertSame($stored, AdminPage::sanitize_ai_prompts('not an array'));
    }

    #[TestWith(['ensure_terminal_period'])]
    #[TestWith(['fact_check'])]
    public function test_sanitize_ai_prompts_normalizes_toggle(string $toggle): void
    {
        Functions\when('sanitize_textarea_field')->returnArg();
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('get_option')->justReturn([]);

        $enabled = AdminPage::sanitize_ai_prompts([$toggle => '1']);
        $disabled = AdminPage::sanitize_ai_prompts([$toggle => '0']);

        $this->assertTrue($enabled[$toggle]);
        $this->assertFalse($disabled[$toggle]);
    }

    /**
     * @param list<array{slug: string, label: string}> $expected
     */
    #[DataProvider('channelsProvider')]
    public function test_sanitize_channels(mixed $input, array $expected): void
    {
        Functions\when('add_settings_error')->justReturn(null);

        $this->assertSame($expected, AdminPage::sanitize_channels($input));
    }

    /**
     * @return array<string, array{mixed, list<array{slug: string, label: string}>}>
     */
    public static function channelsProvider(): array
    {
        return [
            'duplicate slug keeps the first channel' => [
                [
                    ['slug' => 'tv1', 'label' => 'TV 1'],
                    ['slug' => 'tv1', 'label' => 'Duplicaat'],
                    ['slug' => 'tv2', 'label' => 'TV 2'],
                ],
                [['slug' => 'tv1', 'label' => 'TV 1'], ['slug' => 'tv2', 'label' => 'TV 2']],
            ],
            // The invalid row comes first: later rows must still be read.
            'empty slug is skipped' => [
                [['slug' => '', 'label' => 'No Slug'], ['slug' => 'tv1', 'label' => 'Valid']],
                [['slug' => 'tv1', 'label' => 'Valid']],
            ],
            'slug is sanitized' => [
                [['slug' => 'TV-1 Test!', 'label' => 'Test']],
                [['slug' => 'tv-1test', 'label' => 'Test']],
            ],
            'rows without slug or label are skipped' => [[['slug' => 'tv1'], ['label' => 'No slug'], []], []],
            'non-array input gives no channels' => ['not an array', []],
        ];
    }

    public function test_render_days_row_checks_all_days_for_absent_restriction(): void
    {
        $this->assertSame(7, substr_count($this->renderDaysRow(null), 'checked="checked"'));
    }

    public function test_render_days_row_leaves_all_days_unchecked_for_empty_selection(): void
    {
        $this->assertStringNotContainsString('checked="checked"', $this->renderDaysRow([]));
    }

    public function test_sanitize_registry_items_preserves_unregistered_stored_rows(): void
    {
        $stored = [
            ['type' => 'addon_weather', 'location' => 'Breda'],
        ];
        Functions\expect('get_option')->once()->with('teksttv_loop_tv1', [])->andReturn($stored);

        [$items, $preserved] = self::callPrivate(
            AdminPage::class,
            'sanitize_registry_items',
            [[], 'teksttv_loop_tv1', 'loop']
        );

        $this->assertTrue($preserved);
        $this->assertSame($stored, $items);
    }

    public function test_sanitize_registry_items_does_not_restore_registered_removed_rows(): void
    {
        \TekstTV\BlockRegistry::register('test_registered_row', [
            'save' => static fn (array $raw): array => $raw,
        ]);
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_loop_tv1', [])
            ->andReturn([['type' => 'test_registered_row', 'value' => 'removed']]);

        [$items, $preserved] = self::callPrivate(
            AdminPage::class,
            'sanitize_registry_items',
            [[], 'teksttv_loop_tv1', 'loop']
        );

        $this->assertFalse($preserved);
        $this->assertSame([], $items);
    }

    public function test_sanitize_registry_items_restores_unregistered_rows_at_stored_positions(): void
    {
        \TekstTV\BlockRegistry::register('test_order_a', [
            'context' => 'loop',
            'save' => static fn (array $raw): array => ['value' => $raw['value']],
        ]);
        \TekstTV\BlockRegistry::register('test_order_b', [
            'context' => 'loop',
            'save' => static fn (array $raw): array => ['value' => $raw['value']],
        ]);

        Functions\expect('get_option')
            ->once()
            ->with('teksttv_loop_tv1', [])
            ->andReturn([
                ['type' => 'addon_first'],
                ['type' => 'test_order_a', 'value' => 'old-a'],
                ['type' => 'addon_middle'],
                ['type' => 'test_order_b', 'value' => 'old-b'],
                ['type' => 'addon_last'],
            ]);

        [$items, $preserved] = self::callPrivate(
            AdminPage::class,
            'sanitize_registry_items',
            [
                [
                    ['type' => 'test_order_a', 'value' => 'new-a'],
                    ['type' => 'test_order_b', 'value' => 'new-b'],
                ],
                'teksttv_loop_tv1',
                'loop',
            ]
        );

        $this->assertTrue($preserved);
        $this->assertSame(
            ['addon_first', 'test_order_a', 'addon_middle', 'test_order_b', 'addon_last'],
            array_column($items, 'type')
        );
        $this->assertSame('new-a', $items[1]['value']);
        $this->assertSame('new-b', $items[3]['value']);
    }

    public function test_sanitize_registry_items_rejects_registered_type_from_other_context(): void
    {
        \TekstTV\BlockRegistry::register('test_loop_context', [
            'context' => 'loop',
            'save' => static fn (array $raw): array => ['value' => $raw['value']],
        ]);
        \TekstTV\BlockRegistry::register('test_ticker_context', [
            'context' => 'ticker',
            'save' => static fn (array $raw): array => ['value' => $raw['value']],
        ]);
        Functions\expect('get_option')->once()->with('teksttv_loop_tv1', [])->andReturn([]);

        [$items, $preserved] = self::callPrivate(
            AdminPage::class,
            'sanitize_registry_items',
            [
                [
                    ['type' => 'test_loop_context', 'value' => 'allowed'],
                    ['type' => 'test_ticker_context', 'value' => 'rejected'],
                ],
                'teksttv_loop_tv1',
                'loop',
            ]
        );

        $this->assertFalse($preserved);
        $this->assertSame(['test_loop_context'], array_column($items, 'type'));
    }

    /**
     * @param list<string> $features
     * @return callable(): list<string>
     */
    private function stubMenuRegistration(bool $can_manage_content = true, array $features = ['ai_generate']): callable
    {
        $submenu_slugs = [];
        Functions\when('get_option')->alias(static function (string $key, mixed $default = false) use ($features): mixed {
            return match ($key) {
                'teksttv_channels' => [['slug' => 'tv1', 'label' => 'TV 1']],
                'teksttv_features' => $features,
                default => $default,
            };
        });
        if ($can_manage_content) {
            Functions\when('current_user_can')->justReturn(true);
        } else {
            Functions\expect('current_user_can')->once()->with('manage_teksttv_content')->andReturn(false);
        }
        Functions\when('add_menu_page')->justReturn(null);
        Functions\when('add_submenu_page')->alias(
            static function (
                mixed $parent_slug,
                mixed $page_title,
                mixed $menu_title,
                mixed $capability,
                mixed $menu_slug
            ) use (&$submenu_slugs): void {
                $submenu_slugs[] = (string) $menu_slug;
            }
        );
        Functions\when('remove_submenu_page')->justReturn(null);
        // Model discovery is remote; only the page load runs it.
        Functions\expect('wp_ai_client_prompt')->never();

        return static function () use (&$submenu_slugs): array {
            return $submenu_slugs;
        };
    }

    /** @param list<string>|null $days */
    private function renderDaysRow(?array $days): string
    {
        return $this->captureRender(function () use ($days): void {
            AdminPage::render_days_row('days[]', $days);
        });
    }

    private function captureRender(callable $render): string
    {
        Functions\when('esc_attr')->alias(fn ($value) => $value);
        Functions\when('esc_html')->alias(fn ($value) => $value);
        Functions\when('checked')->alias(function ($checked, $current = true, $echo = true) {
            $result = $checked === $current ? 'checked="checked"' : '';
            if ($echo) {
                echo $result;
            }
            return $result;
        });

        ob_start();
        try {
            $render();
            return (string) ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    }
}
