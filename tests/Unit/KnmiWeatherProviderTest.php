<?php

namespace TekstTV\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use TekstTV\KnmiWeatherProvider;

class KnmiWeatherProviderTest extends TestCase
{
    private const DETAIL = [
        'wind' => ['beaufort' => 5, 'degree' => 225],
        'climate' => ['averageTemperatureRange' => ['min' => 1.1, 'max' => 6.4]],
    ];

    /** @var list<string> */
    private array $urls = [];

    /**
     * @param array<string, int> $highs Maximum temperature per date.
     * @param array<string, mixed>|null $detail
     */
    private function mock_api(array $highs, ?array $detail): void
    {
        $forecast = [];
        foreach ($highs as $date => $high) {
            $forecast[] = ['date' => $date . 'T00:00:00Z', 'weatherType' => 1381, 'temperature' => ['min' => 6, 'max' => $high]];
        }
        Functions\when('current_datetime')->justReturn(new \DateTimeImmutable('2026-12-23 00:30'));
        Functions\when('sanitize_title')->returnArg();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('wp_remote_retrieve_response_code')->alias(static fn(?array $body): int => $body === null ? 500 : 200);
        Functions\when('wp_remote_retrieve_body')->alias('json_encode');
        Functions\when('wp_remote_get')->alias(function (string $url) use ($forecast, $detail): ?array {
            $this->urls[] = $url;
            return match (true) {
                str_contains($url, 'pdok') => ['response' => ['docs' => [
                    ['woonplaatsnaam' => 'Breda', 'centroide_ll' => 'POINT(4.75557262 51.5803579)'],
                ]]],
                str_contains($url, '/detail') => $detail,
                default => ['daily' => ['forecast' => $forecast]],
            };
        });
    }

    public function test_fetch_returns_forecast_from_today_with_wind_and_climate(): void
    {
        $this->mock_api(['2026-12-22' => 8, '2026-12-23' => 10, '2026-12-24' => 12], self::DETAIL);
        Functions\expect('set_transient')->twice();

        $result = (new KnmiWeatherProvider())->fetch('Breda, NL');

        $this->assertSame('Breda', $result['city']);
        $this->assertSame(['min' => 1.0, 'max' => 6.0], $result['climate']);
        $this->assertCount(2, $result['days']);
        $this->assertEquals([
            'date' => new \DateTime('2026-12-23'),
            'temp_min' => 6,
            'temp_max' => 10,
            'weather_id' => 1381,
            'icon' => '09',
            'description' => 'Af en toe een bui',
            'wind_beaufort' => 5,
            'wind_deg' => 225,
        ], $result['days'][0]);
        $this->assertSame('https://api.app.knmi.cloud/weather/detail?location=A409&date=2026-12-24', end($this->urls));
    }

    /**
     * @param array<string, int> $highs
     * @param array<string, mixed>|null $detail
     */
    #[DataProvider('unusableForecasts')]
    public function test_fetch_does_not_cache_an_unusable_forecast(array $highs, ?array $detail): void
    {
        $this->mock_api($highs, $detail);
        // Only the place is cached.
        Functions\expect('set_transient')->once()->with('teksttv_pdok_Breda', \Mockery::any(), \Mockery::any());

        $this->assertNull((new KnmiWeatherProvider())->fetch('Breda'));
    }

    /** @return array<string, array{array<string, int>, array<string, mixed>|null}> */
    public static function unusableForecasts(): array
    {
        return [
            'failed wind request' => [['2026-12-23' => 10], null],
            'today is missing' => [['2026-12-24' => 10], self::DETAIL],
        ];
    }
}
