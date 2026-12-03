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
 * \file    orboni/class/orbonicheckout.class.php
 * \ingroup orboni
 * \brief   The customer's side: the button opens Orboni's page, and Orboni's page sends the customer back.
 *
 * The button on Dolibarr's online payment page (public/payment/newpayment.php) goes to this module's
 * public/pay.php with the same document and key as that page: the payment page is made, or the open one
 * reused, only when the customer clicks, from the invoice or order as it is then.
 */

require_once __DIR__.'/orbonipayments.class.php';

/**
 * No payment page for the customer now: `$kind` says why.
 */
class OrboniRefused extends Exception
{
	/** @var string */
	public $kind;

	/**
	 * @param string         $kind     Kind of page
	 * @param Throwable|null $previous Why
	 */
	public function __construct($kind, $previous = null)
	{
		parent::__construct($kind, 0, $previous);
		$this->kind = (string) $kind;
	}
}

/**
 * The pay link, the way back from Orboni's page, and the pages the customer sees.
 */
class OrboniCheckout
{
	/** A page with less time left than this is not sent again: the customer could not finish on it. */
	const REUSE_MIN_SECONDS = 300;

	const DESCRIPTION_MAX = 250;
	const DETAILS_MAX = 500;

	/** The documents Dolibarr's online payment page names (`source`) that Orboni takes. */
	const SOURCES = array('invoice' => 'facture', 'order' => 'commande');

	/** @var DoliDB */
	public $db;

	/** @var OrboniPayments */
	public $payments;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->payments = new OrboniPayments($db);
	}

	/**
	 * Set up: a secret key, and Dolibarr's online payment key that makes each document's link its own.
	 *
	 * @return bool
	 */
	public static function configured()
	{
		return OrboniPayments::secretKey() !== '' && self::uniqueKeys();
	}

	/**
	 * Dolibarr signs each document's payment link with its own key: always from Dolibarr 24 on, and with
	 * PAYMENT_SECURITY_TOKEN_UNIQUE before it. Without it the same key opens every invoice's page, and
	 * this module offers no button.
	 *
	 * @return bool
	 */
	public static function uniqueKeys()
	{
		if (getDolGlobalString('PAYMENT_SECURITY_TOKEN') === '') {
			return false;
		}

		return self::dolibarrAtLeast(24) || getDolGlobalInt('PAYMENT_SECURITY_TOKEN_UNIQUE') > 0;
	}

	/**
	 * @param int $major Major version
	 * @return bool
	 */
	public static function dolibarrAtLeast($major)
	{
		return (int) DOL_VERSION >= (int) $major;
	}

	/**
	 * The key of Dolibarr's link for this document is its own: the hash of the site's payment token, the
	 * source and the reference, as Dolibarr's online payment page checks it.
	 *
	 * @param string $source    invoice or order
	 * @param string $ref       Reference
	 * @param string $securekey Key in the link
	 * @return bool
	 */
	public static function keyOk($source, $ref, $securekey)
	{
		if (!self::uniqueKeys() || !isset(self::SOURCES[$source]) || !is_string($ref) || $ref === '' || !is_string($securekey) || $securekey === '') {
			return false;
		}

		return (bool) dol_verifyHash(getDolGlobalString('PAYMENT_SECURITY_TOKEN').$source.$ref, $securekey, '2');
	}

	/**
	 * This module's pay link for a document, with its key.
	 *
	 * @param string $source invoice or order
	 * @param string $ref    Reference
	 * @return string
	 */
	public static function payLink($source, $ref)
	{
		global $conf;

		$query = array(
			'source' => $source,
			'ref' => $ref,
			'securekey' => dol_hash(getDolGlobalString('PAYMENT_SECURITY_TOKEN').$source.$ref, '2'),
		);
		if ((int) $conf->entity > 1) {
			$query['e'] = (int) $conf->entity;
		}

		return OrboniPayments::publicBase().'pay.php?'.http_build_query($query, '', '&');
	}

	/**
	 * Where Orboni's page sends the customer: back to this site, to this row, with its token.
	 * `{CHECKOUT_SESSION_ID}` as it is: Orboni puts the session's id in its place.
	 *
	 * @param array<string,mixed> $row    Row
	 * @param string              $action return or cancel
	 * @param string              $sid    A session id instead of the placeholder
	 * @return string
	 */
	public static function backLink(array $row, $action, $sid = '{CHECKOUT_SESSION_ID}')
	{
		$base = (string) $row['base_url'] !== '' ? (string) $row['base_url'] : OrboniPayments::publicBase();
		$query = array('o' => (int) $row['rowid'], 'k' => (string) $row['token'], 'action' => $action);
		if ((int) $row['entity'] > 1) {
			$query['e'] = (int) $row['entity'];
		}

		return $base.'return.php?'.http_build_query($query, '', '&').'&session='.($sid === '{CHECKOUT_SESSION_ID}' ? $sid : rawurlencode($sid));
	}

	/**
	 * The document's row, when the link's token is its own.
	 *
	 * @param mixed $rowid Row id
	 * @param mixed $token Token
	 * @return array<string,mixed>|null
	 */
	public function tokenOk($rowid, $token)
	{
		global $conf;

		if (!is_string($token) || !preg_match('/^[0-9a-f]{32}$/', $token) || (int) $rowid <= 0) {
			return null;
		}
		$row = $this->payments->record((int) $rowid);
		if (!$row || (int) $row['entity'] !== (int) $conf->entity || !hash_equals((string) $row['token'], $token)) {
			return null;
		}

		return $row;
	}

	/**
	 * A customer can open a payment page for it: waiting for its money, and not an order billed already
	 * (its invoice is paid, as on Dolibarr's own page).
	 *
	 * @param CommonObject|null $doc Document
	 * @return bool
	 */
	public function payable($doc)
	{
		return $doc && $this->payments->waiting($doc) && !($doc->element === 'commande' && !empty($doc->billed));
	}

	// The pay link
	// ------------

	/**
	 * Where the pay link goes: array("redirect", Orboni's page), array("paid", "") or a refusal's kind.
	 *
	 * @param Facture|Commande $doc Document
	 * @return array{0:string,1:string}
	 */
	public function paymentPage($doc)
	{
		global $conf;

		if ($this->payments->paidAlready($doc)) {
			return array('paid', '');
		}
		if (!$this->payable($doc)) {
			return array('closed', '');
		}
		$currency = strtoupper((string) $conf->currency);
		if (!OrboniMoney::supports($currency)) {
			return array('currency', '');
		}
		$amount = OrboniPayments::dueMinor($doc, $currency);
		if ($amount <= 0) {
			return array('amount', '');
		}
		if ($currency === 'USD' && $amount < OrboniMoney::MIN_CENTS) {
			return array('minimum_usd', '');
		}
		if (!OrboniPayments::secretKey()) {
			OrboniPayments::logError('No secret key in the Orboni settings: a customer could not pay.');

			return array('unavailable', '');
		}

		$client = OrboniPayments::client();
		$row = $this->payments->ensureRow($doc);
		$rowid = $row['rowid'];

		// Opened again while a payment is on its way on the page open before, or paid there meanwhile:
		// the document follows that, never a second page. A page that cannot be read now may be one of
		// those: none is made then.
		$current = null;
		if ($row['session_id'] !== '') {
			try {
				$current = $client->getSession($row['session_id']);
			} catch (OrboniApiError $e) {
				if (!$e->notFound()) {
					OrboniPayments::logError($this->payments->label($row).': could not read session '.$row['session_id'].', so no new one is made: '.$e->describe());

					return array('unavailable', '');
				}
			}
		}
		$partPaid = $this->partPaidWaiting($row, $doc, $current);
		if ($partPaid === null) {
			return array('unavailable', '');
		}
		if ($partPaid) {
			// Part of it arrived before a page closed, and nothing was recorded since: the merchant settles that first.
			return array('part_paid', '');
		}
		if ($current && OrboniPayments::stateOf($current) === 'complete:paid') {
			// The money arrived on it: recorded now if it is not yet, and never a page to pay it again. Paid
			// and not recorded (an amount that did not match, the payment deleted by hand, the invoice
			// reopened, left to the merchant): the customer is sent to the merchant.
			list($status) = $this->payments->sync($rowid, (string) $current['id']);
			if ($this->payments->paidAlready($this->payments->document($row))) {
				return array('paid', '');
			}
			if (in_array($status, array('busy', 'unavailable', 'failed'), true) || OrboniPayments::unfinished($this->payments->record($rowid))) {
				return array('received', '');
			}

			return array('arrived', '');
		}
		if ($current && OrboniPayments::moneyMovingState(OrboniPayments::stateOf($current))) {
			if ($current['status'] === 'open' && $current['payment_status'] === 'partially_paid' && !empty($current['url'])) {
				// The rest is paid on the same page.
				return array('redirect', (string) $current['url']);
			}
			$this->payments->sync($rowid, (string) $current['id']);
			if ($this->payments->paidAlready($this->payments->document($row))) {
				return array('paid', '');
			}

			return array('moving', '');
		}

		// Money on its way, held, or being recorded on an older page: read again, and no new page while so.
		$older = array();
		foreach ($row['states'] as $sid => $state) {
			if ((string) $sid !== $row['session_id'] && OrboniPayments::onItsWayState($state)) {
				$older[] = (string) $sid;
			}
		}
		if (OrboniPayments::unfinished($row)) {
			$step = OrboniPayments::stepOf($row);
			$older[] = $step[1];
		}
		foreach (array_unique($older) as $sid) {
			list($status, $session) = $this->payments->sync($rowid, $sid);
			if ($this->payments->paidAlready($this->payments->document($row))) {
				return array('paid', '');
			}
			if (in_array($status, array('busy', 'unavailable', 'failed'), true)
				|| ($status === 'applied' && OrboniPayments::onItsWayState(OrboniPayments::stateOf($session)))) {
				return array('moving', '');
			}
			if (OrboniPayments::unfinished($this->payments->record($rowid))) {
				return array('moving', '');
			}
		}

		try {
			$this->payments->fresh();
			if (!$this->payments->lock($rowid)) {
				$this->payments->rollbackAll();

				return array('closed', '');
			}
		} catch (OrboniBusy $e) {
			$this->payments->rollbackAll();

			return array('busy', '');
		}
		try {
			$url = $this->sessionUrl($rowid, $client, $current, $row);
			$this->payments->commitAll();

			return array('redirect', $url);
		} catch (OrboniRefused $r) {
			$this->payments->rollbackAll();

			return array($r->kind, '');
		} catch (Throwable $e) {
			$this->payments->rollbackAll();
			OrboniPayments::logError($this->payments->label($row).': the payment page could not be made: '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().')');

			return array('unavailable', '');
		}
	}

	/**
	 * A page closed part paid that asks what the document asks now: the merchant recorded nothing since (not
	 * the part that arrived), so the customer settles that with the merchant before paying again. Once what
	 * is left changes — the part recorded by hand — a page asks for the rest. Null when such a page cannot
	 * be read now.
	 *
	 * @param array<string,mixed>      $row     Row
	 * @param CommonObject             $doc     Document
	 * @param array<string,mixed>|null $current The row's newest page, read
	 * @return bool|null
	 */
	private function partPaidWaiting(array $row, $doc, $current)
	{
		global $conf;

		$sids = OrboniPayments::partPaidPages($row);
		if ($current && OrboniPayments::stateOf($current) === 'expired:partially_paid' && !in_array((string) $current['id'], $sids, true)) {
			$sids[] = (string) $current['id'];
		}
		if (!$sids) {
			return false;
		}
		$currency = strtoupper((string) $conf->currency);
		$due = OrboniPayments::dueMinor($doc, $currency);
		foreach ($sids as $sid) {
			if ($current && (string) $current['id'] === $sid) {
				$session = $current;
			} else {
				try {
					$session = OrboniPayments::client()->getSession($sid);
				} catch (OrboniApiError $e) {
					if ($e->notFound()) {
						continue;
					}
					OrboniPayments::logError($this->payments->label($row).': could not read session '.$sid.', closed part paid, so no new one is made: '.$e->describe());

					return null;
				}
			}
			if (self::askedNow($session, $due, $currency)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The page asked what the document asks now.
	 *
	 * @param array<string,mixed> $session  Session
	 * @param int                 $due      Smallest units
	 * @param string              $currency Currency
	 * @return bool
	 */
	private static function askedNow(array $session, $due, $currency)
	{
		return (int) (isset($session['amount_total']) ? $session['amount_total'] : -1) === (int) $due
			&& strtoupper(isset($session['currency']) ? (string) $session['currency'] : '') === $currency;
	}

	/**
	 * The open page, sent again: time left, the same amount, and it sends the customer back here.
	 *
	 * @param array<string,mixed>|null $session  Session
	 * @param int                      $amount   Smallest units
	 * @param string                   $currency Currency
	 * @param array<string,mixed>      $row      Row
	 * @return bool
	 */
	public static function reusable($session, $amount, $currency, array $row)
	{
		return is_array($session)
			&& isset($session['status']) && $session['status'] === 'open'
			&& !empty($session['url'])
			&& (int) (isset($session['expires_at']) ? $session['expires_at'] : 0) > time() + self::REUSE_MIN_SECONDS
			&& (int) (isset($session['amount_total']) ? $session['amount_total'] : 0) === (int) $amount
			&& strtoupper(isset($session['currency']) ? (string) $session['currency'] : '') === $currency
			&& isset($session['success_url']) && $session['success_url'] === self::backLink($row, 'return');
	}

	/**
	 * The open page again while it has time left, else a new one. Under the document's lock.
	 *
	 * @param int                      $rowid   Row id
	 * @param OrboniApi                $client  Client
	 * @param array<string,mixed>|null $current The page read before the lock
	 * @param array<string,mixed>      $before  The row as it was read before the lock
	 * @return string
	 * @throws OrboniRefused
	 */
	private function sessionUrl($rowid, OrboniApi $client, $current, array $before)
	{
		global $conf, $langs;

		$row = $this->payments->record($rowid);
		// As it is now, under the lock: paid or cancelled, or a page closed part paid, since it was read.
		$doc = $this->payments->document($row);
		if (!$this->payable($doc)) {
			throw new OrboniRefused($this->payments->paidAlready($doc) ? 'paid' : 'closed');
		}
		if ($row['states'] !== $before['states']) {
			// A page closed part paid since it was read: asked again.
			$partPaid = $this->partPaidWaiting($row, $doc, null);
			if ($partPaid === null) {
				throw new OrboniRefused('unavailable');
			}
			if ($partPaid) {
				throw new OrboniRefused('part_paid');
			}
		}
		$currency = strtoupper((string) $conf->currency);
		$amount = OrboniPayments::dueMinor($doc, $currency);
		if ($amount <= 0) {
			throw new OrboniRefused('amount');
		}
		if ($currency === 'USD' && $amount < OrboniMoney::MIN_CENTS) {
			throw new OrboniRefused('minimum_usd');
		}
		if ($row['session_id'] !== '' && (!$current || (string) $current['id'] !== $row['session_id'])) {
			// Another click made a page meanwhile.
			try {
				$current = $client->getSession($row['session_id']);
			} catch (OrboniApiError $e) {
				if (!$e->notFound()) {
					throw new OrboniRefused('unavailable', $e);
				}
				$current = null;
			}
		}
		if (self::reusable($current, $amount, $currency, $row)) {
			return (string) $current['url'];
		}

		$body = $this->sessionBody($doc, $amount, $currency, $row);
		$attempt = $row['attempt'] + 1;
		$known = $row['sessions'];
		$session = null;
		$kind = $row['element'] === 'facture' ? 'invoice' : 'order';
		for ($try = 0; $try < 3; $try++) {
			$key = 'dolibarr-'.$row['site_key'].'-'.$kind.'-'.$row['fk_object'].'-'.$row['instance_key'].'-'.$amount.strtolower($currency).'-'.$attempt;
			try {
				$made = $client->createSession($body, $key);
			} catch (OrboniApiError $e) {
				// The key was used with another body (the customer's language changed): the next one.
				if ($e->type === 'idempotency_error' && $e->status == 400 && $try < 2) {
					$attempt++;
					continue;
				}
				throw new OrboniRefused($this->refusalOf($row, $e), $e);
			}
			if ($client->replayed) {
				// Orboni answered with the page this key made before, as it was then: read as it is now.
				$sid = isset($made['id']) ? (string) $made['id'] : '';
				if (preg_match(OrboniApi::SESSION_ID, $sid) && !in_array($sid, $known, true)) {
					$known[] = $sid;
				}
				try {
					$made = $client->getSession($sid);
				} catch (OrboniApiError $e) {
					if (!$e->notFound()) {
						throw new OrboniRefused('unavailable', $e);
					}
					$made = null;
				}
				if (!self::reusable($made, $amount, $currency, $row)) {
					$attempt++;
					continue;
				}
			}
			$session = $made;
			break;
		}

		$sid = is_array($session) && isset($session['id']) ? (string) $session['id'] : '';
		if (!preg_match(OrboniApi::SESSION_ID, $sid) || empty($session['url'])) {
			OrboniPayments::logError($this->payments->label($row).': Orboni\'s answer had no session.');
			throw new OrboniRefused('unavailable');
		}

		$new = !in_array($sid, $row['sessions'], true);
		if (!in_array($sid, $known, true)) {
			$known[] = $sid;
		}
		$this->payments->save($rowid, array(
			'sessions' => $known,
			'session_id' => $sid,
			'ref' => dol_trunc((string) $doc->ref, 120, 'right', 'UTF-8', 1),
			'amount' => (int) $amount,
			'currency' => strtolower($currency),
			'attempt' => (int) $attempt,
			'expires_at' => (int) (isset($session['expires_at']) ? $session['expires_at'] : 0),
		));
		$this->payments->schedule($rowid, (int) (isset($session['expires_at']) ? $session['expires_at'] : 0));
		if ($new) {
			try {
				$this->payments->note($this->payments->record($rowid), $langs->transnoentitiesnoconv('OrboniNotePageOpened', $sid, OrboniMoney::formatMinor($amount, $currency)));
			} catch (Throwable $e) {
				// The page is made: the customer pays it whatever the event says.
				OrboniPayments::logError($this->payments->label($row).': the event for session '.$sid.' could not be added: '.$e->getMessage());
			}
		}
		OrboniPayments::debug($this->payments->label($row).': session '.$sid.' made (attempt '.$attempt.').');

		return (string) $session['url'];
	}

	/**
	 * @param Facture|Commande    $doc      Document
	 * @param int                 $amount   Smallest units
	 * @param string              $currency Currency
	 * @param array<string,mixed> $row      Row
	 * @return array<string,mixed>
	 */
	public function sessionBody($doc, $amount, $currency, array $row)
	{
		global $langs, $mysoc;

		$what = $langs->transnoentitiesnoconv($doc->element === 'facture' ? 'OrboniInvoiceRef' : 'OrboniOrderRef', $doc->ref);
		$company = is_object($mysoc) && !empty($mysoc->name) ? $mysoc->name : '';
		$body = array(
			'amount' => (int) $amount,
			'currency' => strtolower($currency),
			'description' => self::fit($what, self::DESCRIPTION_MAX),
			'details' => self::fit($company !== '' ? $langs->transnoentitiesnoconv('OrboniDetailsFrom', $what, $company) : $what, self::DETAILS_MAX),
			'client_reference_id' => self::fit((string) $doc->ref, 200),
			'success_url' => self::backLink($row, 'return'),
			'cancel_url' => self::backLink($row, 'cancel'),
			'metadata' => array('dolibarr_object' => OrboniPayments::objectKey($row), 'dolibarr_site' => (string) $row['site_key']),
		);
		if (empty($doc->thirdparty) && method_exists($doc, 'fetch_thirdparty')) {
			$doc->fetch_thirdparty();
		}
		$email = !empty($doc->thirdparty->email) ? trim((string) $doc->thirdparty->email) : '';
		if ($email !== '' && strpos($email, ',') === false && strpos($email, ';') === false && isValidEmail($email) && strlen($email) <= 255) {
			$body['customer_email'] = $email;
		}
		$locale = is_object($langs) ? (string) $langs->defaultlang : '';
		if ($locale !== '' && strlen($locale) <= 35 && preg_match('/^[A-Za-z]{2,3}([-_][A-Za-z0-9]{2,8}){0,3}$/', $locale)) {
			$body['locale'] = $locale;
		}

		return $body;
	}

	/**
	 * One line, cut to `$limit` characters.
	 *
	 * @param string $text  Text
	 * @param int    $limit Characters
	 * @return string
	 */
	public static function fit($text, $limit)
	{
		$text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
		if (dol_strlen($text) <= $limit) {
			return $text;
		}

		return rtrim(dol_substr($text, 0, $limit - 1)).'…';
	}

	/**
	 * What to tell the customer when Orboni made no page.
	 *
	 * @param array<string,mixed> $row   Row
	 * @param OrboniApiError      $error Orboni's answer
	 * @return string
	 */
	private function refusalOf(array $row, OrboniApiError $error)
	{
		$message = strtolower($error->getMessage());
		if ($error->type === 'amount_too_small') {
			return 'minimum';
		}
		if ($error->param === 'amount' && $error->status < 500 && $error->status > 0) {
			return (strpos($message, 'at most') !== false || strpos($message, 'greater than') !== false) ? 'maximum' : 'minimum';
		}
		if ($error->param === 'currency' && $error->status < 500 && $error->status > 0 && $error->type !== 'rate_unavailable') {
			return 'currency';
		}
		// Anything else (the day's rate not known yet, `rate_unavailable`, included) passes: tried again.
		if ($error->type === 'authentication_error' || $error->status == 401) {
			OrboniPayments::logError('Orboni refused the secret key in the Orboni settings: customers cannot pay ('.$error->getMessage().').');
		} else {
			OrboniPayments::logError($this->payments->label($row).': Orboni did not make a payment page: '.$error->describe());
		}

		return 'unavailable';
	}

	// Back from Orboni's page
	// -----------------------

	/**
	 * The customer back from Orboni's page (`action` "return"), or from its back link ("cancel"): the page
	 * read back and applied, then where to send them.
	 *
	 * @param array<string,mixed> $row       Row
	 * @param string              $sessionId Session id in the address
	 * @param string              $action    return or cancel
	 * @return array{0:string,1:string}
	 */
	public function onReturn(array $row, $sessionId, $action)
	{
		$sid = in_array($sessionId, $row['sessions'], true) ? $sessionId : $row['session_id'];
		if ($sid === '') {
			return $this->route($row, null);
		}

		list($status, $session) = $this->payments->sync($row['rowid'], $sid);
		if ($action === 'cancel' && $status === 'applied' && $session
			&& isset($session['status']) && $session['status'] === 'open'
			&& isset($session['payment_status']) && $session['payment_status'] === 'unpaid') {
			// Left the page unpaid: it is closed, so nothing arrives on it later.
			try {
				OrboniPayments::client()->expireSession($sid);
			} catch (OrboniApiError $e) {
				OrboniPayments::debug($this->payments->label($row).': session '.$sid.' could not be closed: '.$e->describe());
			}
			list($status, $session) = $this->payments->sync($row['rowid'], $sid);
		}

		if ($status === 'busy' || ($status === 'failed' && $session === null)) {
			// Another request has it now: where the customer goes is read, the rest is its.
			try {
				$session = OrboniPayments::client()->getSession($sid);
			} catch (OrboniApiError $e) {
				$session = null;
			}
		}
		if (in_array($status, array('unavailable', 'none'), true) || $session === null) {
			if ($this->payments->paidAlready($this->payments->document($row))) {
				return array('paid', '');
			}

			return array('checking', '');
		}

		return $this->route($row, $session, $action);
	}

	/**
	 * @param array<string,mixed>      $row     Row
	 * @param array<string,mixed>|null $session Session
	 * @param string                   $action  return or cancel
	 * @return array{0:string,1:string}
	 */
	public function route(array $row, $session, $action = 'return')
	{
		$doc = $this->payments->document($row);
		if (!$doc) {
			return array('closed', '');
		}
		if ($this->payments->paidAlready($doc)) {
			return array('paid', '');
		}
		$payable = $this->payable($doc);
		if ($session === null) {
			return array($payable ? 'expired' : 'closed', '');
		}

		$status = isset($session['status']) ? (string) $session['status'] : '';
		$payment = isset($session['payment_status']) ? (string) $session['payment_status'] : '';
		if ($payment === 'paid') {
			$now = $this->payments->record($row['rowid']);
			$sid = isset($session['id']) ? (string) $session['id'] : '';
			if ($now && isset($now['states'][$sid]) && $now['states'][$sid] === 'complete:paid' && !OrboniPayments::unfinished($now)) {
				// Applied, and the document waits all the same: left to the merchant.
				return array('arrived', '');
			}

			return array('received', '');
		}
		if (in_array($payment, array('processing', 'held'), true)) {
			return array('moving', '');
		}
		if ($status === 'open') {
			if ($action === 'return' || $payment === 'partially_paid') {
				return array('redirect', isset($session['url']) ? (string) $session['url'] : '');
			}

			return array('expired', '');
		}
		if ($status === 'expired' && $payment === 'partially_paid') {
			global $conf;

			$currency = strtoupper((string) $conf->currency);
			if ($payable && !self::askedNow($session, OrboniPayments::dueMinor($doc, $currency), $currency)) {
				// The merchant recorded something since: the rest is paid on a new page.
				return array('expired', '');
			}

			return array('part_paid', '');
		}

		return array($payable ? 'expired' : 'closed', '');
	}
}
