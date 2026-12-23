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

    private string $last_url = '';

    /** @var array<string, int> Lifetime per cache key. */
    private array $cached = [];

    /** @param array<string, mixed>|null $detail */
    private function mock_api(string $first_day, ?array $detail): void
    {
        $forecast = [];
        foreach (range(0, 6) as $day) {
            $date = date('Y-m-d', strtotime("$first_day +$day days"));
            $forecast[] = ['date' => $date . 'T00:00:00Z', 'weatherType' => 1381, 'temperature' => ['min' => 6, 'max' => 10 + $day]];
        }
        Functions\when('current_datetime')->justReturn(new \DateTimeImmutable('2026-12-22 23:30 UTC'));
        Functions\when('sanitize_title')->returnArg();
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->alias(fn(string $key, mixed $value, int $lifetime): int => $this->cached[$key] = $lifetime);
        Functions\when('wp_remote_retrieve_response_code')->alias(static fn(?array $body): int => $body === null ? 500 : 200);
        Functions\when('wp_remote_retrieve_body')->alias('json_encode');
        Functions\when('wp_remote_get')->alias(function (string $url) use ($forecast, $detail): ?array {
            $this->last_url = $url;
            return match ($url) {
                'https://api.pdok.nl/bzk/locatieserver/search/v3_1/free?q=Breda&fq=type%3Awoonplaats&fl=woonplaatsnaam%2Ccentroide_ll&rows=1' => ['response' => ['docs' => [
                    ['woonplaatsnaam' => 'Breda', 'centroide_ll' => 'POINT(4.75557262 51.5803579)'],
                ]]],
                'https://api.app.knmi.cloud/weather?location=A409' => ['daily' => ['forecast' => $forecast]],
                default => $detail,
            };
        });
    }

    public function test_fetch_returns_forecast_from_today_with_wind_and_climate(): void
    {
        $this->mock_api('2026-12-22', self::DETAIL);

        $result = (new KnmiWeatherProvider())->fetch('Breda');

        $this->assertSame(['teksttv_pdok_Breda' => WEEK_IN_SECONDS, 'teksttv_knmi_2026-12-23_Breda' => HOUR_IN_SECONDS], $this->cached);
        $this->assertSame('Breda', $result['city']);
        $this->assertSame(['min' => 1.0, 'max' => 6.0], $result['climate']);
        $this->assertCount(5, $result['days']);
        $this->assertEquals([
            'date' => new \DateTime('2026-12-23'),
            'temp_min' => 6,
            'temp_max' => 11,
            'weather_id' => 1381,
            'icon' => '09',
            'description' => 'Af en toe een bui',
            'wind_beaufort' => 5,
            'wind_deg' => 225,
        ], $result['days'][0]);
        $this->assertSame('https://api.app.knmi.cloud/weather/detail?location=A409&date=2026-12-27', $this->last_url);
    }

    /** @param array<string, mixed>|null $detail */
    #[DataProvider('unusableForecasts')]
    public function test_fetch_does_not_cache_an_unusable_forecast(string $first_day, ?array $detail): void
    {
        $this->mock_api($first_day, $detail);

        $this->assertNull((new KnmiWeatherProvider())->fetch('Breda'));
        $this->assertSame(['teksttv_pdok_Breda' => WEEK_IN_SECONDS], $this->cached);
    }

    /** @return array<string, array{string, array<string, mixed>|null}> */
    public static function unusableForecasts(): array
    {
        return [
            'failed wind request' => ['2026-12-23', null],
            'today is missing' => ['2026-12-24', self::DETAIL],
        ];
    }
}
