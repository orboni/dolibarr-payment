<?php
/* Copyright (C) 2026 Orboni <support@orboni.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    orboni/class/orbonimoney.class.php
 * \ingroup orboni
 * \brief   The currencies Orboni takes a price in, and amounts in their smallest unit.
 */

/**
 * Amounts as Orboni takes them: in the currency's smallest unit (1250 for 12.50 EUR, 1500 for 1500 JPY).
 */
class OrboniMoney
{
	/**
	 * The currencies Orboni takes a price in, and the decimals of each one's smallest unit (ISO 4217):
	 * Orboni turns a price into dollars at the rate of the day, the ECB's or the market's.
	 *
	 * @var array<string,int>
	 */
	const CURRENCIES = array(
		'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
		'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
		'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
		'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
		'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
		'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
		'VND' => 0,
	);

	/** Orboni's least payment is worth $1: checked here for dollars, by Orboni in any other currency. */
	const MIN_CENTS = 100;

	/** The most one payment may be worth: $100,000. */
	const MAX_CENTS = 10000000;

	/**
	 * @param string|null $currency ISO code
	 * @return bool
	 */
	public static function supports($currency)
	{
		return isset(self::CURRENCIES[strtoupper((string) $currency)]);
	}

	/**
	 * @param string|null $currency ISO code
	 * @return int
	 */
	public static function decimals($currency)
	{
		$code = strtoupper((string) $currency);

		return isset(self::CURRENCIES[$code]) ? self::CURRENCIES[$code] : 2;
	}

	/**
	 * A price in the currency's smallest unit, rounded half up: 1250 for 12.50 EUR, 1500 for 1500 JPY.
	 * Read from its decimal digits, so 0.285 is never 28 for a float's sake.
	 *
	 * @param mixed       $amount   Amount as Dolibarr keeps it (float or string)
	 * @param string|null $currency ISO code
	 * @return int
	 */
	public static function minor($amount, $currency)
	{
		$places = self::decimals($currency);
		$text = is_string($amount) ? trim($amount) : sprintf('%.8F', (float) $amount);
		if (!preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $text, $m) || ($m[2] === '' && (!isset($m[3]) || $m[3] === ''))) {
			return 0;
		}
		$fraction = isset($m[3]) ? $m[3] : '';
		$digits = ltrim($m[2].substr(str_pad($fraction, $places, '0'), 0, $places), '0');
		$value = (int) ($digits === '' ? '0' : $digits);
		$next = substr($fraction, $places, 1);
		if ($next !== '' && $next !== false && (int) $next >= 5) {
			$value++;
		}

		return $m[1] === '-' ? -$value : $value;
	}

	/**
	 * "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen.
	 *
	 * @param int|string  $amount   Smallest units
	 * @param string|null $currency ISO code
	 * @return string
	 */
	public static function formatMinor($amount, $currency)
	{
		$places = self::decimals($currency);

		return number_format(((int) $amount) / pow(10, $places), $places, '.', '').' '.strtoupper((string) $currency);
	}

	/**
	 * One of a session's decimal amounts ("25.5", "1500") with its currency: "25.50 EUR", "1500 JPY".
	 *
	 * @param mixed       $amount   Decimal amount
	 * @param string|null $currency ISO code
	 * @return string
	 */
	public static function formatDecimal($amount, $currency)
	{
		return self::formatMinor(self::minor($amount === null || $amount === '' ? '0' : (string) $amount, $currency), $currency);
	}

	/**
	 * Smallest units back to a decimal string Dolibarr records ("12.50", "1500").
	 *
	 * @param int         $amount   Smallest units
	 * @param string|null $currency ISO code
	 * @return string
	 */
	public static function toDecimal($amount, $currency)
	{
		$places = self::decimals($currency);

		return number_format(((int) $amount) / pow(10, $places), $places, '.', '');
	}
}
