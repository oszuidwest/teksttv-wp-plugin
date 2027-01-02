<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\AiGenerator;
use TekstTV\RestApi;

class RestApiTest extends TestCase
{
    /**
     * Request double with fixed params.
     *
     * @param array<string, mixed> $params
     */
    private static function requestMock(array $params): \Mockery\MockInterface
    {
        $params += [
            'source_title' => 'Titel',
            'source_content' => '<p>Inhoud</p>',
        ];
        $request = \Mockery::mock('WP_REST_Request');
        $request->shouldReceive('get_param')->andReturnUsing(fn ($key) => $params[$key] ?? null);
        return $request;
    }

    /**
     * Stub generation options.
     *
     * @param array<string, mixed> $overrides
     */
    private static function stubOptions(array $overrides = []): void
    {
        Functions\when('get_option')->alias(function ($key, $default = false) use ($overrides) {
            if (array_key_exists($key, $overrides)) {
                return $overrides[$key];
            }
            return match ($key) {
                'teksttv_features' => ['ai_generate', 'custom_title'],
                'teksttv_ai_prompts' => ['min_input_words' => 0],
                default => $default,
            };
        });
    }

    /** Pass rate limiting through transients. */
    private static function stubRateLimitOk(): void
    {
        Functions\when('wp_using_ext_object_cache')->justReturn(false);
        Functions\when('get_transient')->justReturn(0);
        Functions\when('set_transient')->justReturn(true);
    }

    /**
     * Pass every pre-generation check; tests override individual stubs.
     *
     * @param array<string, mixed> $option_overrides Passed to stubOptions().
     */
    private static function stubHappyPath(array $option_overrides = []): void
    {
        self::stubOptions($option_overrides);
        Functions\when('wp_supports_ai')->justReturn(true);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder());
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_post')->justReturn(self::makePost());
        Functions\when('get_current_user_id')->justReturn(7);
        self::stubRateLimitOk();
        Functions\when('is_wp_error')->alias(fn ($thing) => $thing instanceof \WP_Error);
        Functions\when('wp_slash')->returnArg();
        Functions\when('wp_kses_post')->returnArg();
        Functions\when('get_the_date')->justReturn('zaterdag 2 januari 2027');
    }

    private function assertErrorStatus(int $status, mixed $response): void
    {
        $this->assertInstanceOf(\WP_Error::class, $response);
        $this->assertSame($status, $response->get_error_data()['status'] ?? null);
    }

    public function test_get_image_data_returns_404_error_for_missing_attachment(): void
    {
        Functions\when('wp_get_attachment_image_url')->justReturn(false);

        $response = RestApi::get_image_data(self::requestMock(['id' => 999]));

        $this->assertErrorStatus(404, $response);
    }

    /** @return iterable<string, array{list<int>, ?int, bool, ?int}> */
    public static function defaultImageCases(): iterable
    {
        yield 'saved primary until the editor reports one' => [[20, 10], null, true, 88];
        yield 'saved primary dropped with its category' => [[20], null, true, 55];
        yield 'Yoast still reports a removed primary' => [[20], 10, true, 55];
        yield 'edited primary before other categories' => [[10, 20, 30], 20, true, 55];
        yield 'cleared primary, category with an image' => [[30, 20], 0, true, 55];
        yield 'unsaved featured image, through post_thumbnail_id' => [[], 0, true, 15];
        yield 'empty filtered URL' => [[40], 0, true, null];
        yield 'saved state without media access' => [[], 0, false, 88];
    }

    /** @param list<int> $categories */
    #[DataProvider('defaultImageCases')]
    public function test_default_image_resolves_the_edited_post(array $categories, ?int $primary, bool $upload_files, ?int $expected): void
    {
        Functions\when('current_user_can')->justReturn($upload_files);
        Functions\when('get_post_type')->justReturn('post');
        Functions\when('is_object_in_taxonomy')->justReturn(true);
        Functions\when('get_post_meta')->alias(fn($id, $key) => $key === '_yoast_wpseo_primary_category' ? '10' : '');
        Functions\when('get_the_terms')->alias(fn() => $this->fail('The saved categories were read.'));
        // An empty include matches every category in WordPress.
        Functions\when('get_terms')->alias(fn($args) => array_map(fn($id) => (object) ['term_id' => $id], $args['include'] ?: [10]));
        Functions\when('get_term_meta')->alias(fn($id) => [10 => '88', 20 => '55', 40 => '99'][$id] ?? '');
        Functions\when('get_post_thumbnail_id')->justReturn(3);
        Functions\when('wp_get_attachment_image_url')->alias(fn($id) => 'https://example.com/' . $id . '.jpg');
        Functions\when('wp_get_attachment_caption')->justReturn('');
        $post = self::makePost();
        Functions\when('get_post')->justReturn($post);
        Functions\when('apply_filters')->alias(fn($hook, $value, $arg) => match ($hook) {
            'post_thumbnail_id' => $arg === $post ? $value + 10 : $value,
            'teksttv_image_url' => $arg === 99 ? '' : $value,
            // The filter only gets what saved meta can hold: '' or an ID as a string.
            'teksttv_primary_category' => in_array($value, ['', '10', '20'], true) ? $value : $this->fail('Filter got ' . var_export($value, true)),
            default => $value,
        });
        $request = self::requestMock(['post_id' => 42, 'featured' => 5, 'categories' => $categories, 'primary' => $primary]);

        $data = RestApi::get_default_image($request)->get_data();
        $this->assertSame($expected === null ? null : ['url' => 'https://example.com/' . $expected . '.jpg'], $data);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function defaultImageGrants(): iterable
    {
        yield 'editor of the post' => [['edit_post', 'edit_teksttv'], true];
        yield 'no access to the post' => [['edit_teksttv'], false];
        yield 'no TekstTV capability for its type' => [['edit_post', 'edit_teksttv_messages'], false];
    }

    /** @param list<string> $caps */
    #[DataProvider('defaultImageGrants')]
    public function test_default_image_needs_the_post_and_its_tekst_tv_capability(array $caps, bool $expected): void
    {
        self::stubOptions(['teksttv_features' => ['messages']]);
        Functions\when('get_post_type')->justReturn('post');
        Functions\when('current_user_can')->alias(static fn(string $cap, ...$args): bool => in_array($cap, $caps, true) && ($cap !== 'edit_post' || $args === [42]));

        $this->assertSame($expected, RestApi::can_read_default_image(self::requestMock(['post_id' => 42])));
    }

    public function test_generate_content_returns_403_when_ai_generate_disabled(): void
    {
        Functions\when('get_option')->justReturn(['custom_title', 'scheduling']);

        $request = \Mockery::mock('WP_REST_Request');

        $this->assertErrorStatus(403, RestApi::generate_content($request));
    }

    /** @return array<string, array{bool}> */
    public static function unavailableAi(): array
    {
        return [
            'AI disabled in WordPress' => [false],
            'no provider supports the prompt' => [true],
        ];
    }

    #[DataProvider('unavailableAi')]
    public function test_generate_content_returns_503_when_ai_is_unavailable(bool $wp_supports_ai): void
    {
        self::stubOptions();
        Functions\when('wp_supports_ai')->justReturn($wp_supports_ai);
        if ($wp_supports_ai) {
            Functions\when('wp_ai_client_prompt')->justReturn(self::mockUnsupportedAiBuilder());
        } else {
            Functions\expect('wp_ai_client_prompt')->never();
        }
        Functions\expect('get_post')->never();

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'title']));

        $this->assertErrorStatus(503, $response);
        $this->assertSame('teksttv_ai_unavailable', $response->get_error_code());
        $this->assertNotSame('', $response->get_error_message());
    }

    public function test_generate_content_returns_403_without_edit_post_and_skips_rate_limit(): void
    {
        self::stubOptions();
        Functions\when('wp_supports_ai')->justReturn(true);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder());
        Functions\when('get_post')->justReturn(self::makePost());
        Functions\when('current_user_can')->justReturn(false);
        // Reject before touching quota.
        Functions\expect('get_transient')->never();
        Functions\expect('wp_cache_incr')->never();

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'title']));

        $this->assertErrorStatus(403, $response);
    }

    public function test_generate_content_returns_404_for_missing_post(): void
    {
        self::stubOptions();
        Functions\when('wp_supports_ai')->justReturn(true);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder());
        Functions\when('get_post')->justReturn(null);
        Functions\expect('current_user_can')->never();

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'title']));

        $this->assertErrorStatus(404, $response);
    }

    public function test_generate_content_returns_429_when_rate_limited(): void
    {
        self::stubHappyPath();
        Functions\when('get_transient')->justReturn(AiGenerator::REQUESTS_PER_MINUTE);

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'title']));

        $this->assertErrorStatus(429, $response);
    }

    public function test_generate_content_both_returns_title_and_body_when_three_quota_slots_remain(): void
    {
        self::stubHappyPath();
        Functions\when('get_transient')->justReturn(AiGenerator::REQUESTS_PER_MINUTE - 3);
        $reserved_count = null;
        Functions\when('set_transient')->alias(
            static function (string $key, int $count, int $expiration) use (&$reserved_count): bool {
                $reserved_count = $count;
                return true;
            }
        );
        Functions\when('wpautop')->alias(fn ($text) => '<p>' . $text . '</p>');
        Functions\expect('update_post_meta')->twice();

        $body_text = implode(' ', array_fill(0, 50, 'woord'));
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder('Korte kop', $body_text, self::factCheck()));

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'both']));

        $this->assertSame(200, $response->get_status());
        $this->assertSame(AiGenerator::REQUESTS_PER_MINUTE, $reserved_count);
        $data = $response->get_data();
        $this->assertSame('Korte kop', $data['title']);
        $this->assertSame($body_text . '.', $data['body']);
        $this->assertSame([], $data['checks']);
        $this->assertArrayNotHasKey('warning', $data);
    }

    public function test_generate_content_both_returns_429_when_only_two_quota_slots_remain(): void
    {
        self::stubHappyPath();
        Functions\when('get_transient')->justReturn(AiGenerator::REQUESTS_PER_MINUTE - 2);
        Functions\expect('set_transient')->never();

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'both']));

        $this->assertErrorStatus(429, $response);
    }

    public function test_generate_content_rejects_missing_editor_state_before_counting_quota(): void
    {
        self::stubHappyPath();
        Functions\expect('get_transient')->never();

        $response = RestApi::generate_content(
            self::requestMock([
                'post_id' => 42,
                'field' => 'body',
                'source_title' => null,
                'source_content' => null,
            ])
        );

        $this->assertErrorStatus(400, $response);
        $this->assertSame('teksttv_editor_state_unavailable', $response->get_error_code());
    }

    public function test_generate_content_uses_sanitized_unsaved_editor_state(): void
    {
        self::stubHappyPath();
        Functions\when('update_post_meta')->justReturn(true);

        $builder = self::mockAiBuilder('Nieuwe kop');
        $prompts = [];
        Functions\when('wp_ai_client_prompt')->alias(function ($prompt) use ($builder, &$prompts) {
            $prompts[] = $prompt;
            return $builder;
        });

        $response = RestApi::generate_content(self::requestMock([
            'post_id' => 42,
            'field' => 'title',
            'source_title' => ' <b>Nieuwe titel</b> ',
            'source_content' => '<p>Actuele onopgeslagen tekst</p>',
        ]));

        $this->assertSame(200, $response->get_status());
        $this->assertSame('Nieuwe kop', $response->get_data()['content']);
        $this->assertTrue((bool) array_filter(
            $prompts,
            fn ($prompt) => str_contains($prompt, 'Titel: Nieuwe titel')
                && str_contains($prompt, 'Actuele onopgeslagen tekst')
        ));
    }

    public function test_generate_content_passes_ai_generator_error_through(): void
    {
        self::stubHappyPath();

        Functions\when('get_post')->justReturn(self::makePost(['post_title' => '', 'post_content' => '']));

        $response = RestApi::generate_content(self::requestMock([
            'post_id' => 42,
            'field' => 'title',
            'source_title' => '',
            'source_content' => '',
        ]));

        $this->assertErrorStatus(422, $response);
        $this->assertSame('teksttv_no_content', $response->get_error_code());
    }

    public function test_generate_content_single_field_returns_content_shape(): void
    {
        self::stubHappyPath();
        Functions\expect('update_post_meta')->once()->with(42, '_teksttv_ai_title', 'Korte kop');

        $builder = self::mockAiBuilder('Korte kop');
        Functions\when('wp_ai_client_prompt')->justReturn($builder);

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'title']));

        $this->assertSame(200, $response->get_status());
        $this->assertSame(['content' => 'Korte kop'], $response->get_data());
    }

    public function test_generate_content_returns_403_for_title_fields_when_custom_title_disabled(): void
    {
        self::stubHappyPath(['teksttv_features' => ['ai_generate']]);
        Functions\expect('update_post_meta')->never();

        foreach (['title', 'both'] as $field) {
            $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => $field]));

            $this->assertErrorStatus(403, $response);
            $this->assertSame('teksttv_custom_title_disabled', $response->get_error_code());
        }
    }

    public function test_generate_content_body_only_does_not_generate_a_title(): void
    {
        self::stubHappyPath(['teksttv_features' => ['ai_generate']]);
        $body_text = implode(' ', array_fill(0, 50, 'woord'));
        $normalized_body = $body_text . '.';

        Functions\when('wpautop')->alias(fn ($text) => '<p>' . $text . '</p>');
        Functions\expect('update_post_meta')->once()->with(42, '_teksttv_ai_body', $normalized_body);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder($body_text, self::factCheck('‘vrijdag’ moet ‘zaterdag’ zijn.')));

        $response = RestApi::generate_content(self::requestMock(['post_id' => 42, 'field' => 'body']));

        $this->assertSame(200, $response->get_status());
        $this->assertSame(['content' => $normalized_body, 'checks' => ['‘vrijdag’ moet ‘zaterdag’ zijn.']], $response->get_data());
    }

    public function test_generate_content_forwards_has_photo_to_the_generator(): void
    {
        self::stubHappyPath(['teksttv_ai_prompts' => [
            'min_input_words' => 0,
            'word_limit' => 100,
            'word_limit_photo' => 25,
        ]
        ]);
        Functions\when('wpautop')->alias(fn ($text) => '<p>' . $text . '</p>');
        Functions\when('update_post_meta')->justReturn(true);

        // Valid without a photo; too long with one.
        $body_text = implode(' ', array_fill(0, 50, 'woord'));
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder($body_text, self::factCheck(), $body_text, self::factCheck()));

        $with_photo = RestApi::generate_content(
            self::requestMock(['post_id' => 42, 'field' => 'body', 'has_photo' => true])
        );
        $without_photo = RestApi::generate_content(
            self::requestMock(['post_id' => 42, 'field' => 'body', 'has_photo' => false])
        );

        $this->assertArrayHasKey('warning', $with_photo->get_data(), 'has_photo did not reach the generator.');
        $this->assertArrayNotHasKey('warning', $without_photo->get_data());
    }

    public function test_generate_content_prefixes_the_unsaved_region(): void
    {
        self::stubHappyPath(['teksttv_ai_prompts' => ['min_input_words' => 0, 'region_taxonomy' => 'regio']]);
        Functions\when('wpautop')->alias(fn ($text) => '<p>' . $text . '</p>');
        Functions\when('update_post_meta')->justReturn(true);
        Functions\when('esc_html')->returnArg();
        Functions\when('taxonomy_exists')->justReturn(true);
        Functions\when('get_taxonomy')->justReturn((object) ['show_in_rest' => true, 'cap' => (object) ['assign_terms' => 'assign_regio']]);
        Functions\when('wp_ai_client_prompt')->justReturn(self::mockAiBuilder('Tekst', self::factCheck()));
        Functions\expect('get_terms')
            ->once()
            ->with(['taxonomy' => 'regio', 'include' => [3], 'fields' => 'names', 'hide_empty' => false])
            ->andReturn(['Delft']);

        $response = RestApi::generate_content(
            self::requestMock(['post_id' => 42, 'field' => 'body', 'region_terms' => [3]])
        );

        $this->assertSame('DELFT - Tekst.', $response->get_data()['content']);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function imageDataGrants(): iterable
    {
        yield 'message editor with media access' => [['upload_files', 'edit_teksttv_messages'], true];
        yield 'article editor with media access' => [['upload_files', 'edit_teksttv'], true];
        yield 'message editor without media access' => [['edit_teksttv_messages'], false];
        yield 'media access without TekstTV' => [['upload_files'], false];
    }

    /** @param list<string> $caps */
    #[DataProvider('imageDataGrants')]
    public function test_image_data_needs_media_access_and_a_tekst_tv_capability(array $caps, bool $expected): void
    {
        self::stubOptions(['teksttv_features' => ['messages']]);
        Functions\when('current_user_can')->alias(static fn(string $cap): bool => in_array($cap, $caps, true));

        $this->assertSame($expected, RestApi::can_read_image_data());
    }
}
