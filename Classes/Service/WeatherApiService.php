<?php
declare(strict_types=1);

namespace AndreasKastl\Openweatherapi\Service;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

final class WeatherApiService
{
    private const FREE_ENDPOINT = 'https://api.open-meteo.com/v1/forecast';
    private const COMMERCIAL_ENDPOINT = 'https://customer-api.open-meteo.com/v1/forecast';

    private RequestFactory $requestFactory;

    public function __construct(RequestFactory $requestFactory)
    {
        $this->requestFactory = $requestFactory;
    }

    /**
     * @return array{
     *     days: list<array<string, int|float|string|list<array<string, int|float|string|bool|null>>>>,
     *     current: array<string, int|float|string>
     * }
     */
    public function getForecast(
        float $latitude,
        float $longitude,
        string $apiMode,
        string $apiKey = '',
        string $temperatureUnit = 'celsius',
        string $windSpeedUnit = 'kmh',
        string $precipitationUnit = 'mm',
        string $timezone = 'auto',
        bool $includeInteractiveData = false
    ): array {
        if (
            !is_finite($latitude)
            || $latitude < -90
            || $latitude > 90
            || !is_finite($longitude)
            || $longitude < -180
            || $longitude > 180
        ) {
            throw new WeatherApiException('Open-Meteo coordinates are outside the valid range.');
        }
        if (!in_array($apiMode, ['free', 'commercial'], true)) {
            throw new WeatherApiException('Unsupported Open-Meteo API mode.');
        }
        if ($apiMode === 'commercial' && trim($apiKey) === '') {
            throw new WeatherApiException('The commercial Open-Meteo API key is missing.');
        }
        if (!in_array($temperatureUnit, ['celsius', 'fahrenheit'], true)) {
            throw new WeatherApiException('Unsupported Open-Meteo temperature unit.');
        }
        if (!in_array($windSpeedUnit, ['kmh', 'ms', 'mph', 'kn'], true)) {
            throw new WeatherApiException('Unsupported Open-Meteo wind speed unit.');
        }
        if (!in_array($precipitationUnit, ['mm', 'inch'], true)) {
            throw new WeatherApiException('Unsupported Open-Meteo precipitation unit.');
        }
        if (!self::isValidTimezone($timezone)) {
            throw new WeatherApiException('Unsupported Open-Meteo timezone.');
        }

        $query = [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,apparent_temperature_max,apparent_temperature_min,precipitation_probability_max,precipitation_sum,rain_sum,showers_sum,snowfall_sum,wind_speed_10m_max,wind_direction_10m_dominant,wind_gusts_10m_max,sunrise,sunset,sunshine_duration,uv_index_max',
            'hourly' => 'relative_humidity_2m',
            'forecast_days' => 8,
            'timezone' => $timezone,
            'temperature_unit' => $temperatureUnit,
            'wind_speed_unit' => $windSpeedUnit,
            'precipitation_unit' => $precipitationUnit,
        ];
        if ($includeInteractiveData) {
            $query['hourly'] = 'temperature_2m,precipitation,precipitation_probability,weather_code,wind_speed_10m,wind_direction_10m,relative_humidity_2m';
            $query['current'] = 'temperature_2m,apparent_temperature,precipitation,weather_code,wind_speed_10m,wind_direction_10m,wind_gusts_10m,relative_humidity_2m';
        }
        if ($apiMode === 'commercial') {
            $query['apikey'] = trim($apiKey);
        }

        try {
            $response = $this->requestFactory->request(
                $apiMode === 'commercial' ? self::COMMERCIAL_ENDPOINT : self::FREE_ENDPOINT,
                'GET',
                ['query' => $query, 'timeout' => 10]
            );
            if ($response->getStatusCode() !== 200) {
                throw new WeatherApiException('Open-Meteo returned HTTP ' . $response->getStatusCode() . '.');
            }
            $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (ClientExceptionInterface|JsonException $exception) {
            throw new WeatherApiException('Unable to retrieve a valid Open-Meteo response.', 0, $exception);
        }

        if (
            !is_array($data)
            || !isset($data['daily'], $data['daily_units'])
            || !is_array($data['daily'])
            || !is_array($data['daily_units'])
            || ($includeInteractiveData && !is_array($data['current'] ?? null))
            || ($includeInteractiveData && !is_array($data['current_units'] ?? null))
            || !is_array($data['hourly'] ?? null)
        ) {
            throw new WeatherApiException('Open-Meteo response does not contain daily forecast data.');
        }

        $daily = $data['daily'];
        $dailyUnits = $data['daily_units'];
        $requiredFields = [
            'time',
            'weather_code',
            'temperature_2m_min',
            'temperature_2m_max',
            'apparent_temperature_min',
            'apparent_temperature_max',
            'precipitation_probability_max',
            'precipitation_sum',
            'rain_sum',
            'showers_sum',
            'snowfall_sum',
            'wind_speed_10m_max',
            'wind_direction_10m_dominant',
            'wind_gusts_10m_max',
            'sunrise',
            'sunset',
            'sunshine_duration',
            'uv_index_max',
        ];
        foreach ($requiredFields as $field) {
            if (
                !isset($daily[$field])
                || !is_array($daily[$field])
                || !array_is_list($daily[$field])
            ) {
                throw new WeatherApiException('Open-Meteo response is missing daily field: ' . $field);
            }
        }

        $forecastDays = count($daily['time']);
        if ($forecastDays < 8) {
            throw new WeatherApiException('Open-Meteo returned fewer than eight forecast days.');
        }
        foreach ($requiredFields as $field) {
            if (count($daily[$field]) !== $forecastDays) {
                throw new WeatherApiException('Open-Meteo returned inconsistent daily forecast data.');
            }
        }

        $numericFields = array_diff($requiredFields, ['time', 'sunrise', 'sunset']);
        $nonNegativeFields = [
            'precipitation_probability_max',
            'precipitation_sum',
            'rain_sum',
            'showers_sum',
            'snowfall_sum',
            'wind_speed_10m_max',
            'wind_gusts_10m_max',
            'sunshine_duration',
            'uv_index_max',
        ];
        foreach ($numericFields as $field) {
            foreach ($daily[$field] as $value) {
                if (
                    $value !== null
                    && ((!is_int($value) && !is_float($value)) || !is_finite((float)$value))
                ) {
                    throw new WeatherApiException('Open-Meteo returned an invalid value for daily field: ' . $field);
                }
                if (
                    $value !== null
                    && (
                        (in_array($field, $nonNegativeFields, true) && $value < 0)
                        || ($field === 'precipitation_probability_max' && $value > 100)
                        || ($field === 'wind_direction_10m_dominant' && ($value < 0 || $value > 360))
                    )
                ) {
                    throw new WeatherApiException('Open-Meteo returned an out-of-range value for daily field: ' . $field);
                }
            }
        }

        foreach ($daily['sunrise'] as $value) {
            if ($value !== null && (!is_string($value) || !$this->isValidDateTime($value))) {
                throw new WeatherApiException('Open-Meteo returned an invalid sunrise value.');
            }
        }
        foreach ($daily['sunset'] as $value) {
            if ($value !== null && (!is_string($value) || !$this->isValidDateTime($value))) {
                throw new WeatherApiException('Open-Meteo returned an invalid sunset value.');
            }
        }

        if (
            !isset(
                $data['hourly']['time'],
                $data['hourly']['relative_humidity_2m']
            )
            || !is_array($data['hourly']['time'])
            || !is_array($data['hourly']['relative_humidity_2m'])
            || !array_is_list($data['hourly']['time'])
            || !array_is_list($data['hourly']['relative_humidity_2m'])
            || count($data['hourly']['time']) !== count($data['hourly']['relative_humidity_2m'])
        ) {
            throw new WeatherApiException('Open-Meteo response is missing hourly relative humidity data.');
        }
        $dailyHumidity = $this->getDailyHumidity(
            $data['hourly']['time'],
            $data['hourly']['relative_humidity_2m']
        );
        $dailyTemperatureCurves = [];
        $dailyPrecipitationCurves = [];
        $dailyWindCurves = [];
        $dailyTemperatureAverages = [];
        $dailyHourlyWind = [];
        $current = [];
        if ($includeInteractiveData) {
            foreach (['temperature_2m', 'precipitation', 'precipitation_probability', 'weather_code', 'wind_speed_10m', 'wind_direction_10m'] as $field) {
                if (
                    !isset($data['hourly'][$field])
                    || !is_array($data['hourly'][$field])
                    || !array_is_list($data['hourly'][$field])
                    || count($data['hourly']['time']) !== count($data['hourly'][$field])
                ) {
                    throw new WeatherApiException('Open-Meteo response is missing hourly data for: ' . $field);
                }
            }
            $hourlyDetails = $this->getDailyHourlyDetails(
                $data['hourly']['time'],
                $data['hourly']['temperature_2m'],
                $data['hourly']['precipitation'],
                $data['hourly']['wind_speed_10m'],
                $data['hourly']['wind_direction_10m'],
                $data['hourly']['weather_code'],
                $data['hourly']['precipitation_probability']
            );
            $dailyTemperatureCurves = $hourlyDetails['temperatureCurves'];
            $dailyPrecipitationCurves = $hourlyDetails['precipitationCurves'];
            $dailyWindCurves = $hourlyDetails['windCurves'];
            $dailyTemperatureAverages = $hourlyDetails['temperatureAverages'];
            $dailyHourlyWind = $hourlyDetails['wind'];
            $current = $this->getCurrentConditions($data['current'], $data['current_units']);
        }

        $forecast = [];
        foreach ($daily['time'] as $index => $date) {
            if (
                !is_string($date)
                || !$this->isValidDate($date)
                || !isset($daily['weather_code'][$index])
                || !is_numeric($daily['weather_code'][$index])
                || (float)$daily['weather_code'][$index] !== (float)(int)$daily['weather_code'][$index]
            ) {
                throw new WeatherApiException('Open-Meteo returned an incomplete daily forecast.');
            }
            if (!isset($dailyHumidity[$date])) {
                throw new WeatherApiException('Open-Meteo returned no hourly humidity values for ' . $date . '.');
            }
            if (
                $includeInteractiveData
                && (
                    !isset($dailyTemperatureCurves[$date])
                    || !isset($dailyPrecipitationCurves[$date])
                    || !isset($dailyWindCurves[$date])
                    || !isset($dailyTemperatureAverages[$date])
                    || !isset($dailyHourlyWind[$date])
                )
            ) {
                throw new WeatherApiException('Open-Meteo returned incomplete hourly forecast values for ' . $date . '.');
            }
            $weather = $this->getWeatherDescription((int)$daily['weather_code'][$index]);
            $weather['description'] = LocalizationUtility::translate(
                'weatherCode.' . (int)$daily['weather_code'][$index],
                'openweatherapi'
            ) ?: $weather['description'];
            $forecastDay = [
                'd' => $date,
                'wc' => (int)$daily['weather_code'][$index],
                'w' => $weather['icon'],
                'w_txt' => $weather['description'],
                'tn' => $this->formatValue($daily['temperature_2m_min'][$index] ?? null),
                'tx' => $this->formatValue($daily['temperature_2m_max'][$index] ?? null),
                'temperature_min_rounded' => $this->formatRoundedValue($daily['temperature_2m_min'][$index] ?? null),
                'temperature_max_rounded' => $this->formatRoundedValue($daily['temperature_2m_max'][$index] ?? null),
                'temperature_unit' => $this->getUnit($dailyUnits, 'temperature_2m_min'),
                'atn' => $this->formatValue($daily['apparent_temperature_min'][$index] ?? null),
                'atx' => $this->formatValue($daily['apparent_temperature_max'][$index] ?? null),
                'apparent_temperature_min_rounded' => $this->formatRoundedValue($daily['apparent_temperature_min'][$index] ?? null),
                'apparent_temperature_max_rounded' => $this->formatRoundedValue($daily['apparent_temperature_max'][$index] ?? null),
                'ws' => $this->formatValue($daily['wind_speed_10m_max'][$index] ?? null),
                'wind_speed_max_rounded' => $this->formatRoundedValue($daily['wind_speed_10m_max'][$index] ?? null),
                'wind_speed_unit' => $this->getUnit($dailyUnits, 'wind_speed_10m_max'),
                'wd_txt' => $this->formatDirection($daily['wind_direction_10m_dominant'][$index] ?? null),
                'wd_compass' => $this->formatCompassDirection($daily['wind_direction_10m_dominant'][$index] ?? null),
                'wd' => $this->formatValue($daily['wind_direction_10m_dominant'][$index] ?? null),
                'wg' => $this->formatValue($daily['wind_gusts_10m_max'][$index] ?? null),
                'wind_gusts_max_rounded' => $this->formatRoundedValue($daily['wind_gusts_10m_max'][$index] ?? null),
                'pc' => $this->formatValue($daily['precipitation_probability_max'][$index] ?? null),
                'ps' => $this->formatValue($daily['precipitation_sum'][$index] ?? null),
                'precipitation_unit' => $this->getUnit($dailyUnits, 'precipitation_sum'),
                'rs' => $this->formatValue($daily['rain_sum'][$index] ?? null),
                'shs' => $this->formatValue($daily['showers_sum'][$index] ?? null),
                'sn' => $this->formatValue($daily['snowfall_sum'][$index] ?? null),
                'snowfall_unit' => $this->getUnit($dailyUnits, 'snowfall_sum'),
                'uv' => $this->formatValue($daily['uv_index_max'][$index] ?? null),
                'sd' => $this->formatValue(
                    isset($daily['sunshine_duration'][$index])
                        ? round((float)$daily['sunshine_duration'][$index] / 60)
                        : null
                ),
                'rh' => $dailyHumidity[$date],
                'sr' => $this->formatTime($daily['sunrise'][$index] ?? null),
                'ss' => $this->formatTime($daily['sunset'][$index] ?? null),
            ];
            if ($includeInteractiveData) {
                $forecastDay['weekday'] = $this->getWeekdayLabel($date);
                $forecastDay['weekday_long'] = $this->getWeekdayLongLabel($date);
                $forecastDay['temperature_curve'] = $dailyTemperatureCurves[$date];
                $forecastDay['precipitation_curve'] = $dailyPrecipitationCurves[$date];
                $forecastDay['wind_curve'] = $dailyWindCurves[$date];
                $forecastDay['temperature_average'] = $dailyTemperatureAverages[$date];
                $forecastDay['hourly_wind'] = $dailyHourlyWind[$date];
            }
            $forecast[] = $forecastDay;
        }

        return [
            'days' => $forecast,
            'current' => $current,
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $units
     * @return array<string, int|float|string>
     */
    private function getCurrentConditions(array $current, array $units): array
    {
        $requiredFields = [
            'time',
            'temperature_2m',
            'apparent_temperature',
            'precipitation',
            'weather_code',
            'wind_speed_10m',
            'wind_direction_10m',
            'wind_gusts_10m',
            'relative_humidity_2m',
        ];
        foreach ($requiredFields as $field) {
            if (!array_key_exists($field, $current)) {
                throw new WeatherApiException('Open-Meteo response is missing current field: ' . $field);
            }
        }
        if (
            !is_string($current['time'])
            || !$this->isValidDateTime($current['time'])
            || !is_numeric($current['temperature_2m'])
            || !is_finite((float)$current['temperature_2m'])
            || !is_numeric($current['weather_code'])
            || (float)$current['weather_code'] !== (float)(int)$current['weather_code']
        ) {
            throw new WeatherApiException('Open-Meteo returned invalid current conditions.');
        }
        foreach (array_diff($requiredFields, ['time', 'weather_code']) as $field) {
            $value = $current[$field];
            if (
                $value !== null
                && ((!is_int($value) && !is_float($value)) || !is_finite((float)$value))
            ) {
                throw new WeatherApiException('Open-Meteo returned an invalid current value for: ' . $field);
            }
            if (
                $value !== null
                && (
                    (in_array($field, ['precipitation', 'wind_speed_10m', 'wind_gusts_10m'], true) && $value < 0)
                    || ($field === 'relative_humidity_2m' && ($value < 0 || $value > 100))
                    || ($field === 'wind_direction_10m' && ($value < 0 || $value > 360))
                )
            ) {
                throw new WeatherApiException('Open-Meteo returned an out-of-range current value for: ' . $field);
            }
        }

        $weather = $this->getWeatherDescription((int)$current['weather_code']);
        $weather['description'] = LocalizationUtility::translate(
            'weatherCode.' . (int)$current['weather_code'],
            'openweatherapi'
        ) ?: $weather['description'];

        return [
            'time' => $current['time'],
            'temperature' => $this->formatValue($current['temperature_2m']),
            'temperature_unit' => $this->getUnit($units, 'temperature_2m'),
            'apparent_temperature' => $this->formatValue($current['apparent_temperature']),
            'apparent_temperature_rounded' => $this->formatRoundedValue($current['apparent_temperature']),
            'precipitation' => $this->formatValue($current['precipitation']),
            'precipitation_unit' => $this->getUnit($units, 'precipitation'),
            'weather_code' => (int)$current['weather_code'],
            'weather_icon' => $weather['icon'],
            'weather_description' => $weather['description'],
            'wind_speed' => $this->formatValue($current['wind_speed_10m']),
            'wind_speed_unit' => $this->getUnit($units, 'wind_speed_10m'),
            'wind_direction' => $this->formatValue($current['wind_direction_10m']),
            'wind_gusts' => $this->formatValue($current['wind_gusts_10m']),
            'humidity' => $this->formatValue($current['relative_humidity_2m']),
        ];
    }

    private function getWeekdayLabel(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false) {
            throw new WeatherApiException('Open-Meteo returned an invalid forecast date.');
        }

        return LocalizationUtility::translate('weekday.short.' . $parsed->format('N'), 'openweatherapi')
            ?: $parsed->format('D');
    }

    private function getWeekdayLongLabel(string $date): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false) {
            throw new WeatherApiException('Open-Meteo returned an invalid forecast date.');
        }

        return LocalizationUtility::translate('weekday.long.' . $parsed->format('N'), 'openweatherapi')
            ?: $parsed->format('l');
    }

    public static function isValidTimezone(string $timezone): bool
    {
        return $timezone === 'auto'
            || $timezone === 'GMT'
            || in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true);
    }

    /**
     * @param array<string, mixed> $units
     */
    private function getUnit(array $units, string $field): string
    {
        if (!isset($units[$field]) || !is_string($units[$field]) || trim($units[$field]) === '') {
            throw new WeatherApiException('Open-Meteo response is missing unit for daily field: ' . $field);
        }

        return trim($units[$field]);
    }

    /**
     * @return array{icon: string, description: string}
     */
    private function getWeatherDescription(int $weatherCode): array
    {
        return match ($weatherCode) {
            0 => ['icon' => 'clear-day', 'description' => 'Clear sky'],
            1 => ['icon' => 'mostly-clear-day', 'description' => 'Mainly clear'],
            2 => ['icon' => 'partly-cloudy-day', 'description' => 'Partly cloudy'],
            3 => ['icon' => 'overcast', 'description' => 'Overcast'],
            45 => ['icon' => 'fog', 'description' => 'Fog'],
            48 => ['icon' => 'fog', 'description' => 'Depositing rime fog'],
            51 => ['icon' => 'partly-cloudy-day-drizzle', 'description' => 'Light drizzle'],
            53 => ['icon' => 'drizzle', 'description' => 'Moderate drizzle'],
            55 => ['icon' => 'overcast-drizzle', 'description' => 'Dense drizzle'],
            56 => ['icon' => 'sleet', 'description' => 'Light freezing drizzle'],
            57 => ['icon' => 'extreme-sleet', 'description' => 'Dense freezing drizzle'],
            61 => ['icon' => 'partly-cloudy-day-rain', 'description' => 'Slight rain'],
            63 => ['icon' => 'rain', 'description' => 'Moderate rain'],
            65 => ['icon' => 'extreme-rain', 'description' => 'Heavy rain'],
            66 => ['icon' => 'sleet', 'description' => 'Light freezing rain'],
            67 => ['icon' => 'extreme-sleet', 'description' => 'Heavy freezing rain'],
            71 => ['icon' => 'partly-cloudy-day-snow', 'description' => 'Slight snowfall'],
            73 => ['icon' => 'snow', 'description' => 'Moderate snowfall'],
            75 => ['icon' => 'extreme-snow', 'description' => 'Heavy snowfall'],
            77 => ['icon' => 'snowflake', 'description' => 'Snow grains'],
            80 => ['icon' => 'partly-cloudy-day-rain', 'description' => 'Slight rain showers'],
            81 => ['icon' => 'overcast-day-rain', 'description' => 'Moderate rain showers'],
            82 => ['icon' => 'extreme-rain', 'description' => 'Violent rain showers'],
            85 => ['icon' => 'partly-cloudy-day-snow', 'description' => 'Slight snow showers'],
            86 => ['icon' => 'extreme-snow', 'description' => 'Heavy snow showers'],
            95 => ['icon' => 'thunderstorms', 'description' => 'Thunderstorm'],
            96 => ['icon' => 'thunderstorms-hail', 'description' => 'Thunderstorm with slight hail'],
            97 => ['icon' => 'thunderstorms-extreme', 'description' => 'Heavy thunderstorm'],
            99 => ['icon' => 'extreme-thunderstorms-hail', 'description' => 'Thunderstorm with heavy hail'],
            default => throw new WeatherApiException('Open-Meteo returned an unknown weather code.'),
        };
    }

    private function formatValue(mixed $value): int|float|string
    {
        return is_int($value) || is_float($value) ? $value : '-';
    }

    private function formatRoundedValue(mixed $value): int|string
    {
        return is_int($value) || is_float($value) ? (int)round($value) : '-';
    }

    private function formatDirection(mixed $value): string
    {
        return is_numeric($value) ? (string)round((float)$value) . '°' : '-';
    }

    private function formatCompassDirection(mixed $value): string
    {
        if (!is_numeric($value)) {
            return '-';
        }

        $directions = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
        $index = (int)floor(((float)$value + 22.5) / 45) % count($directions);
        $direction = $directions[$index];

        return LocalizationUtility::translate('windDirection.' . $direction, 'openweatherapi') ?: $direction;
    }

    private function formatTime(mixed $value): string
    {
        return is_string($value) && preg_match('/T(\d{2}:\d{2})/', $value, $matches) === 1
            ? $matches[1]
            : '-';
    }

    /**
     * @param array<int, mixed> $times
     * @param array<int, mixed> $humidityValues
     * @return array<string, int>
     */
    private function getDailyHumidity(array $times, array $humidityValues): array
    {
        $totals = [];
        $counts = [];
        foreach ($times as $index => $time) {
            if (
                !is_string($time)
                || !$this->isValidDateTime($time)
                || !array_key_exists($index, $humidityValues)
            ) {
                throw new WeatherApiException('Open-Meteo returned invalid hourly humidity data.');
            }
            $humidity = $humidityValues[$index];
            if ($humidity === null) {
                continue;
            }
            if (
                (!is_int($humidity) && !is_float($humidity))
                || !is_finite((float)$humidity)
                || $humidity < 0
                || $humidity > 100
            ) {
                throw new WeatherApiException('Open-Meteo returned invalid hourly humidity data.');
            }
            $date = substr($time, 0, 10);
            $totals[$date] = ($totals[$date] ?? 0) + (float)$humidity;
            $counts[$date] = ($counts[$date] ?? 0) + 1;
        }

        $averages = [];
        foreach ($totals as $date => $total) {
            $averages[$date] = (int)round($total / $counts[$date]);
        }

        return $averages;
    }

    /**
     * @param array<int, mixed> $times
     * @param array<int, mixed> $temperatures
     * @param array<int, mixed> $precipitation
     * @param array<int, mixed> $windSpeeds
     * @param array<int, mixed> $windDirections
     * @param array<int, mixed> $weatherCodes
     * @param array<int, mixed> $precipitationProbabilities
     * @return array{
     *     temperatureCurves: array<string, string>,
     *     precipitationCurves: array<string, string>,
     *     windCurves: array<string, string>,
     *     temperatureAverages: array<string, int|string>,
     *     wind: array<string, list<array{
     *         time: string,
     *         x: int,
     *         x_percent: float,
     *         x_label_offset: int,
     *         show_time_label: bool,
     *         show_weather_icon: bool,
     *         weather_icon: string,
     *         weather_description: string,
     *         show_temperature_label: bool,
     *         show_precipitation_label: bool,
     *         show_precipitation_probability_label: bool,
     *         show_speed_label: bool,
     *         temperature: int|string,
     *         temperature_y: int|null,
     *         temperature_label_top: float|null,
     *         precipitation: int|float|string,
     *         precipitation_y: int|null,
     *         precipitation_label_top: float|null,
     *         precipitation_probability: int|string,
     *         speed: int|string,
     *         speed_y: int|null,
     *         speed_label_top: float|null,
     *         direction: int|float|string,
     *         direction_compass: string,
     *         direction_degrees: string
     *     }>>
     * }
     */
    private function getDailyHourlyDetails(
        array $times,
        array $temperatures,
        array $precipitation,
        array $windSpeeds,
        array $windDirections,
        array $weatherCodes,
        array $precipitationProbabilities
    ): array {
        $dailyValues = [];
        $maximumPrecipitation = 0.0;
        $maximumWindSpeed = 0.0;
        $allTemperatures = [];
        foreach ($times as $index => $time) {
            if (
                !is_string($time)
                || !$this->isValidDateTime($time)
                || !array_key_exists($index, $temperatures)
                || !array_key_exists($index, $precipitation)
                || !array_key_exists($index, $windSpeeds)
                || !array_key_exists($index, $windDirections)
                || !array_key_exists($index, $weatherCodes)
                || !array_key_exists($index, $precipitationProbabilities)
            ) {
                throw new WeatherApiException('Open-Meteo returned invalid hourly forecast data.');
            }
            $values = [
                'temperature' => $temperatures[$index],
                'precipitation' => $precipitation[$index],
                'precipitationProbability' => $precipitationProbabilities[$index],
                'windSpeed' => $windSpeeds[$index],
                'windDirection' => $windDirections[$index],
                'weatherCode' => $weatherCodes[$index],
            ];
            foreach ($values as $field => $value) {
                if (
                    $value !== null
                    && ((!is_int($value) && !is_float($value)) || !is_finite((float)$value))
                ) {
                    throw new WeatherApiException('Open-Meteo returned invalid hourly value for: ' . $field);
                }
            }
            if (
                $values['weatherCode'] === null
                || (float)$values['weatherCode'] !== (float)(int)$values['weatherCode']
            ) {
                throw new WeatherApiException('Open-Meteo returned an invalid hourly weather code.');
            }
            if (
                ($values['precipitation'] !== null && $values['precipitation'] < 0)
                || ($values['precipitationProbability'] !== null && ($values['precipitationProbability'] < 0 || $values['precipitationProbability'] > 100))
                || ($values['windSpeed'] !== null && $values['windSpeed'] < 0)
                || ($values['windDirection'] !== null && ($values['windDirection'] < 0 || $values['windDirection'] > 360))
            ) {
                throw new WeatherApiException('Open-Meteo returned an out-of-range hourly forecast value.');
            }
            $values['weatherCode'] = (int)$values['weatherCode'];
            if ($values['precipitation'] !== null) {
                $maximumPrecipitation = max($maximumPrecipitation, (float)$values['precipitation']);
            }
            if ($values['windSpeed'] !== null) {
                $maximumWindSpeed = max($maximumWindSpeed, (float)$values['windSpeed']);
            }
            if ($values['temperature'] !== null) {
                $allTemperatures[] = (float)$values['temperature'];
            }
            $date = substr($time, 0, 10);
            $dailyValues[$date][] = [
                'hour' => (int)substr($time, 11, 2),
                'temperature' => $values['temperature'],
                'precipitation' => $values['precipitation'],
                'precipitationProbability' => $values['precipitationProbability'],
                'windSpeed' => $values['windSpeed'],
                'windDirection' => $values['windDirection'],
                'weatherCode' => $values['weatherCode'],
            ];
        }

        $temperatureCurves = [];
        $precipitationCurves = [];
        $windCurves = [];
        $temperatureAverages = [];
        $wind = [];
        $minimumTemperature = $allTemperatures === [] ? 0.0 : min($allTemperatures);
        $temperatureRange = $allTemperatures === [] ? 0.0 : max($allTemperatures) - $minimumTemperature;
        foreach ($dailyValues as $date => $values) {
            $temperaturePoints = [];
            $precipitationPoints = [];
            $windPoints = [];
            $hourlyWind = [];
            $dailyTemperatureTotal = 0.0;
            $dailyTemperatureCount = 0;
            foreach ($values as $value) {
                $x = (int)round($value['hour'] / 23 * 240);
                $showTimeLabel = $value['hour'] >= 2 && ($value['hour'] - 2) % 3 === 0;
                $weather = $this->getWeatherDescription($value['weatherCode']);
                $weatherDescription = LocalizationUtility::translate(
                    'weatherCode.' . $value['weatherCode'],
                    'openweatherapi'
                ) ?: $weather['description'];
                if ($value['temperature'] !== null) {
                    $dailyTemperatureTotal += (float)$value['temperature'];
                    $dailyTemperatureCount++;
                }
                $temperatureY = $value['temperature'] === null
                    ? null
                    : ($temperatureRange === 0.0
                        ? 34
                        : (int)round(58 - (($value['temperature'] - $minimumTemperature) / $temperatureRange * 40)));
                if ($temperatureY !== null) {
                    $temperaturePoints[] = $x . ',' . $temperatureY;
                }
                $precipitationY = $value['precipitation'] === null
                    ? null
                    : ($maximumPrecipitation === 0.0
                        ? 58
                        : (int)round(58 - ($value['precipitation'] / $maximumPrecipitation * 40)));
                if ($precipitationY !== null) {
                    $precipitationPoints[] = $x . ',' . $precipitationY;
                }
                $windSpeedY = $value['windSpeed'] === null
                    ? null
                    : ($maximumWindSpeed === 0.0
                        ? 58
                        : (int)round(58 - ($value['windSpeed'] / $maximumWindSpeed * 40)));
                if ($windSpeedY !== null) {
                    $windPoints[] = $x . ',' . $windSpeedY;
                }
                $hourlyWind[] = [
                    'time' => sprintf('%02d:00', $value['hour']),
                    'x' => $x,
                    'x_percent' => (float)round($x / 240 * 100, 2),
                    'x_label_offset' => $value['hour'] === 23 ? -100 : -50,
                    'show_time_label' => $showTimeLabel,
                    'show_weather_icon' => $showTimeLabel,
                    'weather_icon' => $weather['icon'],
                    'weather_description' => $weatherDescription,
                    'show_temperature_label' => $showTimeLabel && $value['temperature'] !== null,
                    'show_precipitation_label' => $showTimeLabel && $value['precipitation'] !== null,
                    'show_precipitation_probability_label' => $showTimeLabel && $value['precipitationProbability'] !== null,
                    'show_speed_label' => $showTimeLabel && $value['windSpeed'] !== null,
                    'temperature' => $this->formatRoundedValue($value['temperature']),
                    'temperature_y' => $temperatureY,
                    'temperature_label_top' => $temperatureY === null ? null : (float)round($temperatureY / 64 * 100, 2),
                    'precipitation' => $this->formatValue($value['precipitation']),
                    'precipitation_y' => $precipitationY,
                    'precipitation_label_top' => $precipitationY === null ? null : (float)round($precipitationY / 64 * 100, 2),
                    'precipitation_probability' => $this->formatRoundedValue($value['precipitationProbability']),
                    'speed' => $this->formatRoundedValue($value['windSpeed']),
                    'speed_y' => $windSpeedY,
                    'speed_label_top' => $windSpeedY === null ? null : (float)round($windSpeedY / 64 * 100, 2),
                    'direction' => $this->formatValue($value['windDirection']),
                    'direction_compass' => $this->formatCompassDirection($value['windDirection']),
                    'direction_degrees' => $this->formatDirection($value['windDirection']),
                ];
            }
            $temperatureCurves[$date] = implode(' ', $temperaturePoints);
            $precipitationCurves[$date] = implode(' ', $precipitationPoints);
            $windCurves[$date] = implode(' ', $windPoints);
            $temperatureAverages[$date] = $dailyTemperatureCount === 0
                ? '-'
                : $this->formatRoundedValue($dailyTemperatureTotal / $dailyTemperatureCount);
            $wind[$date] = $hourlyWind;
        }

        return [
            'temperatureCurves' => $temperatureCurves,
            'precipitationCurves' => $precipitationCurves,
            'windCurves' => $windCurves,
            'temperatureAverages' => $temperatureAverages,
            'wind' => $wind,
        ];
    }

    private function isValidDate(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function isValidDateTime(string $dateTime): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $dateTime);

        return $parsed !== false && $parsed->format('Y-m-d\TH:i') === $dateTime;
    }
}
