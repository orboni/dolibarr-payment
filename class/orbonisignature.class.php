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
 * \file    orboni/class/orbonisignature.class.php
 * \ingroup orboni
 * \brief   Orboni's webhook signature.
 */

/**
 * `Webhook-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<body>">`, the scheme Stripe uses. After a
 * secret is rolled Orboni signs with both for a while, so any `v1` may match.
 */
class OrboniSignature
{
	/** Seconds a signature stays good: an old event replayed later is refused. */
	const TOLERANCE = 300;

	/**
	 * @param string   $secret Signing secret (whsec_…)
	 * @param string   $body   Raw request body
	 * @param string   $header Webhook-Signature header
	 * @param int|null $now    Unix time, for tests
	 * @return bool
	 */
	public static function verify($secret, $body, $header, $now = null)
	{
		if (!is_string($secret) || $secret === '' || !is_string($header) || $header === '') {
			return false;
		}

		$timestamp = '';
		$candidates = array();
		foreach (explode(',', $header) as $pair) {
			$parts = explode('=', trim($pair, " \t"), 2);
			if (count($parts) !== 2) {
				continue;
			}
			if ($parts[0] === 't' && $timestamp === '') {
				$timestamp = $parts[1];
			} elseif ($parts[0] === 'v1') {
				$candidates[] = $parts[1];
			}
		}

		if (!preg_match('/^\d{1,12}$/', $timestamp)) {
			return false;
		}
		$now = $now === null ? time() : (int) $now;
		if ((int) $timestamp <= 0 || abs($now - (int) $timestamp) > self::TOLERANCE) {
			return false;
		}

		$expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
		foreach ($candidates as $candidate) {
			if (hash_equals($expected, $candidate)) {
				return true;
			}
		}

		return false;
	}
}
