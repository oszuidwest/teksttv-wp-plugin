<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\AuditPage;

class AuditPageTest extends TestCase
{
    /**
     * @param list<string> $features
     */
    #[DataProvider('menuAccess')]
    public function test_register_menu(bool $can_manage_teksttv, array $features, int $expected_pages): void
    {
        $this->stubMenuAccess($can_manage_teksttv, $features);
        Functions\expect('add_submenu_page')
            ->times($expected_pages)
            ->with(
                'teksttv',
                'AI-audit',
                'AI-audit',
                'manage_teksttv',
                'teksttv-audit',
                [AuditPage::class, 'render_page']
            );

        AuditPage::register_menu();
    }

    /**
     * @return array<string, array{bool, list<string>, int}>
     */
    public static function menuAccess(): array
    {
        return [
            'adds audit without model discovery' => [true, ['ai_generate'], 1],
            'skips audit when AI is off' => [true, [], 0],
            'skips audit and AI discovery without capability' => [false, ['ai_generate'], 0],
        ];
    }

    /**
     * @param array{month: string, invalid: bool} $expected
     */
    #[DataProvider('monthQueries')]
    public function test_selected_month(mixed $month, array $expected): void
    {
        Functions\when('current_datetime')->justReturn(new \DateTimeImmutable('2026-08-16'));
        if ($month === null) {
            unset($_GET['month']);
        } else {
            $_GET['month'] = $month;
        }

        $this->assertSame($expected, self::callPrivate(AuditPage::class, 'selected_month'));
    }

    /**
     * @return iterable<string, array{mixed, array{month: string, invalid: bool}}>
     */
    public static function monthQueries(): iterable
    {
        yield 'valid query value is accepted' => ['2026-03', ['month' => '2026-03', 'invalid' => false]];
        yield 'absent value defaults without flagging' => [null, ['month' => '2026-08', 'invalid' => false]];

        $invalid = [
            'out-of-range month' => '2026-13',
            'month zero' => '2026-00',
            'year zero' => '0000-01',
            'non-padded month' => '2026-8',
            'wrong separator' => '2026/08',
            'trailing content' => '2026-08-extra',
            'array' => ['2026-08'],
            'NUL byte' => "2026-08\0",
        ];
        foreach ($invalid as $name => $month) {
            yield 'invalid value falls back and is flagged: ' . $name => [$month, ['month' => '2026-08', 'invalid' => true]];
        }
    }

    public function test_month_query_selects_posts_modified_in_the_month(): void
    {
        $args = self::callPrivate(AuditPage::class, 'ai_post_query_args', ['2026-08']);

        $this->assertSame(-1, $args['posts_per_page']);
        $this->assertSame('modified', $args['orderby']);
        $this->assertSame('DESC', $args['order']);
        $this->assertSame([
            'year' => 2026,
            'month' => 8,
            'column' => 'post_modified',
        ], $args['date_query'][0]);
    }

    public function test_corrupt_meta_counts_as_empty_text(): void
    {
        $meta = ['_teksttv_ai_title' => ['kop'], '_teksttv_title' => 'kop', '_teksttv_ai_body' => 'tekst', '_teksttv_content' => new \stdClass()];
        Functions\when('get_post_meta')->alias(fn($id, $key) => $meta[$key]);

        $this->assertSame(
            ['title_status' => 'no_ai', 'body_status' => 'modified'],
            self::callPrivate(AuditPage::class, 'get_post_statuses', [42])
        );
    }

    #[DataProvider('comparisons')]
    public function test_compare(string $ai_version, string $current_version, string $expected): void
    {
        $this->assertSame($expected, AuditPage::compare($ai_version, $current_version));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function comparisons(): array
    {
        return [
            'no AI when AI version is empty' => ['', 'current text', 'no_ai'],
            'no AI when both are empty' => ['', '', 'no_ai'],
            'unmodified when same' => ['ai text', 'ai text', 'unmodified'],
            'unmodified ignoring whitespace' => ['  ai text  ', 'ai text', 'unmodified'],
            'modified when different' => ['ai text', 'edited text', 'modified'],
        ];
    }

    /**
     * @param list<array{title_status: string, body_status: string}> $posts
     * @param array{title_modified_pct: int|float, body_modified_pct: int|float, any_modified_pct: int|float} $expected
     */
    #[DataProvider('statsCases')]
    public function test_compute_stats(array $posts, array $expected): void
    {
        $this->assertSame($expected, AuditPage::compute_stats($posts));
    }

    /**
     * @return array<string, array{list<array{title_status: string, body_status: string}>, array<string, int|float>}>
     */
    public static function statsCases(): array
    {
        return [
            'zeros for empty array' => [
                [],
                ['title_modified_pct' => 0, 'body_modified_pct' => 0, 'any_modified_pct' => 0],
            ],
            'all unmodified' => [
                [
                    ['title_status' => 'unmodified', 'body_status' => 'unmodified'],
                    ['title_status' => 'unmodified', 'body_status' => 'unmodified'],
                ],
                ['title_modified_pct' => 0.0, 'body_modified_pct' => 0.0, 'any_modified_pct' => 0.0],
            ],
            'mixed' => [
                [
                    ['title_status' => 'modified', 'body_status' => 'unmodified'],
                    ['title_status' => 'unmodified', 'body_status' => 'modified'],
                    ['title_status' => 'no_ai', 'body_status' => 'no_ai'],
                    ['title_status' => 'modified', 'body_status' => 'modified'],
                ],
                ['title_modified_pct' => 50.0, 'body_modified_pct' => 50.0, 'any_modified_pct' => 75.0],
            ],
            'all modified' => [
                [['title_status' => 'modified', 'body_status' => 'modified']],
                ['title_modified_pct' => 100.0, 'body_modified_pct' => 100.0, 'any_modified_pct' => 100.0],
            ],
            'rounds uneven ratio' => [
                array_merge(
                    [['title_status' => 'no_ai', 'body_status' => 'modified']],
                    array_fill(0, 50, ['title_status' => 'no_ai', 'body_status' => 'unmodified'])
                ),
                ['title_modified_pct' => 0.0, 'body_modified_pct' => 2.0, 'any_modified_pct' => 2.0],
            ],
        ];
    }

    /**
     * @param list<string> $features
     */
    private function stubMenuAccess(bool $can_manage_teksttv = true, array $features = ['ai_generate']): void
    {
        if ($can_manage_teksttv) {
            Functions\when('current_user_can')->justReturn(true);
        } else {
            Functions\expect('current_user_can')->once()->with('manage_teksttv')->andReturn(false);
        }
        Functions\when('get_option')->alias(static function (string $key, mixed $default = false) use ($features): mixed {
            return $key === 'teksttv_features' ? $features : $default;
        });
        // Model discovery is remote; the audit never runs it.
        Functions\expect('wp_ai_client_prompt')->never();
    }
}
