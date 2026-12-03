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
 * \file    orboni/class/orboniapi.class.php
 * \ingroup orboni
 * \brief   Orboni's API, as much of it as an invoice or an order needs.
 */

/**
 * Orboni said no, or could not be reached (status 0).
 */
class OrboniApiError extends Exception
{
	/** @var string Orboni's error type ("invalid_request_error", "rate_unavailable", …) */
	public $type;

	/** @var int HTTP status, 0 when Orboni was not reached */
	public $status;

	/** @var string The field Orboni names, if any */
	public $param;

	/**
	 * @param string $message Orboni's message
	 * @param string $type    Error type
	 * @param int    $status  HTTP status
	 * @param string $param   Field
	 */
	public function __construct($message, $type = 'api_error', $status = 0, $param = '')
	{
		parent::__construct($message);
		$this->type = (string) $type;
		$this->status = (int) $status;
		$this->param = (string) $param;
	}

	/**
	 * Orboni has no such session (another key's mode, a site moved): nothing can be paid on it.
	 *
	 * @return bool
	 */
	public function notFound()
	{
		return $this->status == 404 || $this->type === 'bad_session_id';
	}

	/**
	 * @return string
	 */
	public function describe()
	{
		return $this->type.': '.$this->getMessage();
	}
}

/**
 * Make a checkout session, read one back, close one. `Authorization: Bearer sk_…`, JSON both ways, over cURL.
 */
class OrboniApi
{
	const SESSION_ID = '/^cs_(live|test)_[A-Za-z0-9]+$/';
	const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';
	const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

	/** Seconds Orboni's own "updating, retry" answer may make a customer wait, once. */
	const MAX_RETRY_AFTER = 5;

	/** @var string */
	private $secret;

	/** @var string */
	private $base;

	/** @var bool The last answer was one Orboni had kept for its idempotency key: the session as it was then. */
	public $replayed = false;

	/**
	 * @param string $secret Secret key
	 * @param string $base   API address; Orboni's own when empty
	 */
	public function __construct($secret, $base = '')
	{
		$this->secret = (string) $secret;
		$this->base = rtrim($base !== '' ? $base : 'https://orboni.com', '/');
	}

	/**
	 * A new checkout session. The key makes a retry return the session the first try made.
	 *
	 * @param array<string,mixed> $body           Session fields
	 * @param string              $idempotencyKey Key
	 * @return array<string,mixed>
	 * @throws OrboniApiError
	 */
	public function createSession(array $body, $idempotencyKey)
	{
		return $this->request('POST', '/v1/checkout/sessions', $body, $idempotencyKey);
	}

	/**
	 * @param string $id Session id
	 * @return array<string,mixed>
	 * @throws OrboniApiError
	 */
	public function getSession($id)
	{
		self::checkId($id);

		return $this->request('GET', '/v1/checkout/sessions/'.$id);
	}

	/**
	 * Closes an open session's page, so nobody can pay it any more; Orboni answers with the session as it
	 * is then (paid meanwhile, it stays paid).
	 *
	 * @param string $id Session id
	 * @return array<string,mixed>
	 * @throws OrboniApiError
	 */
	public function expireSession($id)
	{
		self::checkId($id);

		return $this->request('POST', '/v1/checkout/sessions/'.$id.'/expire', array());
	}

	/**
	 * Raises when Orboni refuses the key (or cannot be reached).
	 *
	 * @return void
	 * @throws OrboniApiError
	 */
	public function checkKey()
	{
		$this->request('GET', '/v1/checkout/sessions?limit=1');
	}

	/**
	 * @param mixed $id Session id
	 * @return void
	 * @throws OrboniApiError
	 */
	private static function checkId($id)
	{
		if (!is_string($id) || !preg_match(self::SESSION_ID, $id)) {
			throw new OrboniApiError('Not an Orboni checkout session id.', 'bad_session_id');
		}
	}

	/**
	 * @param string                   $method         GET or POST
	 * @param string                   $path           Path on the API
	 * @param array<string,mixed>|null $body           JSON body
	 * @param string|null              $idempotencyKey Key
	 * @return array<string,mixed>
	 * @throws OrboniApiError
	 */
	private function request($method, $path, $body = null, $idempotencyKey = null)
	{
		$headers = array(
			'Authorization: Bearer '.$this->secret,
			'Accept: application/json',
			'User-Agent: orboni-dolibarr/'.self::version().'; Dolibarr/'.(defined('DOL_VERSION') ? DOL_VERSION : '?'),
		);
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		if ($idempotencyKey) {
			$headers[] = 'Idempotency-Key: '.$idempotencyKey;
		}
		// A GET, or a POST under an idempotency key, can be sent twice safely.
		$retryable = $method === 'GET' || (bool) $idempotencyKey;
		$payload = $body === null ? null : json_encode(empty($body) ? new stdClass() : $body);

		$answer = null;
		for ($try = 0; $try < 2; $try++) {
			$answer = $this->send($method, $this->base.$path, $headers, $payload);
			if ($answer['status'] === 0) {
				if ($retryable && $try === 0) {
					continue;
				}
				throw new OrboniApiError('Orboni could not be reached ('.$answer['error'].').', 'network_error', 0);
			}
			// Orboni's own deploy: a few seconds' "503, retry after".
			if ($answer['status'] === 503 && $retryable && $try === 0) {
				$wait = isset($answer['headers']['retry-after']) ? (int) $answer['headers']['retry-after'] : 1;
				sleep(min(max($wait, 1), self::MAX_RETRY_AFTER));
				continue;
			}
			break;
		}

		$this->replayed = isset($answer['headers']['idempotent-replayed']) && $answer['headers']['idempotent-replayed'] === 'true';
		$data = json_decode($answer['body'], true);
		if ($answer['status'] >= 200 && $answer['status'] < 300 && is_array($data)) {
			return $data;
		}

		$error = (is_array($data) && isset($data['error']) && is_array($data['error'])) ? $data['error'] : array();
		throw new OrboniApiError(
			!empty($error['message']) ? (string) $error['message'] : 'Orboni answered HTTP '.$answer['status'].'.',
			!empty($error['type']) ? (string) $error['type'] : 'http_'.$answer['status'],
			$answer['status'],
			!empty($error['param']) ? (string) $error['param'] : ''
		);
	}

	/**
	 * @param string      $method  GET or POST
	 * @param string      $url     Address
	 * @param string[]    $headers Header lines
	 * @param string|null $body    JSON
	 * @return array{status:int,headers:array<string,string>,body:string,error:string}
	 */
	private function send($method, $url, array $headers, $body)
	{
		$received = array();
		$curl = curl_init($url);
		curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
		curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
		curl_setopt($curl, CURLOPT_TIMEOUT, 20);
		curl_setopt($curl, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
		curl_setopt($curl, CURLOPT_HEADERFUNCTION, function ($handle, $line) use (&$received) {
			$pair = explode(':', $line, 2);
			if (count($pair) === 2) {
				$received[strtolower(trim($pair[0]))] = trim($pair[1]);
			}

			return strlen($line);
		});
		if ($body !== null) {
			curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
		}
		$text = curl_exec($curl);
		$error = curl_error($curl);
		$status = $text === false ? 0 : (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		unset($curl);

		return array('status' => $status, 'headers' => $received, 'body' => is_string($text) ? $text : '', 'error' => $error);
	}

	/**
	 * The module's version, from its descriptor.
	 *
	 * @return string
	 */
	public static function version()
	{
		return '1.0.0';
	}
}
