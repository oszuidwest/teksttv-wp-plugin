<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\AiGenerator;

class AiGeneratorTest extends TestCase
{
    /** Pin user 7 to rate-limit bucket teksttv_ai_rate_7_2. */
    private static function stubRateLimitTime(): void
    {
        Functions\when('TekstTV\\time')->justReturn(120);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function aiConfig(array $overrides = []): array
    {
        return $overrides + [
            'system' => 'Test',
            'prompt_title' => 'Schrijf kop',
            'prompt_body' => 'Vat samen',
            'word_limit' => 100,
            'word_limit_photo' => 100,
            'title_char_limit' => 40,
            'min_input_words' => 0,
            'ensure_terminal_period' => true,
            'fact_check' => true,
            'region_taxonomy' => '',
            'provider' => '',
            'model' => '',
        ];
    }

    public function test_supports_text_generation_returns_false_when_ai_is_disabled(): void
    {
        Functions\expect('wp_supports_ai')->once()->andReturn(false);
        Functions\expect('wp_ai_client_prompt')->never();

        $this->assertFalse(AiGenerator::supports_text_generation(self::aiConfig()));
    }

    public function test_supports_text_generation_returns_false_without_a_matching_provider(): void
    {
        Functions\expect('wp_supports_ai')->once()->andReturn(true);
        Functions\expect('wp_ai_client_prompt')->once()->andReturn(self::mockUnsupportedAiBuilder());

        $this->assertFalse(AiGenerator::supports_text_generation(self::aiConfig()));
    }

    public function test_support_check_uses_model_preference_and_bounded_output(): void
    {
        Functions\expect('wp_supports_ai')->once()->andReturn(true);

        $builder = self::mockAiBuilder();
        $builder->shouldReceive('using_model_preference')
            ->with(['anthropic', 'claude-sonnet'])
            ->once()
            ->andReturnSelf();
        Functions\expect('wp_ai_client_prompt')->once()->andReturn($builder);

        $this->assertTrue(AiGenerator::supports_text_generation(self::aiConfig([
            'model' => 'anthropic/claude-sonnet',
        ])));
    }

    public function test_within_rate_limit_reserves_multiple_requests_with_atomic_object_cache_increment(): void
    {
        self::stubRateLimitTime();
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\expect('wp_cache_add')->once()->with('teksttv_ai_rate_7_2', 0, 'teksttv_ai_rate', 60)->andReturn(true);
        // The limit itself remains allowed.
        Functions\expect('wp_cache_incr')->once()->with('teksttv_ai_rate_7_2', 2, 'teksttv_ai_rate')->andReturn(AiGenerator::REQUESTS_PER_MINUTE);

        $this->assertTrue(AiGenerator::within_rate_limit(7, 2));
    }

    public function test_within_rate_limit_blocks_when_incr_exceeds_limit(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_cache_add')->justReturn(true);
        Functions\expect('wp_cache_incr')->andReturn(AiGenerator::REQUESTS_PER_MINUTE + 1);

        $this->assertFalse(AiGenerator::within_rate_limit(7));
    }

    public function test_within_rate_limit_fails_closed_when_incr_fails(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(true);
        Functions\when('wp_cache_add')->justReturn(true);
        Functions\expect('wp_cache_incr')->andReturn(false);
        // Fail closed before an uncounted paid request.
        Functions\expect('error_log')->once()->andReturn(true);

        $this->assertFalse(AiGenerator::within_rate_limit(7));
    }

    public function test_within_rate_limit_falls_back_to_transient_without_object_cache(): void
    {
        self::stubRateLimitTime();
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\expect('get_transient')->once()->with('teksttv_ai_rate_7_2')->andReturn(3);
        Functions\expect('set_transient')->once()->with('teksttv_ai_rate_7_2', 5, 60)->andReturn(true);

        $this->assertTrue(AiGenerator::within_rate_limit(7, 2));
    }

    public function test_within_rate_limit_fails_closed_when_transient_write_fails(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('get_transient')->justReturn(3);
        Functions\expect('set_transient')->once()->andReturn(false);
        Functions\expect('error_log')->once()->andReturn(true);

        $this->assertFalse(AiGenerator::within_rate_limit(7));
    }

    public function test_within_rate_limit_transient_resets_at_fixed_window_boundary(): void
    {
        $now = 60;
        $counts = [];
        $writes = [];

        Functions\when('TekstTV\\time')->alias(static function () use (&$now): int {
            return $now;
        });
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('get_transient')->alias(static function (string $key) use (&$counts): int|false {
            return $counts[$key] ?? false;
        });
        Functions\when('set_transient')->alias(
            static function (string $key, int $count, int $expiration) use (&$counts, &$writes): bool {
                $counts[$key] = $count;
                $writes[] = [$key, $count, $expiration];
                return true;
            }
        );

        // Start two below the limit, then cross it.
        $counts['teksttv_ai_rate_7_1'] = AiGenerator::REQUESTS_PER_MINUTE - 2;

        $this->assertTrue(AiGenerator::within_rate_limit(7));
        $now = 119;
        $this->assertTrue(AiGenerator::within_rate_limit(7));
        $this->assertFalse(AiGenerator::within_rate_limit(7));

        $now = 120;
        $this->assertTrue(AiGenerator::within_rate_limit(7));

        // Bucket TTLs are 60s at :00 and 1s at :59.
        $this->assertSame([
            ['teksttv_ai_rate_7_1', AiGenerator::REQUESTS_PER_MINUTE - 1, 60],
            ['teksttv_ai_rate_7_1', AiGenerator::REQUESTS_PER_MINUTE, 1],
            ['teksttv_ai_rate_7_2', 1, 60],
        ], $writes);
    }

    private static function words(int $count): string
    {
        return implode(' ', array_fill(0, $count, 'woord'));
    }

    /** @return array<string, array{string, string, array<string, mixed>, bool, string}> */
    public static function aiOutputs(): array
    {
        return [
            'title over the limit' => ['title', 'Dit is een veel te lange kop', ['title_char_limit' => 10], false, 'Kop is 28 tekens (limiet: 10). Controleer en kort eventueel handmatig in.'],
            'title at the limit' => ['title', '1234567890', ['title_char_limit' => 10], false, ''],
            'body over the limit' => ['body', self::words(50), ['word_limit' => 10], false, 'Tekst bevat 50 woorden (limiet: 2-10). Controleer en pas eventueel handmatig aan.'],
            'body under the minimum' => ['body', 'slechts drie woorden', [], false, 'Tekst bevat 3 woorden (limiet: 20-100). Controleer en pas eventueel handmatig aan.'],
            // Both length bounds are inclusive.
            'body at the minimum' => ['body', self::words(20), [], false, ''],
            'body at the maximum' => ['body', self::words(100), [], false, ''],
            // Valid without a photo; too long with one.
            'body without a photo uses the normal limit' => ['body', self::words(30), ['word_limit_photo' => 25], false, ''],
            'body with a photo uses the photo limit' => ['body', self::words(30), ['word_limit_photo' => 25], true, 'Tekst bevat 30 woorden (limiet: 5-25). Controleer en pas eventueel handmatig aan.'],
        ];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('aiOutputs')]
    public function test_validate_ai_output_warns_outside_the_limits(string $field, string $content, array $overrides, bool $has_photo, string $expected): void
    {
        $this->assertSame($expected, AiGenerator::validate_ai_output($field, $content, self::aiConfig($overrides), $has_photo));
    }

    /** @return array<string, array{string, string}> */
    public static function preparedContent(): array
    {
        return [
            'script is removed' => ['<p>Hello</p><script>alert("xss")</script>', 'Hello'],
            'style is removed' => ['<style>.red { color: red; }</style><p>Visible</p>', 'Visible'],
            // noscript must join script/style because wp_strip_all_tags() retains it.
            'noscript is removed' => ['<noscript>Zet JavaScript aan</noscript><p>Content</p>', 'Content'],
            'block elements end in a newline' => ['<p>Alinea een</p><p>Alinea twee</p>', "Alinea een\nAlinea twee"],
            'br becomes a newline' => ['<p>Line one<br/>Line two</p>', "Line one\nLine two"],
            'entities are decoded' => ['<p>Caf&eacute; &amp; it&apos;s</p>', "Café & it's"],
            'whitespace is normalized' => ['<p>Veel    spaties</p>', 'Veel spaties'],
            'at most one blank line' => ['<p>One</p><p></p><p></p><p></p><p>Two</p>', "One\n\nTwo"],
        ];
    }

    #[DataProvider('preparedContent')]
    public function test_prepare_content_keeps_plain_text_with_block_boundaries(string $html, string $expected): void
    {
        $this->assertSame($expected, AiGenerator::prepare_content($html));
    }

    public function test_build_ai_prompt_title_field(): void
    {
        $config = self::aiConfig(['prompt_title' => 'Schrijf een kop']);

        [$user_prompt, $system] = AiGenerator::build_ai_prompt('title', 'Mijn titel', 'Artikeltekst hier', $config);

        $this->assertStringContainsString('Schrijf een kop', $user_prompt);
        $this->assertStringContainsString('Mijn titel', $user_prompt);
        $this->assertStringContainsString('40 tekens', $system);
    }

    /** @return array<string, array{string, int}> */
    public static function promptTextLimits(): array
    {
        return [
            'title' => ['title', 2000],
            'body' => ['body', 4000],
        ];
    }

    #[DataProvider('promptTextLimits')]
    public function test_build_ai_prompt_truncates_text(string $field, int $kept): void
    {
        [$user_prompt] = AiGenerator::build_ai_prompt($field, 'Titel', str_repeat('a', $kept + 1000), self::aiConfig());

        $this->assertStringEndsWith("\n\n" . str_repeat('a', $kept), $user_prompt);
        $this->assertStringNotContainsString(str_repeat('a', $kept + 1), $user_prompt);
    }

    public function test_get_region_prefix_returns_empty_when_no_taxonomy_configured(): void
    {
        $result = AiGenerator::get_region_prefix(1, '');
        $this->assertSame('', $result);
    }

    public function test_get_region_prefix_returns_empty_when_taxonomy_not_exists(): void
    {
        Functions\expect('taxonomy_exists')
            ->once()
            ->with('regio')
            ->andReturn(false);
        // Missing configured taxonomies must be logged.
        Functions\expect('error_log')->once()->andReturn(true);

        $result = AiGenerator::get_region_prefix(1, 'regio');
        $this->assertSame('', $result);
    }

    public function test_get_region_prefix_joins_multiple_terms_in_uppercase(): void
    {
        Functions\expect('taxonomy_exists')->once()->with('regio')->andReturn(true);
        Functions\expect('wp_get_post_terms')
            ->once()
            ->with(1, 'regio', ['fields' => 'names'])
            ->andReturn(['Den Haag', 'Leiden']);
        Functions\expect('is_wp_error')->andReturn(false);

        $result = AiGenerator::get_region_prefix(1, 'regio');
        $this->assertSame('DEN HAAG / LEIDEN', $result);
    }

    public function test_get_region_prefix_is_empty_for_an_empty_term_list(): void
    {
        Functions\expect('taxonomy_exists')->andReturn(true);
        Functions\when('get_taxonomy')->justReturn((object) ['show_in_rest' => true, 'cap' => (object) ['assign_terms' => 'assign_regio']]);
        Functions\when('current_user_can')->justReturn(true);
        Functions\expect('wp_get_post_terms')->never();
        Functions\expect('get_terms')->never();

        $this->assertSame('', AiGenerator::get_region_prefix(1, 'regio', []));
    }

    public function test_get_region_prefix_ignores_unsaved_terms_the_user_cannot_assign(): void
    {
        Functions\expect('taxonomy_exists')->andReturn(true);
        Functions\when('get_taxonomy')->justReturn((object) ['show_in_rest' => true, 'cap' => (object) ['assign_terms' => 'assign_regio']]);
        Functions\expect('current_user_can')->once()->with('assign_regio')->andReturn(false);
        Functions\expect('get_terms')->never();
        Functions\expect('wp_get_post_terms')->once()->andReturn(['Leiden']);
        Functions\expect('is_wp_error')->andReturn(false);

        $this->assertSame('LEIDEN', AiGenerator::get_region_prefix(1, 'regio', [3]));
    }

    public function test_get_region_prefix_returns_empty_when_no_terms(): void
    {
        Functions\expect('taxonomy_exists')->andReturn(true);
        Functions\expect('wp_get_post_terms')->andReturn([]);
        Functions\expect('is_wp_error')->andReturn(false);

        $result = AiGenerator::get_region_prefix(1, 'regio');
        $this->assertSame('', $result);
    }

    public function test_get_region_prefix_returns_empty_on_wp_error(): void
    {
        Functions\expect('taxonomy_exists')->andReturn(true);

        $error = \Mockery::mock('WP_Error');
        $error->shouldReceive('get_error_message')->andReturn('lookup failed');
        Functions\expect('wp_get_post_terms')->andReturn($error);
        Functions\expect('is_wp_error')->once()->with($error)->andReturn(true);
        // Keep broken taxonomy configuration discoverable.
        Functions\expect('error_log')->once()->andReturn(true);

        $result = AiGenerator::get_region_prefix(1, 'regio');
        $this->assertSame('', $result);
    }

    public function test_build_ai_prompt_body_field_uses_photo_word_limit_when_has_photo(): void
    {
        $config = self::aiConfig(['prompt_body' => 'Vat samen', 'word_limit' => 100, 'word_limit_photo' => 25]);

        [$user_prompt, $system] = AiGenerator::build_ai_prompt('body', 'Titel', 'Tekst', $config, true);
        $this->assertStringContainsString('Vat samen', $user_prompt);
        $this->assertStringContainsString('tussen de 5 en 25 woorden', $system);

        [, $system_no_photo] = AiGenerator::build_ai_prompt('body', 'Titel', 'Tekst', $config, false);
        $this->assertStringContainsString('tussen de 20 en 100 woorden', $system_no_photo);
    }

    public function test_generate_single_field_rejects_empty_output(): void
    {
        $builder = self::mockAiBuilder('');

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('is_wp_error')->andReturn(false);

        $result = AiGenerator::generate_single_field('title', 'Titel', 'Tekst', self::aiConfig());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('teksttv_empty_output', $result->get_error_code());
    }

    public function test_generate_single_field_returns_body_with_wpautop(): void
    {
        $body = implode(' ', array_fill(0, 50, 'woord'));
        $builder = self::mockAiBuilder($body);

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('wpautop')->andReturnUsing(fn($t) => '<p>' . $t . '</p>');

        $result = AiGenerator::generate_single_field('body', 'Titel', 'Tekst hier', self::aiConfig());

        $this->assertSame('<p>' . $body . '.</p>', $result['content']);
        $this->assertSame('', $result['warning']);
    }

    public function test_generate_single_field_can_leave_body_without_terminal_punctuation(): void
    {
        $body = implode(' ', array_fill(0, 50, 'woord'));
        $builder = self::mockAiBuilder($body);

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('wpautop')->andReturnUsing(fn($text) => '<p>' . $text . '</p>');

        $result = AiGenerator::generate_single_field(
            'body',
            'Titel',
            'Tekst hier',
            self::aiConfig(['ensure_terminal_period' => false])
        );

        $this->assertSame('<p>' . $body . '</p>', $result['content']);
    }

    public function test_generate_single_field_returns_title_without_wpautop(): void
    {
        $builder = self::mockAiBuilder('Korte kop');

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);

        $result = AiGenerator::generate_single_field('title', 'Titel', 'Tekst', self::aiConfig());

        $this->assertSame('Korte kop', $result['content']);
    }

    public function test_generate_single_field_returns_length_warning_without_retrying(): void
    {
        Functions\expect('wp_ai_client_prompt')->once()->andReturn(self::mockAiBuilder(self::words(50)));
        Functions\expect('is_wp_error')->andReturn(false);
        Functions\expect('wpautop')->andReturnUsing(fn($t) => '<p>' . $t . '</p>');

        $result = AiGenerator::generate_single_field(
            'body',
            'Titel',
            'Tekst',
            self::aiConfig(['word_limit' => 10, 'word_limit_photo' => 10])
        );

        $this->assertSame('Tekst bevat 50 woorden (limiet: 2-10). Controleer en pas eventueel handmatig aan.', $result['warning']);
    }

    public function test_generate_for_post_rejects_invalid_field(): void
    {
        $result = AiGenerator::generate_for_post(self::makePost(), 'bogus', self::aiConfig());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('teksttv_invalid_field', $result->get_error_code());
        $this->assertSame(['status' => 400], $result->get_error_data());
    }

    public function test_generate_for_post_rejects_empty_post(): void
    {
        $result = AiGenerator::generate_for_post(
            self::makePost(['post_title' => '', 'post_content' => '']),
            'body',
            self::aiConfig()
        );

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('teksttv_no_content', $result->get_error_code());
        $this->assertSame(422, $result->get_error_data()['status']);
    }

    public function test_generate_for_post_rejects_too_short_input(): void
    {
        $result = AiGenerator::generate_for_post(
            self::makePost(['post_content' => '<p>veel te kort</p>']),
            'body',
            self::aiConfig(['min_input_words' => 50])
        );

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('teksttv_input_too_short', $result->get_error_code());
        $this->assertSame(422, $result->get_error_data()['status']);
    }

    public function test_generate_for_post_refreshes_slash_safe_prefixed_audit_baseline(): void
    {
        Functions\when('get_option')->justReturn(['bold']);
        $body_text = implode(' ', array_fill(0, 49, 'woord')) . ' C:\\Nieuws';
        Functions\when('get_the_date')->justReturn('zaterdag 2 januari 2027');
        $builder = self::mockAiBuilder($body_text, self::factCheck(), $body_text, self::factCheck());

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('is_wp_error')->andReturn(false);
        Functions\expect('wpautop')->andReturnUsing(fn($t) => '<p>' . $t . '</p>');
        Functions\when('wp_slash')->alias('addslashes');

        $saved_bodies = [];
        Functions\expect('update_post_meta')
            ->twice()
            ->with(42, '_teksttv_ai_body', \Mockery::on(function ($body) use (&$saved_bodies): bool {
                $saved_bodies[] = $body;
                return true;
            }));

        Functions\expect('taxonomy_exists')->twice()->with('regio')->andReturn(true);
        Functions\expect('wp_get_post_terms')->twice()->andReturn(['Leiden'], ['Den Haag']);
        Functions\when('esc_html')->returnArg();

        $config = self::aiConfig(['region_taxonomy' => 'regio']);
        $first_result = AiGenerator::generate_for_post(self::makePost(), 'body', $config);
        $second_result = AiGenerator::generate_for_post(self::makePost(), 'body', $config);

        $this->assertIsArray($first_result);
        $this->assertIsArray($second_result);
        $this->assertStringStartsWith('<p>LEIDEN - ', $first_result['fields']['body']);
        $this->assertStringStartsWith('<p>DEN HAAG - ', $second_result['fields']['body']);
        $this->assertSame($first_result['fields']['body'], stripslashes($saved_bodies[0]));
        $this->assertSame($second_result['fields']['body'], stripslashes($saved_bodies[1]));
        $this->assertStringContainsString('C:\\\\Nieuws', $saved_bodies[0]);
        $this->assertSame('', $first_result['warning']);
        $this->assertSame('', $second_result['warning']);
    }

    public function test_generate_for_post_generates_both_fields(): void
    {
        Functions\when('get_option')->justReturn(['bold']);
        Functions\when('get_the_date')->justReturn('zaterdag 2 januari 2027');
        $builder = self::mockAiBuilder('Korte kop', implode(' ', array_fill(0, 50, 'woord')), self::factCheck());

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('is_wp_error')->andReturn(false);
        Functions\expect('wpautop')->andReturnUsing(fn($t) => '<p>' . $t . '</p>');
        Functions\when('wp_slash')->returnArg();

        $saved_body = null;
        Functions\expect('update_post_meta')->once()->with(42, '_teksttv_ai_title', 'Korte kop');
        Functions\expect('update_post_meta')->once()->with(42, '_teksttv_ai_body', \Mockery::capture($saved_body));

        $result = AiGenerator::generate_for_post(self::makePost(), 'both', self::aiConfig());

        $this->assertIsArray($result);
        $this->assertSame('Korte kop', $result['fields']['title']);
        $this->assertStringStartsWith('<p>', $result['fields']['body']);
        $this->assertSame($result['fields']['body'], $saved_body);
        $this->assertSame([], $result['checks']);
    }

    public function test_generate_for_post_keeps_title_when_body_fails(): void
    {
        $builder = self::mockAiBuilder('Korte kop', new \WP_Error('prompt_network_error', 'API timeout'));

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('is_wp_error')->andReturnUsing(fn($v) => $v instanceof \WP_Error);
        Functions\when('wp_slash')->returnArg();
        Functions\expect('update_post_meta')->once()->with(42, '_teksttv_ai_title', 'Korte kop');

        $result = AiGenerator::generate_for_post(self::makePost(), 'both', self::aiConfig());

        $this->assertIsArray($result);
        $this->assertSame(['title' => 'Korte kop'], $result['fields']);
        $this->assertSame('Tekst genereren mislukt: API timeout', $result['warning']);
        $this->assertArrayNotHasKey('checks', $result);
    }

    /** @return array<string, array{string|\WP_Error, list<string>|null, string}> */
    public static function factChecks(): array
    {
        return [
            'findings' => [self::factCheck('‘vrijdag’ moet ‘zaterdag’ zijn.'), ['‘vrijdag’ moet ‘zaterdag’ zijn.'], ''],
            'provider failure' => [new \WP_Error('prompt_network_error', 'API timeout'), null, 'Factcheck mislukt: API timeout'],
            'unreadable answer' => ['{"meldingen":', null, 'Factcheck mislukt: AI gaf een onleesbaar antwoord.'],
        ];
    }

    /** @param list<string>|null $checks */
    #[DataProvider('factChecks')]
    public function test_generate_for_post_checks_the_body_against_the_article(string|\WP_Error $response, ?array $checks, string $warning): void
    {
        Functions\when('get_option')->justReturn(['bold']);
        Functions\when('get_the_date')->justReturn('zaterdag 2 januari 2027');
        Functions\when('wpautop')->alias(fn($t) => '<p>' . $t . '</p>');
        Functions\when('wp_slash')->returnArg();
        Functions\when('update_post_meta')->justReturn(true);
        $builder = self::mockAiBuilder(self::words(50), $response);
        $prompts = [];
        Functions\when('wp_ai_client_prompt')->alias(function (string $prompt) use ($builder, &$prompts) {
            $prompts[] = $prompt;
            return $builder;
        });

        $result = AiGenerator::generate_for_post(self::makePost(['post_content' => '<p>Artikeltekst</p>']), 'body', self::aiConfig());

        $this->assertStringContainsString("Publicatiedatum: zaterdag 2 januari 2027\n\nTitel: Titel\n\nArtikel:\nArtikeltekst\n\nTekst voor tekst-tv:\nwoord woord", $prompts[1]);
        $this->assertSame('<p>' . self::words(50) . '.</p>', $result['fields']['body']);
        $this->assertSame($checks, $result['checks'] ?? null);
        $this->assertSame($warning, $result['warning']);
    }

    public function test_generate_for_post_skips_a_disabled_fact_check(): void
    {
        Functions\when('get_option')->justReturn(['bold']);
        Functions\when('wpautop')->alias(fn($t) => '<p>' . $t . '</p>');
        Functions\when('wp_slash')->returnArg();
        Functions\when('update_post_meta')->justReturn(true);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder(self::words(50)));

        $result = AiGenerator::generate_for_post(self::makePost(), 'body', self::aiConfig(['fact_check' => false]));

        $this->assertSame(['fields' => ['body' => '<p>' . self::words(50) . '.</p>'], 'warning' => ''], $result);
    }

    public function test_generate_for_post_warns_when_the_configured_model_is_unavailable(): void
    {
        Functions\when('wp_supports_ai')->justReturn(true);
        Functions\when('wp_slash')->returnArg();
        Functions\when('update_post_meta')->justReturn(true);
        $builder = self::mockAiBuilder('Korte kop');
        $builder->shouldReceive('using_model_preference')->with(['openai', 'weg'])->andReturnSelf();
        Functions\when('wp_ai_client_prompt')->justReturn($builder);

        $result = AiGenerator::generate_for_post(self::makePost(), 'title', self::aiConfig(['model' => 'openai/weg']));

        $this->assertSame(['title' => 'Korte kop'], $result['fields']);
        $this->assertStringStartsWith('Het ingestelde AI-model (weg) is niet beschikbaar', $result['warning']);
    }

    public function test_generate_for_post_maps_provider_failure_to_500(): void
    {
        $wp_error = \Mockery::mock('WP_Error');
        $wp_error->shouldReceive('get_error_message')->andReturn('API timeout');

        $builder = self::mockAiBuilder($wp_error);

        Functions\expect('wp_ai_client_prompt')->andReturn($builder);
        Functions\expect('is_wp_error')->andReturnUsing(fn($v) => $v === $wp_error);
        Functions\expect('error_log')->never();

        $result = AiGenerator::generate_for_post(self::makePost(), 'body', self::aiConfig());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('teksttv_generation_failed', $result->get_error_code());
        $this->assertSame(500, $result->get_error_data()['status']);
        $this->assertStringContainsString('API timeout', $result->get_error_message());
    }
}
