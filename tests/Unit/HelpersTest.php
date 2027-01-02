<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Helpers;

class HelpersTest extends TestCase
{
    public function test_field_id_normalizes_repeated_form_prefix_and_field(): void
    {
        $this->assertSame('teksttv-blocks-3-duration-text', Helpers::field_id('teksttv_blocks', 3, 'duration_text'));
    }


    #[DataProvider('clampIntProvider')]
    public function test_clamp_int(string $value, int $min, int $max, int $expected): void
    {
        $this->assertSame($expected, Helpers::clamp_int($value, $min, $max));
    }

    /**
     * @return array<string, array{string, int, int, int}>
     */
    public static function clampIntProvider(): array
    {
        return [
            'value within range is kept' => ['50', 1, 120, 50],
            'value above max is capped' => ['9999', 1, 120, 120],
            'value below min is raised' => ['0', 10, 500, 10],
            // A negative number must not flip to a large positive one.
            'negative value becomes the minimum' => ['-9999', 1, 120, 1],
        ];
    }

    public function test_duration_ms_clamps_legacy_override(): void
    {
        $this->assertSame(120000, Helpers::duration_ms('9999', 'teksttv_duration_text'));
    }

    public function test_duration_ms_clamps_legacy_option(): void
    {
        Functions\expect('get_option')->once()->with('teksttv_duration_text', 20)->andReturn(0);

        $this->assertSame(1000, Helpers::duration_ms(null, 'teksttv_duration_text'));
    }

    public function test_duration_ms_reads_default_from_duration_defaults(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_duration_image', Helpers::DURATION_DEFAULTS['teksttv_duration_image'])
            ->andReturnArg(1);

        $this->assertSame(7000, Helpers::duration_ms(null, 'teksttv_duration_image'));
    }

    public function test_fixed_duration_ms_clamps_direct_default(): void
    {
        $this->assertSame(120000, Helpers::fixed_duration_ms(null, 9999));
    }

    /**
     * @param list<int|string>|null $days
     */
    #[DataProvider('allowedOnDayProvider')]
    public function test_is_allowed_on_day(?array $days, ?string $date, bool $expected): void
    {
        $date = $date === null ? null : new \DateTimeImmutable($date);

        $this->assertSame($expected, Helpers::is_allowed_on_day($days, $date));
    }

    /**
     * @return array<string, array{list<int|string>|null, string|null, bool}>
     */
    public static function allowedOnDayProvider(): array
    {
        return [
            'null means every day' => [null, null, true],
            'empty list means no day' => [[], null, false],
            'listed day matches' => [['3'], '2026-04-08', true], // Wednesday
            'unlisted day does not match' => [['1', '5'], '2026-04-08', false],
            'integer day values match' => [[1, 2], '2026-04-06', true], // Monday
            'Sunday is day 7' => [['7'], '2026-04-12', true],
        ];
    }

    public function test_is_allowed_on_day_uses_current_datetime_when_no_date_given(): void
    {
        $monday = new \DateTimeImmutable('2026-04-06');
        Functions\expect('current_datetime')->once()->andReturn($monday);

        $this->assertTrue(Helpers::is_allowed_on_day(['1']));
    }


    #[DataProvider('dateInputProvider')]
    public function test_sanitize_date_input(string $input, string $expected): void
    {
        $this->assertSame($expected, Helpers::sanitize_date_input($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function dateInputProvider(): array
    {
        return [
            'strict calendar date is kept' => ['2026-07-23', '2026-07-23'],
            'impossible calendar date is rejected' => ['2026-02-31', ''],
            'non-date text is rejected' => ['not-a-date', ''],
        ];
    }


    public function test_is_within_date_range_returns_true_for_empty_strings(): void
    {
        $this->assertTrue(Helpers::is_within_date_range('', ''));
    }

    #[DataProvider('dateRangeProvider')]
    public function test_is_within_date_range(string $now, string $start, string $end, bool $expected): void
    {
        $tz = new \DateTimeZone('Europe/Amsterdam');
        Functions\expect('current_datetime')->once()->andReturn(new \DateTimeImmutable($now, $tz));
        Functions\expect('wp_timezone')->once()->andReturn($tz);

        $this->assertSame($expected, Helpers::is_within_date_range($start, $end));
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     */
    public static function dateRangeProvider(): array
    {
        return [
            'before start date' => ['2026-04-07 12:00:00', '2026-04-08', '', false],
            'after end date' => ['2026-04-10 12:00:00', '', '2026-04-09', false],
            'within range' => ['2026-04-07 12:00:00', '2026-04-01', '2026-04-30', true],
            'start date is inclusive' => ['2026-04-07 08:00:00', '2026-04-07', '', true],
            'end date is inclusive' => ['2026-04-07 23:00:00', '', '2026-04-07', true],
            'invalid start format is ignored' => ['2026-04-07 00:00:00', 'not-a-date', '', true],
        ];
    }


    public function test_is_block_scheduled_returns_false_for_explicit_empty_days(): void
    {
        $this->assertFalse(Helpers::is_block_scheduled(['days' => []]));
    }


    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $expected
     */
    #[DataProvider('schedulingFieldsProvider')]
    public function test_extract_scheduling_fields(array $raw, array $expected): void
    {
        $this->assertSame($expected, Helpers::extract_scheduling_fields($raw));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function schedulingFieldsProvider(): array
    {
        $dates = ['date_start' => '2026-04-01', 'date_end' => '2026-04-30'];

        return [
            'valid dates are kept' => [$dates, $dates + ['days' => []]],
            'selected days are kept' => [['days' => ['1', '3', '5']], ['days' => ['1', '3', '5']]],
            // A form with no day ticked submits no days key at all.
            'missing days key means no days' => [[], ['days' => []]],
            'explicit null days stays unrestricted' => [['days' => null], []],
        ];
    }


    /**
     * @param array<string, mixed> $filters
     * @param list<array<string, mixed>> $expected
     */
    #[DataProvider('taxQueryProvider')]
    public function test_build_tax_query(array $filters, array $expected): void
    {
        $this->assertSame($expected, Helpers::build_tax_query($filters));
    }

    /**
     * @return array<string, array{array<string, mixed>, list<array<string, mixed>>}>
     */
    public static function taxQueryProvider(): array
    {
        return [
            'no filters give no clauses' => [[], []],
            'one taxonomy becomes a term_id clause' => [
                ['category' => [1, 5, 10]],
                [['taxonomy' => 'category', 'field' => 'term_id', 'terms' => [1, 5, 10]]],
            ],
            'each taxonomy gets its own clause' => [
                ['category' => [1], 'post_tag' => [3, 4]],
                [
                    ['taxonomy' => 'category', 'field' => 'term_id', 'terms' => [1]],
                    ['taxonomy' => 'post_tag', 'field' => 'term_id', 'terms' => [3, 4]],
                ],
            ],
            'zero term IDs drop the clause' => [['category' => [0, 0]], []],
            'string term IDs are cast to int' => [
                ['category' => ['5', '10']],
                [['taxonomy' => 'category', 'field' => 'term_id', 'terms' => [5, 10]]],
            ],
        ];
    }


    #[DataProvider('countWordsProvider')]
    public function test_count_words(string $text, int $expected): void
    {
        $this->assertSame($expected, Helpers::count_words($text));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function countWordsProvider(): array
    {
        return [
            'regular text' => ['Dit is een test zin', 5],
            'empty string' => ['', 0],
            'Dutch text with special characters' => ['café résumé über straße', 4],
        ];
    }

    #[DataProvider('terminalPeriodProvider')]
    public function test_ensure_terminal_period(string $input, string $expected): void
    {
        $this->assertSame($expected, Helpers::ensure_terminal_period($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function terminalPeriodProvider(): array
    {
        return [
            'empty string stays empty' => [" \t\n", ''],
            'missing punctuation gets period' => ['Het bericht stopt hier', 'Het bericht stopt hier.'],
            'text is trimmed before period is added' => ['  Het bericht stopt hier  ', 'Het bericht stopt hier.'],
            'existing period is preserved' => ['Het bericht is klaar.', 'Het bericht is klaar.'],
            'existing question mark is preserved' => ['Komt er extra toezicht?', 'Komt er extra toezicht?'],
            'existing exclamation mark is preserved' => ['De weg is weer open!', 'De weg is weer open!'],
            'existing ellipsis is preserved' => ['Het onderzoek loopt…', 'Het onderzoek loopt…'],
            'closing quote after punctuation is kept' => ['"Het besluit is genomen."', '"Het besluit is genomen."'],
            'period is added after closing bracket' => ['De weg gaat dicht (A58)', 'De weg gaat dicht (A58).'],
            'trailing comma becomes period' => ['De vergadering start morgen,', 'De vergadering start morgen.'],
            'comma before quote becomes period' => ['Hij zei "ja,"', 'Hij zei "ja."'],
            'comma after quote becomes period' => ['Hij zei "ja",', 'Hij zei "ja."'],
            'colon before quote becomes period' => ['Hij zei "ja:"', 'Hij zei "ja."'],
            'comma before bracket becomes period' => ['De weg gaat dicht (A58,)', 'De weg gaat dicht (A58).'],
            'comma after bracket becomes period' => ['De weg gaat dicht (A58),', 'De weg gaat dicht (A58).'],
            'comma between quote and bracket becomes period' => ['Hij zei ("ja,")', 'Hij zei ("ja").'],
        ];
    }

    public function test_get_date_range_meta_query_structure(): void
    {
        $now = new \DateTimeImmutable('2026-04-07');
        Functions\expect('current_datetime')->once()->andReturn($now);

        $this->assertSame([
            'relation' => 'AND',
            [
                'relation' => 'OR',
                ['key' => '_teksttv_date_start', 'compare' => 'NOT EXISTS'],
                ['key' => '_teksttv_date_start', 'value' => '', 'compare' => '='],
                [
                    'key' => '_teksttv_date_start',
                    'value' => '2026-04-07',
                    'compare' => '<=',
                    'type' => 'DATE',
                ],
            ],
            [
                'relation' => 'OR',
                ['key' => '_teksttv_date_end', 'compare' => 'NOT EXISTS'],
                ['key' => '_teksttv_date_end', 'value' => '', 'compare' => '='],
                [
                    'key' => '_teksttv_date_end',
                    'value' => '2026-04-07',
                    'compare' => '>=',
                    'type' => 'DATE',
                ],
            ],
        ], Helpers::get_date_range_meta_query());
    }


    public function test_get_active_campaigns_filters_by_channel(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_campaigns', [])
            ->andReturn([
                ['channels' => ['tv1'], 'name' => 'A'],
                ['channels' => ['tv2'], 'name' => 'B'],
                ['channels' => ['tv1', 'tv2'], 'name' => 'C'],
            ]);

        $result = Helpers::get_active_campaigns('tv1');
        $names = array_column($result, 'name');

        $this->assertContains('A', $names);
        $this->assertContains('C', $names);
        $this->assertNotContains('B', $names);
    }

    public function test_get_active_campaigns_filters_by_date_range(): void
    {
        Functions\expect('current_datetime')->andReturn(new \DateTimeImmutable('2026-04-07 12:00:00'));
        Functions\expect('wp_timezone')->andReturn(new \DateTimeZone('UTC'));
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_campaigns', [])
            ->andReturn([
                ['channels' => ['tv1'], 'name' => 'Active', 'date_start' => '2026-04-01', 'date_end' => '2026-04-30'],
                ['channels' => ['tv1'], 'name' => 'Expired', 'date_start' => '2026-03-01', 'date_end' => '2026-03-31'],
                ['channels' => ['tv1'], 'name' => 'Future', 'date_start' => '2026-05-01', 'date_end' => '2026-05-31'],
            ]);

        $result = Helpers::get_active_campaigns('tv1');
        $names = array_column($result, 'name');

        $this->assertContains('Active', $names);
        $this->assertNotContains('Expired', $names);
        $this->assertNotContains('Future', $names);
    }

    public function test_get_active_campaigns_filters_by_days_of_week(): void
    {
        Functions\expect('current_datetime')->andReturn(new \DateTimeImmutable('2026-04-07 12:00:00'));
        Functions\expect('wp_timezone')->andReturn(new \DateTimeZone('UTC'));
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_campaigns', [])
            ->andReturn([
                ['channels' => ['tv1'], 'name' => 'TueOnly', 'days' => ['2']],
                ['channels' => ['tv1'], 'name' => 'WeekendOnly', 'days' => ['6', '7']],
                ['channels' => ['tv1'], 'name' => 'NoDays'],
            ]);

        $result = Helpers::get_active_campaigns('tv1');
        $names = array_column($result, 'name');

        $this->assertContains('TueOnly', $names);
        $this->assertContains('NoDays', $names);
        $this->assertNotContains('WeekendOnly', $names);
    }


    public function test_get_image_data_returns_null_when_no_url(): void
    {
        Functions\expect('wp_get_attachment_image_url')
            ->once()
            ->with(999, 'large')
            ->andReturn(false);

        $this->assertNull(Helpers::get_image_data(999));
    }

    public function test_get_image_data_returns_url_only_when_no_extras(): void
    {
        Functions\expect('wp_get_attachment_image_url')
            ->once()
            ->with(42, 'large')
            ->andReturn('https://example.com/img.jpg');
        Functions\expect('wp_get_attachment_caption')
            ->once()
            ->with(42)
            ->andReturn(' &nbsp; ');
        Functions\expect('apply_filters')->andReturnUsing(function ($tag, $value) {
            return $tag === 'teksttv_image_url' ? $value : '';
        });

        $result = Helpers::get_image_data(42);

        $this->assertSame(['url' => 'https://example.com/img.jpg'], $result);
    }

    public function test_get_image_data_includes_caption_and_attribution_as_plain_text(): void
    {
        Functions\expect('wp_get_attachment_image_url')->andReturn('https://example.com/img.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('Lode &amp; Nivek op &apos;Breda Barst&apos; ');
        Functions\expect('apply_filters')->andReturn(' Caf&eacute; Boerke &#8211; BredaNu');

        $result = Helpers::get_image_data(42);

        $this->assertSame("Lode & Nivek op 'Breda Barst'", $result['caption']);
        $this->assertSame('Café Boerke – BredaNu', $result['attribution']);
    }

    public function test_get_image_data_uses_custom_size(): void
    {
        Functions\expect('wp_get_attachment_image_url')
            ->once()
            ->with(42, 'thumbnail')
            ->andReturn('https://example.com/thumb.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('');
        Functions\expect('apply_filters')->andReturnUsing(function ($tag, $value) {
            return $tag === 'teksttv_image_url' ? $value : '';
        });

        $result = Helpers::get_image_data(42, 'thumbnail');

        $this->assertSame('https://example.com/thumb.jpg', $result['url']);
    }


    public function test_ai_supported_memoizes_a_supported_probe_result(): void
    {
        Functions\when('get_option')->alias(function ($key, $default = false) {
            return $key === 'teksttv_features' ? ['ai_generate'] : $default;
        });
        Functions\expect('wp_supports_ai')->once()->andReturn(true);
        Functions\expect('wp_ai_client_prompt')->once()->andReturn(self::mockAiBuilder());
        Functions\expect('wp_die')->never();

        $this->assertTrue(Helpers::ai_supported());
        Helpers::require_ai_supported();
    }

    public function test_ai_supported_memoizes_an_unsupported_probe_result(): void
    {
        Functions\when('get_option')->alias(function ($key, $default = false) {
            return $key === 'teksttv_features' ? ['ai_generate'] : $default;
        });
        Functions\expect('wp_supports_ai')->once()->andReturn(true);
        Functions\expect('wp_ai_client_prompt')->once()->andReturn(self::mockUnsupportedAiBuilder());

        $this->assertFalse(Helpers::ai_supported());
        $this->assertFalse(Helpers::ai_supported());
    }

    public function test_get_ai_prompts_returns_defaults_when_empty(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_ai_prompts', [])
            ->andReturn([]);

        $result = Helpers::get_ai_prompts();

        $this->assertSame(100, $result['word_limit']);
        $this->assertSame(40, $result['title_char_limit']);
        $this->assertSame(50, $result['min_input_words']);
        $this->assertTrue($result['ensure_terminal_period']);
        $this->assertTrue($result['fact_check']);
        $this->assertNotEmpty($result['system']);
        $this->assertNotEmpty($result['prompt_title']);
        $this->assertNotEmpty($result['prompt_body']);
    }

    public function test_get_ai_prompts_uses_saved_values(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_ai_prompts', [])
            ->andReturn([
                'system' => 'Custom system prompt',
                'word_limit' => 200,
                'title_char_limit' => 50,
                'model' => 'anthropic/claude-3',
                'ensure_terminal_period' => false,
            ]);

        $result = Helpers::get_ai_prompts();

        $this->assertSame('Custom system prompt', $result['system']);
        $this->assertSame(200, $result['word_limit']);
        $this->assertSame(50, $result['title_char_limit']);
        $this->assertSame('anthropic/claude-3', $result['model']);
        $this->assertFalse($result['ensure_terminal_period']);
    }

    public function test_get_ai_prompts_clamps_out_of_range_limits(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_ai_prompts', [])
            ->andReturn([
                'word_limit' => 9999,
                'word_limit_photo' => 9999,
                'title_char_limit' => 9999,
                'min_input_words' => 9999,
            ]);

        $result = Helpers::get_ai_prompts();

        $this->assertSame(500, $result['word_limit']);
        $this->assertSame(500, $result['word_limit_photo']);
        $this->assertSame(100, $result['title_char_limit']);
        $this->assertSame(500, $result['min_input_words']);
    }

    public function test_normalize_ai_prompt_settings_preserves_photo_inheritance_marker(): void
    {
        $limits = Helpers::normalize_ai_prompt_settings([
            'word_limit' => 250,
            'word_limit_photo' => 0,
        ]);

        $this->assertSame(250, $limits['word_limit']);
        $this->assertSame(0, $limits['word_limit_photo']);
    }

    public function test_normalize_ai_prompt_settings_clamps_positive_photo_word_limit(): void
    {
        foreach ([1 => 10, 9 => 10, 10 => 10, 500 => 500, 501 => 500] as $input => $expected) {
            $limits = Helpers::normalize_ai_prompt_settings(['word_limit_photo' => $input]);

            $this->assertSame($expected, $limits['word_limit_photo'], 'Input ' . $input);
        }
    }

    public function test_get_ai_prompts_resolves_photo_inheritance_marker(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_ai_prompts', [])
            ->andReturn([
                'word_limit' => 250,
                'word_limit_photo' => 0,
            ]);

        $result = Helpers::get_ai_prompts();

        $this->assertSame(250, $result['word_limit_photo']);
    }

    public function test_get_ai_prompts_clamps_photo_word_limit_below_minimum(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_ai_prompts', [])
            ->andReturn(['word_limit_photo' => 1]);

        $result = Helpers::get_ai_prompts();

        $this->assertSame(10, $result['word_limit_photo']);
    }


    public function test_get_commercial_blocks_skips_malformed_entries(): void
    {
        Functions\expect('get_option')
            ->once()
            ->with('teksttv_commercial_blocks', [])
            ->andReturn([
                ['id' => 'cblock_aaa', 'label' => 'Sponsors'],
                ['id' => '', 'label' => 'Geen id'],
                ['id' => 'cblock_ccc', 'label' => ''],
                'legacy-string',
            ]);

        $this->assertSame(
            [['id' => 'cblock_aaa', 'label' => 'Sponsors']],
            Helpers::get_commercial_blocks()
        );
    }

    public function test_commercial_block_id_matches_stored_reference_format(): void
    {
        $this->assertSame(
            'grp_e881053494ad',
            Helpers::commercial_block_id('Sponsors')
        );
        $this->assertNotSame(
            Helpers::commercial_block_id('Sponsors'),
            Helpers::commercial_block_id('Partners')
        );
    }
}
