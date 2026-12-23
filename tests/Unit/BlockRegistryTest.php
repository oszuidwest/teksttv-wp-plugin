<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\BlockRegistry;
use TekstTV\Blocks\BuildContext;

class BlockRegistryTest extends TestCase
{
    private function registerTestBlock(string $slug = 'test_block', string $context = 'loop'): void
    {
        BlockRegistry::register($slug, [
            'label' => 'Test Block',
            'icon' => 'admin-post',
            'color' => '#000',
            'context' => $context,
            'render' => function () {
            },
            'save' => function ($raw) {
                return ['name' => $raw['name'] ?? ''];
            },
            'build' => function ($data) {
                return [['type' => 'test', 'data' => $data]];
            },
        ]);
    }

    public function test_register_and_get(): void
    {
        $this->registerTestBlock();
        $type = BlockRegistry::get('test_block');

        $this->assertNotNull($type);
        $this->assertSame('Test Block', $type['label']);
        $this->assertSame('loop', $type['context']);
    }

    public function test_get_returns_null_for_unregistered(): void
    {
        $this->assertNull(BlockRegistry::get('nonexistent'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('contextProvider')]
    public function test_all_filters_by_context(?string $context, array $expected): void
    {
        $this->registerTestBlock('loop_block', 'loop');
        $this->registerTestBlock('ticker_block', 'ticker');
        $this->registerTestBlock('both_block', 'both');

        $this->assertEqualsCanonicalizing($expected, array_keys(BlockRegistry::all($context)));
    }

    /**
     * @return array<string, array{?string, list<string>}>
     */
    public static function contextProvider(): array
    {
        return [
            'no context returns all types' => [null, ['loop_block', 'ticker_block', 'both_block']],
            'loop context includes both' => ['loop', ['loop_block', 'both_block']],
            'ticker context includes both' => ['ticker', ['ticker_block', 'both_block']],
        ];
    }

    public function test_save_returns_sanitized_data_with_type(): void
    {
        $this->registerTestBlock();
        $result = BlockRegistry::save('test_block', ['name' => 'My Block']);

        $this->assertIsArray($result);
        $this->assertSame('test_block', $result['type']);
        $this->assertSame('My Block', $result['name']);
    }

    public function test_save_returns_null_for_unknown_type(): void
    {
        $this->assertNull(BlockRegistry::save('nonexistent', ['foo' => 'bar']));
    }

    public function test_build_returns_slides_array(): void
    {
        $this->registerTestBlock();
        $result = BlockRegistry::build('test_block', ['key' => 'value'], 'tv1');

        $this->assertCount(1, $result);
        $this->assertSame('test', $result[0]['type']);
    }

    public function test_build_returns_empty_for_unknown_type(): void
    {
        $this->assertSame([], BlockRegistry::build('nonexistent', [], 'tv1'));
    }

    public function test_build_leaves_out_a_block_that_throws(): void
    {
        BuildContext::reset();
        BuildContext::mark_post_seen(11);
        BlockRegistry::register('broken', ['context' => 'loop', 'build' => static function (): array {
            BuildContext::mark_post_seen(12);
            throw new \TypeError('invalid data');
        }]);
        Functions\expect('error_log')->once()->with('TekstTV: Block "broken" failed: invalid data')->andReturn(true);

        $this->assertSame([], BlockRegistry::build('broken', [], 'tv1'));
        $this->assertSame([11], BuildContext::get_seen_post_ids());
    }
}
