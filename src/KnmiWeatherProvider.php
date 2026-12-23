<?php

namespace TekstTV;

/**
 * Forecast and climate average from the API behind the KNMI app. Only covers the Netherlands.
 *
 * @see https://gitlab.com/KNMI-OSS/KNMI-App/knmi-app-openapi-spec
 */
class KnmiWeatherProvider implements WeatherProvider
{
    private const API = 'https://api.app.knmi.cloud';
    private const DAYS = 5;

    /** @return array<string, mixed>|null */
    public function fetch(string $location): ?array
    {
        // A cached forecast must not outlive its first day.
        $today = current_datetime()->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('Y-m-d');
        $cache_key = 'teksttv_knmi_' . $today . '_' . sanitize_title($location);
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return $cached;
        }

        $place = $this->geocode($location);
        $result = $place ? $this->fetch_forecast($place, $today) : null;
        if ($result) {
            set_transient($cache_key, $result, HOUR_IN_SECONDS);
        }

        return $result;
    }

    /** @return array{lat: float, lon: float, name: string}|null */
    private function geocode(string $location): ?array
    {
        $cache_key = 'teksttv_pdok_' . sanitize_title($location);
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return $cached;
        }

        $data = $this->get_json('https://api.pdok.nl/bzk/locatieserver/search/v3_1/free', [
            'q' => $location,
            'fq' => 'type:woonplaats',
            'fl' => 'woonplaatsnaam,centroide_ll',
            'rows' => 1,
        ]);
        $place = $data['response']['docs'][0] ?? null;
        if (sscanf($place['centroide_ll'] ?? '', 'POINT(%f %f)', $lon, $lat) !== 2) {
            return null;
        }

        $coords = ['lat' => $lat, 'lon' => $lon, 'name' => $place['woonplaatsnaam']];
        set_transient($cache_key, $coords, WEEK_IN_SECONDS);

        return $coords;
    }

    /**
     * @param array{lat: float, lon: float, name: string} $place
     * @return array<string, mixed>|null
     */
    private function fetch_forecast(array $place, string $today): ?array
    {
        // Forecast grid of the KNMI app: 35 rows from the north by 30 columns from the west.
        $row = (int) ((53.6 - $place['lat']) * 35 / 2.9);
        $column = (int) (($place['lon'] - 3.2) * 30 / 4.2);
        $cell = 'A' . ($row + $column * 35);

        $forecast = $this->get_json(self::API . '/weather', ['location' => $cell])['daily']['forecast'] ?? [];
        // Just after midnight the list can still start with yesterday. Temperatures are optional in the API.
        $forecast = array_slice(array_filter(
            $forecast,
            static fn(array $day): bool => $day['date'] >= $today && isset($day['temperature']['min'], $day['temperature']['max'])
        ), 0, self::DAYS);
        // The slide calls the first day "vandaag".
        if (!str_starts_with($forecast[0]['date'] ?? '', $today)) {
            return null;
        }

        $days = [];
        $climate = null;
        foreach ($forecast as $day) {
            $date = substr($day['date'], 0, 10);
            $detail = $this->get_json(self::API . '/weather/detail', ['location' => $cell, 'date' => $date]);
            if (!isset($detail['wind']['beaufort'])) {
                return null;
            }

            // round() throws on anything but a number, so bad data is never cached.
            $range = $detail['climate']['averageTemperatureRange'] ?? [];
            if (isset($range['min'], $range['max'])) {
                $climate ??= ['min' => round($range['min']), 'max' => round($range['max'])];
            }
            $type = $day['weatherType'] ?? 0;
            [$icon, $description] = self::weather_type($type);
            $days[] = [
                'date' => new \DateTime($date),
                'temp_min' => round($day['temperature']['min']),
                'temp_max' => round($day['temperature']['max']),
                'weather_id' => $type,
                'icon' => $icon,
                'description' => $description,
                'wind_beaufort' => round($detail['wind']['beaufort']),
                'wind_deg' => round($detail['wind']['degree'] ?? 0),
            ];
        }

        return ['city' => $place['name'], 'days' => $days, 'climate' => $climate];
    }

    /**
     * @param array<string, string|int> $query
     * @return array<string, mixed>|null
     */
    private function get_json(string $url, array $query): ?array
    {
        // A forecast takes seven requests and the playout waits 30 seconds for the whole feed.
        $response = wp_remote_get($url . '?' . http_build_query($query), ['timeout' => 3]);
        if (wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }

    /**
     * Playout icon and a description in everyday Dutch. KNMI has separate types for after sunset and for
     * early warnings (1363-1371, 1448).
     *
     * @return array{string, string}
     */
    private static function weather_type(int $type): array
    {
        return match ($type) {
            1365 => ['01d', 'Hitte'],
            1372 => ['01d', 'Zonnig'],
            1373 => ['01n', 'Helder'],
            1367 => ['04d', 'Kou'],
            1369 => ['04d', 'Windstoten'],
            1363 => ['04d', 'Gevaarlijk weer'],
            1374 => ['04d', 'Bewolkt'],
            1375 => ['03d', 'Af en toe zon'],
            1376 => ['03n', 'Opklaringen'],
            1377 => ['09', 'Wat regen'],
            1378 => ['09', 'Regen'],
            1371, 1379 => ['10', 'Veel regen'],
            1380 => ['09d', 'Zon en een bui'],
            1381 => ['09', 'Af en toe een bui'],
            1382 => ['09d', 'Zon en buien'],
            1383 => ['09', 'Buien'],
            1384 => ['09d', 'Zon en stevige buien'],
            1385 => ['10', 'Stevige buien'],
            1386, 1388 => ['09', 'Motregen'],
            1387 => ['09d', 'Zon en motregen'],
            1366 => ['11', 'Windhozen'],
            1368, 1389, 1390, 1391, 1392, 1393, 1394, 1448 => ['11', 'Onweersbuien'],
            1395, 1396, 1397 => ['11', 'Onweer met hagel'],
            1398, 1399, 1400, 1401, 1402, 1403 => ['11', 'Onweer met winterse buien'],
            1404, 1405, 1406 => ['13', 'Wat sneeuw'],
            1407, 1408, 1409 => ['13', 'Sneeuw'],
            1410, 1411, 1412 => ['13', 'Veel sneeuw'],
            1413, 1414, 1415 => ['13', 'Natte sneeuw'],
            1416, 1417, 1418 => ['13', 'Hagelbuien'],
            1364, 1419 => ['13', 'Gladheid'],
            1370, 1420 => ['50', 'Mist'],
            default => ['04d', ''],
        };
    }
}
