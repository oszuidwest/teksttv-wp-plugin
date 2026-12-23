<?php

namespace TekstTV\Tests\Unit\Blocks\Loop;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\Blocks\Loop\WeatherLoopBlock;
use TekstTV\KnmiWeatherProvider;
use TekstTV\Tests\Unit\TestCase;
use TekstTV\WeatherProvider;

class WeatherLoopBlockTest extends TestCase
{
    /**
     * @param array<string, string> $raw
     * @param array<string, string|int> $expected
     */
    #[DataProvider('saveProvider')]
    public function test_save(array $raw, array $expected): void
    {
        $this->assertSame($expected, WeatherLoopBlock::save($raw));
    }

    /**
     * @return array<string, array{array<string, string>, array<string, string|int>}>
     */
    public static function saveProvider(): array
    {
        return [
            'all fields are stored' => [
                ['location' => 'Breda,NL', 'title' => 'Het weer', 'duration' => '15'],
                ['location' => 'Breda,NL', 'title' => 'Het weer', 'duration' => 15],
            ],
            'location is sanitized' => [
                ['location' => '<script>alert("xss")</script>Breda'],
                ['location' => 'alert("xss")Breda', 'title' => ''],
            ],
            'duration is clamped to UI max' => [
                ['location' => 'Breda,NL', 'duration' => '9999'],
                ['location' => 'Breda,NL', 'title' => '', 'duration' => 120],
            ],
            'empty duration is omitted' => [
                ['location' => 'Breda,NL', 'title' => 'Weer', 'duration' => ''],
                ['location' => 'Breda,NL', 'title' => 'Weer'],
            ],
            'missing fields default to empty' => [[], ['location' => '', 'title' => '']],
        ];
    }

    #[DataProvider('windDirectionProvider')]
    public function test_wind_deg_to_direction(float $degrees, string $expected): void
    {
        $this->assertSame($expected, WeatherLoopBlock::wind_deg_to_direction($degrees));
    }

    /**
     * @return array<string, array{float, string}>
     */
    public static function windDirectionProvider(): array
    {
        return [
            'north' => [0.0, 'N'],
            'northeast' => [45.0, 'NO'],
            'east' => [90.0, 'O'],
            'southeast' => [135.0, 'ZO'],
            'south' => [180.0, 'Z'],
            'southwest' => [225.0, 'ZW'],
            'west' => [270.0, 'W'],
            'northwest' => [315.0, 'NW'],
            '360 wraps to north' => [360.0, 'N'],
        ];
    }

    public function test_build_returns_empty_when_no_location(): void
    {
        $block = ['location' => '', 'title' => 'Weer'];
        $this->assertSame([], WeatherLoopBlock::build($block));
    }

    public function test_build_formats_output_correctly(): void
    {
        $mock_provider = \Mockery::mock(WeatherProvider::class);
        $mock_provider->shouldReceive('fetch')
            ->with('Breda,NL')
            ->andReturn([
                'city' => 'Breda',
                'days' => [
                    [
                        'date' => new \DateTime('2026-04-07'),
                        'temp_min' => 8.3,
                        'temp_max' => 15.7,
                        'weather_id' => 800,
                        'description' => 'Helder',
                        'icon' => '01d',
                        'wind_deg' => 180.0,
                        'wind_beaufort' => 4,
                    ],
                    [
                        'date' => new \DateTime('2026-04-08'),
                        'temp_min' => 10.1,
                        'temp_max' => 17.2,
                        'weather_id' => 802,
                        'description' => 'Bewolkt',
                        'icon' => '03d',
                        'wind_deg' => 270.0,
                        'wind_beaufort' => 2,
                    ],
                ],
                'climate' => ['min' => 3.5, 'max' => 13.8],
            ]);

        Functions\expect('apply_filters')
            ->once()
            ->with('teksttv_weather_provider', \Mockery::type(KnmiWeatherProvider::class))
            ->andReturn($mock_provider);

        $block = ['location' => 'Breda,NL', 'title' => 'Het weer', 'duration' => 20];
        $result = WeatherLoopBlock::build($block);

        $this->assertCount(1, $result);
        $slide = $result[0];
        $this->assertSame('weather', $slide['type']);
        $this->assertSame(20000, $slide['duration']);
        $this->assertSame('Het weer', $slide['title']);
        $this->assertSame('Breda', $slide['location']);
        $this->assertCount(2, $slide['days']);
        $this->assertSame(['temp_min' => 4, 'temp_max' => 14], $slide['climate']);

        $day1 = $slide['days'][0];
        $this->assertSame('dinsdag 7 apr', $day1['date']);
        $this->assertSame('vandaag', $day1['day_short']);
        $this->assertSame(8, $day1['temp_min']);
        $this->assertSame(16, $day1['temp_max']);
        $this->assertSame(800, $day1['weather_id']);
        $this->assertSame('Helder', $day1['description']);
        $this->assertSame('01d', $day1['icon']);
        $this->assertSame('Z', $day1['wind_direction']);
        $this->assertSame(4, $day1['wind_beaufort']);

        $day2 = $slide['days'][1];
        $this->assertSame('woensdag 8 apr', $day2['date']);
        $this->assertSame('wo', $day2['day_short']);
        $this->assertSame('W', $day2['wind_direction']);
    }

    public function test_build_returns_empty_when_fetch_fails(): void
    {
        $mock_provider = \Mockery::mock(WeatherProvider::class);
        $mock_provider->shouldReceive('fetch')->andReturn(null);

        Functions\expect('apply_filters')->andReturn($mock_provider);
        Functions\expect('error_log')->andReturn(true);

        $block = ['location' => 'Onbekend', 'title' => 'Weer'];
        $this->assertSame([], WeatherLoopBlock::build($block));
    }

    public function test_build_uses_default_duration_and_leaves_out_missing_climate(): void
    {
        $mock_provider = \Mockery::mock(WeatherProvider::class);
        $mock_provider->shouldReceive('fetch')->andReturn([
            'city' => 'Breda',
            'days' => [
                [
                    'date' => new \DateTime('2026-04-07'),
                    'temp_min' => 8.0, 'temp_max' => 16.0,
                    'weather_id' => 800, 'description' => 'Helder',
                    'icon' => '01d', 'wind_deg' => 0, 'wind_beaufort' => 0,
                ],
            ],
        ]);

        Functions\expect('apply_filters')->andReturn($mock_provider);
        $block = ['location' => 'Breda,NL', 'title' => 'Weer'];
        $result = WeatherLoopBlock::build($block);

        $this->assertSame(15000, $result[0]['duration']);
        $this->assertArrayNotHasKey('climate', $result[0]);
    }
}
