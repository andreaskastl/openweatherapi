<?php
declare(strict_types = 1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace AndreasKastl\Openweatherapi\Controller;

use AndreasKastl\Openweatherapi\Service\WeatherApiException;
use AndreasKastl\Openweatherapi\Service\WeatherApiService;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use Psr\Http\Message\ResponseInterface;

/**
 * Weather controller to fetch and display Open-Meteo forecasts.
 */
class WeatherController extends ActionController
{
    /**
     * Show action
     *
     * @return ResponseInterface The rendered HTML response
     */
    public function showAction(): ResponseInterface
    {
        $settings = $this->settings ?? [];
        $settings += [
            'apiKey' => '',
            'template' => 'eightDay',
            'iconStyle' => 'flat',
            'temperatureUnit' => 'celsius',
            'windSpeedUnit' => 'kmh',
            'precipitationUnit' => 'mm',
            'timezone' => 'auto',
        ];
        if ($settings['template'] === 'dynamicEightDay') {
            $settings['template'] = 'eightDay';
        }
        $viewSettings = $settings;
        $displaySettings = [
            'showWeather',
            'showWeatherCode',
            'showTemperature',
            'showWindSpeed',
            'showWindDirection',
            'showPrecipitationProbability',
            'showPrecipitationAmount',
            'showWindGusts',
            'showApparentTemperature',
            'showUvIndex',
            'showSunshineDuration',
            'showHumidity',
            'showRainAmount',
            'showShowersAmount',
            'showSnowfallAmount',
            'showSunrise',
            'showSunset',
        ];
        $viewSettings['hasVisibleAttributes'] = false;
        $viewSettings['hasDetailAttributes'] = false;
        foreach ($displaySettings as $displaySetting) {
            if (!empty($settings[$displaySetting])) {
                $viewSettings['hasVisibleAttributes'] = true;
                if ($displaySetting !== 'showWeather') {
                    $viewSettings['hasDetailAttributes'] = true;
                }
            }
        }
        $viewSettings['showPrecipitationSummary'] = !empty($settings['showPrecipitationProbability'])
            || !empty($settings['showPrecipitationAmount']);
        $viewSettings['showHourlyChart'] = !empty($settings['showTemperature'])
            || !empty($settings['showPrecipitationAmount']);
        $viewSettings['showHourlyWind'] = !empty($settings['showWindSpeed'])
            || !empty($settings['showWindDirection']);
        $viewSettings['hasSummaryAttributes'] = !empty($settings['showTemperature'])
            || $viewSettings['showPrecipitationSummary']
            || !empty($settings['showHumidity'])
            || $viewSettings['showHourlyWind'];
        $viewSettings['showHourlyVisualization'] = $viewSettings['showHourlyChart']
            || $viewSettings['showHourlyWind'];
        $showTemperature = !empty($settings['showTemperature']);
        $showPrecipitation = !empty($settings['showPrecipitationAmount']);
        $viewSettings['temperatureChartActive'] = $showTemperature;
        $viewSettings['precipitationChartActive'] = !$showTemperature && $showPrecipitation;
        $viewSettings['windChartActive'] = !$showTemperature
            && !$showPrecipitation
            && $viewSettings['showHourlyWind'];
        unset($viewSettings['apiKey']);
        $this->view->assign('settings', $viewSettings);

        $apiMode = $settings['apiMode'] ?? 'free';
        $latitude = filter_var($settings['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $longitude = filter_var($settings['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        if (
            !in_array($apiMode, ['free', 'commercial'], true)
            || $latitude === false
            || $longitude === false
            || $latitude < -90
            || $latitude > 90
            || $longitude < -180
            || $longitude > 180
            || !in_array($settings['template'], ['threeDay', 'eightDay'], true)
            || !in_array($settings['iconStyle'], ['fill', 'flat', 'line', 'monochrome'], true)
            || !in_array($settings['temperatureUnit'], ['celsius', 'fahrenheit'], true)
            || !in_array($settings['windSpeedUnit'], ['kmh', 'ms', 'mph', 'kn'], true)
            || !in_array($settings['precipitationUnit'], ['mm', 'inch'], true)
            || !is_string($settings['timezone'])
            || !WeatherApiService::isValidTimezone($settings['timezone'])
        ) {
            $this->addFlashMessage(
                LocalizationUtility::translate('error.invalidConfiguration', 'openweatherapi')
            );
            return $this->htmlResponse();
        }

        $apiKey = '';
        if ($apiMode === 'commercial') {
            $apiKey = is_string($settings['apiKey']) ? trim($settings['apiKey']) : '';
            if ($apiKey === '') {
                $this->addFlashMessage(
                    LocalizationUtility::translate('error.missingApiKey', 'openweatherapi')
                );
                return $this->htmlResponse();
            }
        }

        try {
            $forecastData = GeneralUtility::makeInstance(WeatherApiService::class)->getForecast(
                (float)$latitude,
                (float)$longitude,
                $apiMode,
                $apiKey,
                (string)$settings['temperatureUnit'],
                (string)$settings['windSpeedUnit'],
                (string)$settings['precipitationUnit'],
                $settings['timezone'],
                $settings['template'] === 'eightDay'
            );
            $this->view->assign('api', [
                'forecast' => [
                    'date' => $forecastData['days'],
                    'short' => array_slice($forecastData['days'], 0, 3),
                    'current' => $forecastData['current'],
                    'widgetId' => $settings['template'] === 'eightDay'
                        ? 'openweather-' . bin2hex(random_bytes(6))
                        : '',
                ],
            ]);
        } catch (WeatherApiException) {
            $this->addFlashMessage(
                LocalizationUtility::translate('error.apiNotFetched', 'openweatherapi')
            );
        }

        return $this->htmlResponse();
    }
}