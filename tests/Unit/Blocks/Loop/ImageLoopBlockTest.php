<?php

namespace TekstTV\Tests\Unit\Blocks\Loop;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Blocks\Loop\ImageLoopBlock;
use TekstTV\Tests\Unit\TestCase;

class ImageLoopBlockTest extends TestCase
{
    /**
     * @param array<string, string> $raw
     * @param array<string, int> $expected
     */
    #[DataProvider('saveProvider')]
    public function test_save(array $raw, array $expected): void
    {
        $this->assertSame($expected, ImageLoopBlock::save($raw));
    }

    /**
     * @return array<string, array{array<string, string>, array<string, int>}>
     */
    public static function saveProvider(): array
    {
        return [
            'image id is cast to int' => [['image_id' => '42'], ['image_id' => 42]],
            'duration is stored' => [['image_id' => '42', 'duration' => '10'], ['image_id' => 42, 'duration' => 10]],
            'empty duration is omitted' => [['image_id' => '42', 'duration' => ''], ['image_id' => 42]],
            'duration is clamped to UI max' => [['image_id' => '42', 'duration' => '9999'], ['image_id' => 42, 'duration' => 120]],
            'missing image id defaults to zero' => [[], ['image_id' => 0]],
        ];
    }

    public function test_build_returns_empty_when_no_image_id(): void
    {

        $this->assertSame([], ImageLoopBlock::build(['image_id' => 0]));
    }

    public function test_build_returns_slide_with_custom_duration(): void
    {
        Functions\expect('wp_get_attachment_image_url')->once()->with(42, 'large')->andReturn('https://example.com/image.jpg');
        Functions\expect('wp_get_attachment_caption')->once()->with(42)->andReturn('');
        Functions\expect('apply_filters')->andReturnUsing(function ($tag, $value) {
            return $tag === 'teksttv_image_url' ? $value : '';
        });

        $block = ['image_id' => 42, 'duration' => 10];
        $result = ImageLoopBlock::build($block);

        $this->assertCount(1, $result);
        $this->assertSame('image', $result[0]['type']);
        $this->assertSame(10000, $result[0]['duration']);
        $this->assertSame('https://example.com/image.jpg', $result[0]['url']);
    }

    public function test_build_uses_default_duration(): void
    {
        Functions\expect('wp_get_attachment_image_url')->andReturn('https://example.com/image.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('');
        Functions\expect('get_option')->once()->with('teksttv_duration_image', 7)->andReturn(7);

        $block = ['image_id' => 42];
        $result = ImageLoopBlock::build($block);

        $this->assertSame(7000, $result[0]['duration']);
    }

    public function test_build_returns_empty_when_attachment_not_found(): void
    {
        Functions\expect('wp_get_attachment_image_url')->andReturn(false);

        $block = ['image_id' => 999];
        $this->assertSame([], ImageLoopBlock::build($block));
    }

    public function test_build_omits_slide_when_url_filter_returns_empty(): void
    {
        Functions\expect('wp_get_attachment_image_url')->andReturn('https://example.com/photo.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('Bijschrift');
        Functions\expect('apply_filters')->andReturn('');

        $this->assertSame([], ImageLoopBlock::build(['image_id' => 42, 'duration' => 7]));
    }

    public function test_build_includes_attribution(): void
    {
        // Also the only check that the block passes the image_slide slot to the URL filter.
        Functions\expect('wp_get_attachment_image_url')->andReturn('https://example.com/photo.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('');
        Functions\expect('apply_filters')
            ->once()
            ->with('teksttv_image_url', 'https://example.com/photo.jpg', 42, 'image_slide')
            ->andReturnArg(1);
        Functions\expect('apply_filters')
            ->once()
            ->with('teksttv_image_attribution', '', 42)
            ->andReturn('Foto: Jan Jansen');
        Functions\expect('get_option')->once()->with('teksttv_duration_image', 7)->andReturn(7);

        $result = ImageLoopBlock::build(['image_id' => 42]);

        $this->assertSame('Foto: Jan Jansen', $result[0]['attribution']);
        $this->assertArrayNotHasKey('caption', $result[0]);
    }

    public function test_build_includes_both_caption_and_attribution(): void
    {
        Functions\expect('wp_get_attachment_image_url')->andReturn('https://example.com/photo.jpg');
        Functions\expect('wp_get_attachment_caption')->andReturn('Zonsondergang');
        Functions\expect('apply_filters')->andReturn('Foto: ANP');
        Functions\expect('get_option')->once()->with('teksttv_duration_image', 7)->andReturn(7);

        $result = ImageLoopBlock::build(['image_id' => 42]);

        $this->assertSame('Zonsondergang', $result[0]['caption']);
        $this->assertSame('Foto: ANP', $result[0]['attribution']);
    }
}
