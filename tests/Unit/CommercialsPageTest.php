<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\CommercialsPage;

class CommercialsPageTest extends TestCase
{
    public function test_register_menu_uses_commercials_page_label(): void
    {
        Functions\expect('add_submenu_page')
            ->once()
            ->with(
                'teksttv',
                'Reclame',
                'Reclame',
                'manage_teksttv_commercials',
                'teksttv-commercials',
                [CommercialsPage::class, 'render_page']
            );
        Functions\expect('add_submenu_page')
            ->once()
            ->with(
                '',
                'Reclame',
                'Reclame',
                'manage_teksttv_commercials',
                'teksttv-campaigns',
                '__return_null'
            )
            ->andReturn('admin_page_teksttv-campaigns');
        Functions\expect('add_action')
            ->once()
            ->with('load-admin_page_teksttv-campaigns', [CommercialsPage::class, 'redirect_legacy_page']);

        CommercialsPage::register_menu();
    }

    /**
     * @param list<array{id: string, label: string}> $expected
     */
    #[DataProvider('commercialBlockRows')]
    public function test_sanitize_commercial_blocks(mixed $raw, array $expected): void
    {
        $this->assertSame($expected, CommercialsPage::sanitize_commercial_blocks($raw));
    }

    /**
     * IDs derived from a label are Helpers::commercial_block_id(): 'grp_' plus the first
     * 12 hex characters of md5(label). Sponsors => grp_e881053494ad, Duplicaat => grp_291663e01634.
     *
     * @return array<string, array{mixed, list<array{id: string, label: string}>}>
     */
    public static function commercialBlockRows(): array
    {
        return [
            // Renames preserve referenced IDs.
            'rename keeps submitted id' => [
                [['id' => 'cblock_existing', 'label' => 'Nieuwe naam']],
                [['id' => 'cblock_existing', 'label' => 'Nieuwe naam']],
            ],
            // New rows derive stable IDs.
            'new row derives id from label' => [
                [['id' => '', 'label' => 'Sponsors']],
                [['id' => 'grp_e881053494ad', 'label' => 'Sponsors']],
            ],
            'empty labels are dropped' => [
                [['id' => 'cblock_a', 'label' => 'Sponsors'], ['id' => 'cblock_b', 'label' => '']],
                [['id' => 'cblock_a', 'label' => 'Sponsors']],
            ],
            // Preserve both rows when IDs collide.
            'colliding id is reassigned' => [
                [['id' => 'cblock_a', 'label' => 'Sponsors'], ['id' => 'cblock_a', 'label' => 'Duplicaat']],
                [['id' => 'cblock_a', 'label' => 'Sponsors'], ['id' => 'grp_291663e01634', 'label' => 'Duplicaat']],
            ],
            // Duplicate new labels collapse.
            'duplicate new rows with same label collapse' => [
                [['id' => '', 'label' => 'Sponsors'], ['id' => '', 'label' => 'Sponsors']],
                [['id' => 'grp_e881053494ad', 'label' => 'Sponsors']],
            ],
            'new row with existing label is dropped' => [
                [['id' => 'cblock_existing', 'label' => 'Sponsors'], ['id' => '', 'label' => 'Sponsors']],
                [['id' => 'cblock_existing', 'label' => 'Sponsors']],
            ],
            // Reused old labels must not collide with renamed blocks.
            'new block is kept when derived id hits renamed block' => [
                [['id' => 'grp_e881053494ad', 'label' => 'Oude sponsors'], ['id' => '', 'label' => 'Sponsors']],
                [['id' => 'grp_e881053494ad', 'label' => 'Oude sponsors'], ['id' => 'grp_e881053494ad_2', 'label' => 'Sponsors']],
            ],
            // Repeated labels collapse even after suffixing a collision.
            'repeated label collapses behind suffixed id' => [
                [
                    ['id' => 'grp_e881053494ad', 'label' => 'Oude sponsors'],
                    ['id' => '', 'label' => 'Sponsors'],
                    ['id' => '', 'label' => 'Sponsors'],
                ],
                [['id' => 'grp_e881053494ad', 'label' => 'Oude sponsors'], ['id' => 'grp_e881053494ad_2', 'label' => 'Sponsors']],
            ],
            'non-array returns empty' => ['not an array', []],
        ];
    }

    public function test_campaign_save_reassigns_duplicate_submitted_ids(): void
    {
        Functions\expect('wp_generate_uuid4')->once()->andReturn('generated-uuid');

        $campaigns = self::callPrivate(
            CommercialsPage::class,
            'sanitize_campaigns',
            [
                [
                    ['id' => 'camp_existing', 'name' => 'Eerste', 'channels' => ['tv1']],
                    ['id' => 'camp_existing', 'name' => 'Tweede', 'channels' => ['tv1']],
                ],
                ['tv1'],
                []
            ]
        );

        $this->assertSame('camp_existing', $campaigns[0]['id']);
        $this->assertSame('camp_generated-uuid', $campaigns[1]['id']);
        $this->assertCount(2, array_unique(array_column($campaigns, 'id')));
    }

    public function test_save_clears_campaign_reference_to_deleted_commercial_block(): void
    {
        $previous_post = $_POST;
        $_POST = [
            'teksttv_commercials_nonce' => 'valid',
            'teksttv_commercial_blocks' => [
                ['id' => 'cblock_kept', 'label' => 'Behouden'],
            ],
            'teksttv_campaigns' => [
                [
                    'id' => 'camp_existing',
                    'name' => 'Campagne',
                    'commercial_block_id' => 'cblock_deleted',
                    'channels' => ['tv1'],
                ],
            ],
        ];

        Functions\when('wp_verify_nonce')->justReturn(true);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_option')->alias(
            static fn (string $name, mixed $default = false): mixed => $name === 'teksttv_channels'
                ? [['slug' => 'tv1', 'label' => 'TV 1']]
                : $default
        );
        $updates = [];
        Functions\when('update_option')->alias(
            static function (string $name, mixed $value) use (&$updates): bool {
                $updates[$name] = $value;
                return true;
            }
        );
        Functions\when('add_settings_error')->justReturn(null);

        try {
            self::callPrivate(CommercialsPage::class, 'handle_save');
        } finally {
            $_POST = $previous_post;
        }

        $this->assertSame('', $updates['teksttv_campaigns'][0]['commercial_block_id']);
    }

    #[DataProvider('rejectedSaves')]
    public function test_save_rejects_request(string $nonce, bool $nonce_valid, int $capability_checks): void
    {
        $previous_post = $_POST;
        $_POST = ['teksttv_commercials_nonce' => $nonce];
        Functions\expect('wp_verify_nonce')->once()->with($nonce, 'teksttv_save_commercials')->andReturn($nonce_valid);
        Functions\expect('current_user_can')->times($capability_checks)->with('manage_teksttv_commercials')->andReturn(false);
        Functions\expect('update_option')->never();
        Functions\when('add_settings_error')->justReturn(null);

        try {
            self::callPrivate(CommercialsPage::class, 'handle_save');
        } finally {
            $_POST = $previous_post;
        }
    }

    /**
     * @return array<string, array{string, bool, int}>
     */
    public static function rejectedSaves(): array
    {
        return [
            'invalid nonce' => ['invalid', false, 0],
            'missing commercials capability' => ['valid', true, 1],
        ];
    }
}
