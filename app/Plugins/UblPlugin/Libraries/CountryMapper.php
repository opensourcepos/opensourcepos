<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Libraries;

/**
 * Maps free-text country names to ISO 3166-1 alpha-2 codes and derives the
 * default ISO 4217 currency code for a country. Ported from the PR's
 * country_helper so the plugin stays self-contained.
 */
class CountryMapper
{
    private const COUNTRY_MAP = [
        'Belgium' => 'BE',
        'France' => 'FR',
        'Germany' => 'DE',
        'Netherlands' => 'NL',
        'Nederland' => 'NL',
        'Luxembourg' => 'LU',
        'Italy' => 'IT',
        'Spain' => 'ES',
        'Portugal' => 'PT',
        'United Kingdom' => 'GB',
        'United States' => 'US',
        'USA' => 'US',
        'Ireland' => 'IE',
        'Greece' => 'GR',
        'Austria' => 'AT',
        'Finland' => 'FI',
        'Sweden' => 'SE',
        'Norway' => 'NO',
        'Denmark' => 'DK',
        'Switzerland' => 'CH',
        'Poland' => 'PL',
        'Czech Republic' => 'CZ',
        'Czechia' => 'CZ',
        'Hungary' => 'HU',
        'Romania' => 'RO',
        'Bulgaria' => 'BG',
        'Slovakia' => 'SK',
        'Slovenia' => 'SI',
        'Estonia' => 'EE',
        'Latvia' => 'LV',
        'Lithuania' => 'LT',
        'Croatia' => 'HR',
        'Serbia' => 'RS',
        'Montenegro' => 'ME',
        'Bosnia and Herzegovina' => 'BA',
        'North Macedonia' => 'MK',
        'Albania' => 'AL',
        'Kosovo' => 'XK',
        'Turkey' => 'TR',
        'Türkiye' => 'TR',
        'Russia' => 'RU',
        'Russian Federation' => 'RU',
        'Ukraine' => 'UA',
        'Belarus' => 'BY',
        'Moldova' => 'MD',
        'Georgia' => 'GE',
        'Armenia' => 'AM',
        'Azerbaijan' => 'AZ',
        'Kazakhstan' => 'KZ',
        'Uzbekistan' => 'UZ',
        'China' => 'CN',
        'Japan' => 'JP',
        'South Korea' => 'KR',
        'Korea' => 'KR',
        'India' => 'IN',
        'Australia' => 'AU',
        'New Zealand' => 'NZ',
        'Canada' => 'CA',
        'Mexico' => 'MX',
        'Brazil' => 'BR',
        'Argentina' => 'AR',
        'Chile' => 'CL',
        'Colombia' => 'CO',
        'Peru' => 'PE',
        'South Africa' => 'ZA',
        'Egypt' => 'EG',
        'Nigeria' => 'NG',
        'Kenya' => 'KE',
        'Morocco' => 'MA',
    ];

    private const CURRENCY_MAP = [
        'BE' => 'EUR',
        'FR' => 'EUR',
        'DE' => 'EUR',
        'NL' => 'EUR',
        'IT' => 'EUR',
        'ES' => 'EUR',
        'PT' => 'EUR',
        'IE' => 'EUR',
        'AT' => 'EUR',
        'LU' => 'EUR',
        'FI' => 'EUR',
        'GR' => 'EUR',
        'US' => 'USD',
        'GB' => 'GBP',
        'CH' => 'CHF',
        'JP' => 'JPY',
        'CN' => 'CNY',
        'CA' => 'CAD',
        'AU' => 'AUD',
        'NZ' => 'NZD',
        'IN' => 'INR',
        'BR' => 'BRL',
        'MX' => 'MXN',
        'ZA' => 'ZAR',
    ];

    /**
     * Resolve a country name (or already-ISO code) to an ISO 3166-1 alpha-2 code.
     */
    public static function getCode(string $countryName): string
    {
        $normalized = trim($countryName);

        if ($normalized === '') {
            return 'BE';
        }

        if (isset(self::COUNTRY_MAP[$normalized])) {
            return self::COUNTRY_MAP[$normalized];
        }

        $lower = strtolower($normalized);
        foreach (self::COUNTRY_MAP as $key => $code) {
            if (strtolower($key) === $lower) {
                return $code;
            }
        }

        foreach (self::COUNTRY_MAP as $key => $code) {
            if (stripos($key, $normalized) !== false || stripos($normalized, $key) !== false) {
                return $code;
            }
        }

        if (preg_match('/^[A-Z]{2}$/i', $normalized)) {
            return strtoupper($normalized);
        }

        return 'BE';
    }

    /**
     * Default ISO 4217 currency code for a country code.
     */
    public static function getCurrency(string $countryCode): string
    {
        return self::CURRENCY_MAP[strtoupper(trim($countryCode))] ?? 'EUR';
    }
}