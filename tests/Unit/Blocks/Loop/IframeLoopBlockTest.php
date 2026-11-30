<?php

namespace TekstTV\Tests\Unit\Blocks\Loop;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Blocks\Loop\IframeLoopBlock;
use TekstTV\Tests\Unit\TestCase;

class IframeLoopBlockTest extends TestCase
{
    private static function passThroughUrlSanitization(): void
    {
        Functions\when('esc_url_raw')->alias(static fn(string $url): string => $url);
    }

    public function test_save_sanitizes_url(): void
    {
        Functions\expect('esc_url_raw')
            ->once()
            ->with('https://example.com/embed', ['http', 'https'])
            ->andReturn('https://example.com/embed');

        $result = IframeLoopBlock::save(['url' => '  https://example.com/embed  ']);
        $this->assertSame('https://example.com/embed', $result['url']);
    }

    /**
     * @param array<string, string> $raw
     * @param array<string, string|int> $expected
     */
    #[DataProvider('saveProvider')]
    public function test_save(array $raw, array $expected): void
    {
        self::passThroughUrlSanitization();

        $this->assertSame($expected, IframeLoopBlock::save($raw));
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string|int>}>
     */
    public static function saveProvider(): array
    {
        return [
            'name is stored' => [
                ['name' => 'Weerdashboard', 'url' => 'https://example.com'],
                ['name' => 'Weerdashboard', 'url' => 'https://example.com'],
            ],
            'missing name defaults to empty' => [
                ['url' => 'https://example.com'],
                ['name' => '', 'url' => 'https://example.com'],
            ],
            'http url is accepted' => [
                ['url' => 'http://example.com/embed'],
                ['name' => '', 'url' => 'http://example.com/embed'],
            ],
            'duration is stored' => [
                ['url' => 'https://example.com', 'duration' => '45'],
                ['name' => '', 'url' => 'https://example.com', 'duration' => 45],
            ],
            'empty duration is omitted' => [
                ['url' => 'https://example.com', 'duration' => ''],
                ['name' => '', 'url' => 'https://example.com'],
            ],
            'missing url defaults to empty' => [[], ['name' => '', 'url' => '']],
        ];
    }

    #[DataProvider('unsupportedUrlProvider')]
    public function test_save_rejects_unsupported_or_invalid_url(string $url): void
    {
        self::passThroughUrlSanitization();

        $this->assertSame('', IframeLoopBlock::save(['url' => $url])['url']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsupportedUrlProvider(): array
    {
        return [
            'ftp scheme' => ['ftp://example.com/file'],
            'javascript scheme' => ['javascript:alert(1)'],
            'relative path' => ['/relative'],
            'scheme without host' => ['https://'],
            'not a url' => ['not a url'],
        ];
    }

    public function test_build_returns_empty_when_no_url(): void
    {
        self::passThroughUrlSanitization();

        $this->assertSame([], IframeLoopBlock::build(['url' => '   ']));
    }

    public function test_build_returns_slide_with_custom_duration(): void
    {
        self::passThroughUrlSanitization();

        $block = ['name' => 'Weerdashboard', 'url' => 'https://example.com/embed', 'duration' => 45];
        $result = IframeLoopBlock::build($block);

        $this->assertCount(1, $result);
        $this->assertSame('iframe', $result[0]['type']);
        $this->assertSame(45000, $result[0]['duration']);
        $this->assertSame('https://example.com/embed', $result[0]['url']);
        // Keep admin-only names out of slide payloads.
        $this->assertArrayNotHasKey('name', $result[0]);
    }

    public function test_build_uses_default_duration(): void
    {
        self::passThroughUrlSanitization();
        Functions\expect('get_option')->once()->with('teksttv_duration_iframe', 30)->andReturn(30);

        $result = IframeLoopBlock::build(['url' => 'https://example.com/embed']);

        $this->assertSame(30000, $result[0]['duration']);
    }

    #[DataProvider('unsupportedUrlProvider')]
    public function test_build_rejects_previously_stored_unsupported_url(string $url): void
    {
        self::passThroughUrlSanitization();

        $this->assertSame([], IframeLoopBlock::build(['url' => $url]));
    }
}
