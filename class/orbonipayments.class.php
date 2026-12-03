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
 * \file    orboni/class/orbonipayments.class.php
 * \ingroup orboni
 * \brief   An Orboni checkout session, read back, onto its invoice or order.
 *
 * The one place a document changes for a payment: the webhook, the customer's return, the page's back
 * link and the scheduled read-back all come here with the session as Orboni shows it now, so the
 * invoice or order follows the payment whatever arrives first, twice or out of order.
 *
 * - complete + paid: a payment recorded as Dolibarr's own online payment records one (a Paiement on the
 *   invoice with its bank line; for an order, its invoice made, validated and paid, and the order
 *   classified billed; for an order billed already, its open invoices paid);
 * - on its way, short of the amount, held for the merchant's review, expired unpaid or expired part
 *   paid: an event on the document, which still waits;
 * - money that paid it left the chain: the payment this module recorded is deleted and its invoice
 *   reopened, as Dolibarr lets a person do; where Dolibarr refuses (a reconciled bank line, a closed
 *   period), the merchant is told. Paid in full again: a new payment;
 * - cancelled, set back to draft or deleted: its pages that can still be paid are closed at Orboni.
 *
 * Each document paid through Orboni has one row in llx_orboni_payment: its token, its pages, the last
 * state applied to each, the step its payment reached and the webhook events taken. The step
 * ("paying cs_…", "paid cs_…", "reversing cs_…", "reversed cs_…", "manual cs_…") is committed before
 * Dolibarr's step runs, so a step that fails (rolled back whole) is finished by a later call, never
 * done twice.
 */

require_once __DIR__.'/orboniapi.class.php';
require_once __DIR__.'/orbonimoney.class.php';

/**
 * Another request has the document now.
 */
class OrboniBusy extends Exception
{
}

/**
 * Dolibarr has nothing this payment can be booked against: the merchant records it.
 */
class OrboniCannotRecord extends Exception
{
}

/**
 * Dolibarr refused to take back the payment a reversed payment made.
 */
class OrboniReversalBlocked extends Exception
{
	/** @var string The payment's reference */
	public $entry;

	/** @var string Why, in the merchant's words */
	public $reason;

	/**
	 * @param string $entry  Payment reference
	 * @param string $reason Why
	 */
	public function __construct($entry, $reason)
	{
		parent::__construct('Payment '.$entry.' could not be deleted: '.$reason);
		$this->entry = (string) $entry;
		$this->reason = (string) $reason;
	}
}

/**
 * The module's row for a document, the lock on it, and every change a payment makes.
 */
class OrboniPayments
{
	const TABLE = 'orboni_payment';

	const REVERSED_EVENT = 'checkout.session.payment_reversed';
	const EXTRA_EVENT = 'checkout.session.extra_received';

	/** The webhook events kept as taken, so a retry or a replay adds nothing twice. */
	const EVENTS_KEPT = 30;

	const PAYING = 'paying';
	const PAID = 'paid';
	const REVERSING = 'reversing';
	const REVERSED = 'reversed';
	/** The money arrived, but Dolibarr cannot record it by itself: the merchant was told. */
	const MANUAL = 'manual';

	/**
	 * Minutes after a page is made, then after it expires, that it is read back. Orboni completes a
	 * payment that arrives up to a day after its page expired (`late_watch_hours`, 24).
	 */
	const CHECK_AFTER_CREATED = array(10);
	const CHECK_AFTER_EXPIRY = array(2, 30, 65, 180, 480, 1440, 1500);
	/** Hours after a page expired that Orboni may still take a payment on it. */
	const LATE_HOURS = 25;
	/** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
	const CHECK_AFTER_PAID = array(60, 360, 720, 1440, 2160, 2880);
	/** Minutes, at least, to the next read-back when one could not be done, and the days they go on for. */
	const CHECK_AGAIN = 15;
	const CHECK_AGAIN_DAYS = 3;
	/**
	 * A payment on its way or held for review is read back, further apart the longer ago its page ended (at
	 * most this many minutes), for as long as Orboni watches a transfer on its way (`pending_watch_days`).
	 */
	const WATCH_LONGEST = 720;
	const WATCH_DAYS = 14;
	/** The newest pages a read-back reads: a customer may have paid an older one. */
	const PAGES_READ = 10;
	/** Documents a scheduled run reads, at most, and the seconds it starts new ones for. */
	const CHECKS_PER_RUN = 100;
	const CHECK_SECONDS = 180;

	/** Orboni's network keys as people write them; a network added later reads as its key. */
	const CHAIN_NAMES = array(
		'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
		'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
		'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
		'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
	);

	/** The c_paiement code of a payment recorded through Orboni. */
	const PAYMENT_TYPE = 'ORBONI';

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var string What the scheduled run did, for Dolibarr's list of scheduled jobs */
	public $output = '';

	/** @var int Set by Dolibarr's scheduler for the entity it runs in */
	public $entity;

	/** @var int Above 0 while this module changes a document itself, so its own triggers let it. */
	public static $applying = 0;

	/** @var string|null " NOWAIT", or "" where the database has none */
	private $nowait = null;

	/** @var User|null */
	private $acting = null;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs;

		$this->db = $db;
		if (is_object($langs)) {
			$langs->loadLangs(array('orboni@orboni', 'bills', 'errors'));
		}
	}

	// Settings
	// --------

	/**
	 * The saved secret key, or "" while it is missing or not one.
	 *
	 * @return string
	 */
	public static function secretKey()
	{
		$key = trim(getDolGlobalString('ORBONI_SECRET_KEY'));

		return preg_match(OrboniApi::SECRET_KEY, $key) ? $key : '';
	}

	/**
	 * @return string
	 */
	public static function webhookSecret()
	{
		$secret = trim(getDolGlobalString('ORBONI_WEBHOOK_SECRET'));

		return preg_match(OrboniApi::WEBHOOK_SECRET, $secret) ? $secret : '';
	}

	/**
	 * Orboni's API, or another one for a test stand only (the hidden constant ORBONI_API_URL).
	 *
	 * @return OrboniApi
	 */
	public static function client()
	{
		return new OrboniApi(self::secretKey(), getDolGlobalString('ORBONI_API_URL'));
	}

	/**
	 * This Dolibarr and entity among others on the same Orboni project: in the idempotency key and the
	 * session's metadata, so two sites' invoice 42 never meet. Kept on each row when it is made.
	 *
	 * @return string
	 */
	public static function siteKey()
	{
		global $conf, $dolibarr_main_instance_unique_id;

		$instance = (string) $dolibarr_main_instance_unique_id;
		if ($instance === '' && !empty($conf->file->instance_unique_id)) {
			$instance = (string) $conf->file->instance_unique_id;
		}
		if ($instance === '') {
			$instance = DOL_MAIN_URL_ROOT;
		}

		return substr(hash('sha256', $instance.'|'.((int) $conf->entity)), 0, 12);
	}

	/**
	 * The module's address on the site, from the address in conf.php (never the Host of a request):
	 * where the customer comes back to and where Orboni sends its webhooks.
	 *
	 * @param string $file Script in orboni/public
	 * @return string
	 */
	public static function publicUrl($file)
	{
		global $conf;

		$url = self::publicBase().$file;
		if ((int) $conf->entity > 1) {
			$url .= (strpos($url, '?') === false ? '?' : '&').'e='.((int) $conf->entity);
		}

		return $url;
	}

	/**
	 * The module's public directory on the site, from the address in conf.php, ending in "/".
	 *
	 * @return string
	 */
	public static function publicBase()
	{
		return (string) preg_replace('/return\.php$/', '', dol_buildpath('/orboni/public/return.php', 3));
	}

	/**
	 * The directory of the module's log in the documents directory of this entity.
	 *
	 * @return string
	 */
	public static function logDir()
	{
		global $conf;

		if (!empty($conf->orboni->dir_output)) {
			return $conf->orboni->dir_output;
		}

		return DOL_DATA_ROOT.((int) $conf->entity > 1 ? '/'.((int) $conf->entity) : '').'/orboni';
	}

	/**
	 * @param string $level   ERROR or INFO
	 * @param string $message Never a key or a secret
	 * @return void
	 */
	private static function writeLog($level, $message)
	{
		$dir = self::logDir();
		if (!is_dir($dir)) {
			dol_mkdir($dir);
		}
		$file = $dir.'/orboni.log';
		if (@filesize($file) > 1000000) {
			@rename($file, $file.'.1');
		}
		@file_put_contents($file, gmdate('Y-m-d H:i:s').' '.$level.' '.str_replace(array("\r", "\n"), ' ', $message)."\n", FILE_APPEND | LOCK_EX);
	}

	/**
	 * A line of the debug log, when the settings ask for it. Keys never.
	 *
	 * @param string $message Line
	 * @return void
	 */
	public static function debug($message)
	{
		if (getDolGlobalInt('ORBONI_DEBUG_LOG')) {
			self::writeLog('INFO', $message);
		}
	}

	/**
	 * Into Dolibarr's log and the module's own, where the administrator looks. Keys never.
	 *
	 * @param string $message Line
	 * @return void
	 */
	public static function logError($message)
	{
		dol_syslog('Orboni: '.$message, LOG_ERR);
		self::writeLog('ERROR', $message);
	}

	// The module's row for a document
	// -------------------------------

	/**
	 * @param array<string,mixed> $row Row
	 * @return string "invoice:42" or "order:7", as the session's metadata names it
	 */
	public static function objectKey(array $row)
	{
		return ($row['element'] === 'facture' ? 'invoice' : 'order').':'.((int) $row['fk_object']);
	}

	/**
	 * @param mixed $value JSON
	 * @param array $default What to give for anything else
	 * @return array
	 */
	private static function json($value, array $default)
	{
		$parsed = is_string($value) && $value !== '' ? json_decode($value, true) : null;

		return is_array($parsed) ? $parsed : $default;
	}

	/**
	 * @param object $obj Database row
	 * @return array<string,mixed>
	 */
	private static function decode($obj)
	{
		$row = (array) $obj;
		$row['rowid'] = (int) $row['rowid'];
		$row['fk_object'] = (int) $row['fk_object'];
		$row['amount'] = (int) $row['amount'];
		$row['attempt'] = (int) $row['attempt'];
		$row['expires_at'] = (int) $row['expires_at'];
		$row['next_check'] = (int) $row['next_check'];
		$row['fk_paiement'] = (int) $row['fk_paiement'];
		$row['fk_facture'] = (int) $row['fk_facture'];
		$row['session_id'] = (string) $row['session_id'];
		$row['step'] = (string) $row['step'];
		$row['sessions'] = array_values(array_filter(self::json($row['sessions'], array()), 'is_string'));
		$row['states'] = self::json($row['states'], array());
		$row['events'] = array_values(array_filter(self::json($row['events'], array()), 'is_string'));
		$row['checks'] = array_map('intval', self::json($row['checks'], array()));
		$row['said'] = array_values(array_filter(self::json($row['said'], array()), 'is_string'));

		return $row;
	}

	/**
	 * @param int $rowid Row id
	 * @return array<string,mixed>|null
	 */
	public function record($rowid)
	{
		$res = $this->db->query('SELECT * FROM '.MAIN_DB_PREFIX.self::TABLE.' WHERE rowid = '.((int) $rowid));
		if (!$res) {
			throw new RuntimeException('The payment row could not be read: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($res);

		return $obj ? self::decode($obj) : null;
	}

	/**
	 * @param string $element  facture or commande
	 * @param int    $fkObject Document id
	 * @return array<string,mixed>|null
	 */
	public function rowFor($element, $fkObject)
	{
		global $conf;

		$sql = 'SELECT * FROM '.MAIN_DB_PREFIX.self::TABLE;
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND element = '".$this->db->escape($element)."' AND fk_object = ".((int) $fkObject);
		$res = $this->db->query($sql);
		if (!$res) {
			throw new RuntimeException('The payment row could not be read: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($res);

		return $obj ? self::decode($obj) : null;
	}

	/**
	 * The document's row, made when its customer first clicks to pay (after Dolibarr's key was checked):
	 * nothing else makes one. Two clicks at once make one row.
	 *
	 * @param CommonObject $doc Invoice or order
	 * @return array<string,mixed>
	 */
	public function ensureRow($doc)
	{
		global $conf;

		$row = $this->rowFor($doc->element, $doc->id);
		if ($row) {
			return $row;
		}
		$sql = 'INSERT INTO '.MAIN_DB_PREFIX.self::TABLE.' (entity, element, fk_object, ref, token, instance_key, site_key, base_url, sessions, states, events, checks, said, attempt, expires_at, next_check, amount, date_creation)';
		$sql .= ' VALUES ('.((int) $conf->entity).", '".$this->db->escape($doc->element)."', ".((int) $doc->id).", '".$this->db->escape(dol_trunc((string) $doc->ref, 120, 'right', 'UTF-8', 1))."'";
		$sql .= ", '".bin2hex(random_bytes(16))."', '".bin2hex(random_bytes(5))."', '".$this->db->escape(self::siteKey())."'";
		$sql .= ", '".$this->db->escape(self::publicBase())."', '[]', '{}', '[]', '[]', '[]', 0, 0, 0, 0, '".$this->db->idate(dol_now())."')";
		// A savepoint where the database has one: another click may have made it a moment ago.
		$this->db->query($sql, 1);

		$row = $this->rowFor($doc->element, $doc->id);
		if (!$row) {
			throw new RuntimeException('The payment row could not be made: '.$this->db->lasterror());
		}

		return $row;
	}

	/**
	 * @param int                 $rowid  Row id
	 * @param array<string,mixed> $values Columns
	 * @return void
	 */
	public function save($rowid, array $values)
	{
		$set = array();
		foreach ($values as $field => $value) {
			if (is_array($value)) {
				$value = ($field === 'states' && empty($value)) ? '{}' : json_encode($value);
			}
			if ($value === null) {
				$set[] = $field.' = NULL';
			} elseif (is_int($value)) {
				$set[] = $field.' = '.$value;
			} else {
				$set[] = $field." = '".$this->db->escape((string) $value)."'";
			}
		}
		if (!$set) {
			return;
		}
		$sql = 'UPDATE '.MAIN_DB_PREFIX.self::TABLE.' SET '.implode(', ', $set).' WHERE rowid = '.((int) $rowid);
		if (!$this->db->query($sql)) {
			if (self::busyError($this->db)) {
				throw new OrboniBusy();
			}
			throw new RuntimeException('The payment row could not be saved: '.$this->db->lasterror());
		}
	}

	/**
	 * @param array<string,mixed> $row Row
	 * @return string[]
	 */
	public static function sessionsOf(array $row)
	{
		return $row['sessions'];
	}

	/**
	 * @param array<string,mixed> $session Session
	 * @return string "status:payment_status"
	 */
	public static function stateOf(array $session)
	{
		return (isset($session['status']) ? (string) $session['status'] : '').':'.(isset($session['payment_status']) ? (string) $session['payment_status'] : '');
	}

	/**
	 * @param string $state "status:payment_status"
	 * @return array{0:string,1:string}
	 */
	private static function split($state)
	{
		$parts = explode(':', (string) $state, 2);

		return array($parts[0], isset($parts[1]) ? $parts[1] : '');
	}

	/**
	 * @param int                 $rowid   Row id
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	public function setState($rowid, array $session)
	{
		$row = $this->record($rowid);
		$states = $row['states'];
		$states[(string) $session['id']] = self::stateOf($session);
		$this->save($rowid, array('states' => $states));
	}

	/**
	 * How far the payment got, and the page that paid it; two empty strings while none has.
	 *
	 * @param array<string,mixed>|null $row Row
	 * @return array{0:string,1:string}
	 */
	public static function stepOf($row)
	{
		$parts = explode(' ', $row ? (string) $row['step'] : '', 2);
		if (count($parts) !== 2 || !in_array($parts[0], array(self::PAYING, self::PAID, self::REVERSING, self::REVERSED, self::MANUAL), true)) {
			return array('', '');
		}

		return array($parts[0], $parts[1]);
	}

	/**
	 * Paid or taken back, with a step Dolibarr has not done yet.
	 *
	 * @param array<string,mixed>|null $row Row
	 * @return bool
	 */
	public static function unfinished($row)
	{
		$step = self::stepOf($row);

		return in_array($step[0], array(self::PAYING, self::REVERSING), true);
	}

	/**
	 * Money on its way on a page, held for review, or part of it there: a payment that is recorded by
	 * itself once final. Part of the amount on a page that closed is not one: the merchant settles it.
	 * Paid in full is not either: the money has arrived (OrboniCheckout::paymentPage()).
	 *
	 * @param string $state "status:payment_status"
	 * @return bool
	 */
	public static function moneyMovingState($state)
	{
		list($status, $payment) = self::split($state);

		return in_array($payment, array('processing', 'held'), true) || ($payment === 'partially_paid' && $status !== 'expired');
	}

	/**
	 * Money on its way, held for review, or part of it on a page still open: not final either way.
	 *
	 * @param string $state "status:payment_status"
	 * @return bool
	 */
	public static function onItsWayState($state)
	{
		list($status, $payment) = self::split($state);

		return in_array($payment, array('processing', 'held'), true) || ($payment === 'partially_paid' && $status === 'open');
	}

	/**
	 * Its pages that closed with part of the amount paid, as the row has them.
	 *
	 * @param array<string,mixed> $row Row
	 * @return string[]
	 */
	public static function partPaidPages(array $row)
	{
		$sids = array();
		foreach ($row['states'] as $sid => $state) {
			if ($state === 'expired:partially_paid') {
				$sids[] = (string) $sid;
			}
		}

		return $sids;
	}

	// The document
	// ------------

	/**
	 * The row's invoice or order, read now; null once it is deleted.
	 *
	 * @param array<string,mixed> $row Row
	 * @return Facture|Commande|null
	 */
	public function document(array $row)
	{
		return $this->fetchDocument($row['element'], (int) $row['fk_object']);
	}

	/**
	 * @param string $element facture or commande
	 * @param int    $id      Id
	 * @return Facture|Commande|null
	 */
	public function fetchDocument($element, $id)
	{
		if ($element === 'facture') {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$doc = new Facture($this->db);
		} elseif ($element === 'commande') {
			require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
			$doc = new Commande($this->db);
		} else {
			return null;
		}

		return ($id > 0 && $doc->fetch($id) > 0) ? $doc : null;
	}

	/**
	 * A document by its reference, in this entity, as Dolibarr's online payment page finds it.
	 *
	 * @param string $element facture or commande
	 * @param string $ref     Reference
	 * @return Facture|Commande|null
	 */
	public function fetchByRef($element, $ref)
	{
		if ($element === 'facture') {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$doc = new Facture($this->db);
		} elseif ($element === 'commande') {
			require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
			$doc = new Commande($this->db);
		} else {
			return null;
		}

		return ((string) $ref !== '' && $doc->fetch(0, (string) $ref) > 0) ? $doc : null;
	}

	/**
	 * @param CommonObject $doc Document
	 * @return int
	 */
	public static function statusOf($doc)
	{
		return (int) (isset($doc->status) ? $doc->status : $doc->statut);
	}

	/**
	 * What is left to pay on an invoice, in the company's currency, as Dolibarr's online payment page has it.
	 *
	 * @param Facture $invoice Invoice
	 * @return float
	 */
	public static function remainOf($invoice)
	{
		return (float) price2num($invoice->total_ttc - ($invoice->getSommePaiement() + $invoice->getSumCreditNotesUsed() + $invoice->getSumDepositsUsed()), 'MT');
	}

	/**
	 * The validated invoices of an order with something left to pay, oldest first.
	 *
	 * @param Commande $order Order
	 * @return Facture[]
	 */
	public function openInvoicesOf($order)
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

		$sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture as f, '.MAIN_DB_PREFIX.'element_element as ee';
		$sql .= " WHERE ((ee.sourcetype = 'commande' AND ee.fk_source = ".((int) $order->id)." AND ee.targettype = 'facture' AND ee.fk_target = f.rowid)";
		$sql .= " OR (ee.targettype = 'commande' AND ee.fk_target = ".((int) $order->id)." AND ee.sourcetype = 'facture' AND ee.fk_source = f.rowid))";
		$sql .= ' AND f.fk_statut = 1 AND f.paye = 0 AND f.type IN (0, 1, 3, 5)';
		$sql .= ' ORDER BY f.datef ASC, f.rowid ASC';
		$res = $this->db->query($sql);
		if (!$res) {
			throw new RuntimeException('The order\'s invoices could not be read: '.$this->db->lasterror());
		}
		$ids = array();
		while ($obj = $this->db->fetch_object($res)) {
			$ids[(int) $obj->rowid] = (int) $obj->rowid;
		}
		$invoices = array();
		foreach ($ids as $id) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch($id) > 0 && self::remainOf($invoice) > 0) {
				$invoices[] = $invoice;
			}
		}

		return $invoices;
	}

	/**
	 * The order's validated invoices (not drafts), at most ten.
	 *
	 * @param int $orderId Order id
	 * @return int[]
	 */
	public function invoiceIdsOf($orderId)
	{
		$sql = 'SELECT f.rowid FROM '.MAIN_DB_PREFIX.'facture as f, '.MAIN_DB_PREFIX.'element_element as ee';
		$sql .= " WHERE ((ee.sourcetype = 'commande' AND ee.fk_source = ".((int) $orderId)." AND ee.targettype = 'facture' AND ee.fk_target = f.rowid)";
		$sql .= " OR (ee.targettype = 'commande' AND ee.fk_target = ".((int) $orderId)." AND ee.sourcetype = 'facture' AND ee.fk_source = f.rowid))";
		$sql .= ' AND f.fk_statut > 0';
		$sql .= ' ORDER BY f.rowid ASC';
		$res = $this->db->query($sql);
		if (!$res) {
			throw new RuntimeException('The order\'s invoices could not be read: '.$this->db->lasterror());
		}
		$ids = array();
		while (($obj = $this->db->fetch_object($res)) && count($ids) < 10) {
			$ids[(int) $obj->rowid] = (int) $obj->rowid;
		}

		return array_values($ids);
	}

	/**
	 * Waiting for its money, as Dolibarr has it: an invoice validated and not paid, an order validated and
	 * not billed, or billed with invoices still to pay.
	 *
	 * @param CommonObject|null $doc Document
	 * @return bool
	 */
	public function waiting($doc)
	{
		if (!$doc) {
			return false;
		}
		if ($doc->element === 'facture') {
			return self::statusOf($doc) === 1 && empty($doc->paye) && (int) $doc->type !== 2 && self::remainOf($doc) > 0;
		}
		if (!in_array(self::statusOf($doc), array(1, 2, 3), true)) {
			return false;
		}

		return empty($doc->billed) || count($this->openInvoicesOf($doc)) > 0;
	}

	/**
	 * Paid already: the invoice closed paid, or the order billed with every invoice of it paid.
	 *
	 * @param CommonObject|null $doc Document
	 * @return bool
	 */
	public function paidAlready($doc)
	{
		if (!$doc) {
			return false;
		}
		if ($doc->element === 'facture') {
			return !empty($doc->paye) || self::statusOf($doc) === 2;
		}
		if (empty($doc->billed)) {
			return false;
		}
		$sql = 'SELECT COUNT(*) as nb FROM '.MAIN_DB_PREFIX.'element_element';
		$sql .= " WHERE (sourcetype = 'commande' AND fk_source = ".((int) $doc->id)." AND targettype = 'facture')";
		$sql .= " OR (targettype = 'commande' AND fk_target = ".((int) $doc->id)." AND sourcetype = 'facture')";
		$res = $this->db->query($sql);
		$obj = $res ? $this->db->fetch_object($res) : null;

		return $obj && (int) $obj->nb > 0 && count($this->openInvoicesOf($doc)) === 0;
	}

	/**
	 * What a page asks for the document now, in the currency's smallest unit: what is left of an invoice,
	 * the total of an order.
	 *
	 * @param CommonObject $doc      Document
	 * @param string       $currency Company currency
	 * @return int
	 */
	public static function dueMinor($doc, $currency)
	{
		if ($doc->element === 'facture') {
			return OrboniMoney::minor(price2num(self::remainOf($doc), 'MT'), $currency);
		}

		return OrboniMoney::minor(price2num($doc->total_ttc, 'MT'), $currency);
	}

	// Transactions and the lock
	// -------------------------

	/**
	 * What was written so far is kept: a payment is written in steps that must each stay, whichever fails
	 * after them.
	 *
	 * @return void
	 */
	public function commitAll()
	{
		$guard = 0;
		while ($this->db->transaction_opened > 0 && $guard++ < 50) {
			if (!$this->db->commit()) {
				$error = $this->db->lasterror();
				$this->rollbackAll();
				throw new RuntimeException('The database did not commit: '.$error);
			}
		}
	}

	/**
	 * Everything since the last step reached is undone, Dolibarr's part included.
	 *
	 * @return void
	 */
	public function rollbackAll()
	{
		$guard = 0;
		while ($this->db->transaction_opened > 0 && $guard++ < 50) {
			$this->db->rollback();
		}
	}

	/**
	 * A fresh transaction: what is read under the lock is what others committed before it.
	 *
	 * @return void
	 */
	public function fresh()
	{
		$this->commitAll();
		$this->db->begin();
	}

	/**
	 * The database's word for "the row is locked by another": MariaDB 1205 (also its NOWAIT), MySQL 3572
	 * (NOWAIT), a deadlock (1213), PostgreSQL's 55P03.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function busyError($db)
	{
		$code = (string) $db->lasterrno();
		$text = (string) $db->lasterror();

		return in_array($code, array('DB_ERROR_1205', 'DB_ERROR_3572', 'DB_ERROR_1213', 'DB_ERROR_55P03', 'DB_ERROR_40P01'), true)
			|| (bool) preg_match('/lock wait timeout|could not obtain lock|deadlock|lock_not_available|NOWAIT is set/i', $code.' '.$text);
	}

	/**
	 * " NOWAIT" where the database has it (MariaDB 10.3, MySQL 8.0.1, PostgreSQL); elsewhere the wait
	 * for a lock is cut to one second for this connection.
	 *
	 * @return string
	 */
	private function nowait()
	{
		if ($this->nowait !== null) {
			return $this->nowait;
		}
		$this->nowait = ' NOWAIT';
		if ($this->db->type === 'mysqli' || $this->db->type === 'mysql') {
			$version = (string) $this->db->getVersion();
			$maria = stripos($version, 'mariadb') !== false;
			$number = preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) ? $m[1] : '0.0.0';
			if (($maria && version_compare($number, '10.3.0', '<')) || (!$maria && version_compare($number, '8.0.1', '<'))) {
				$this->db->query('SET SESSION innodb_lock_wait_timeout = 1');
				$this->nowait = '';
			}
		} elseif ($this->db->type !== 'pgsql') {
			$this->nowait = '';
		}

		return $this->nowait;
	}

	/**
	 * The document's row, locked until this transaction ends: false when there is no such row,
	 * OrboniBusy at once while another request holds it.
	 *
	 * A row lock (SELECT … FOR UPDATE NOWAIT) is one across every web server process, the scheduler and
	 * every server on the database; the database lets it go when the transaction ends, or with a process
	 * that died, so no lock outlives its request. It is the transaction's first read.
	 *
	 * @param int $rowid Row id
	 * @return bool
	 * @throws OrboniBusy
	 */
	public function lock($rowid)
	{
		$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.self::TABLE.' WHERE rowid = '.((int) $rowid).' FOR UPDATE'.$this->nowait();
		$res = $this->db->query($sql);
		if (!$res) {
			if (self::busyError($this->db)) {
				throw new OrboniBusy();
			}
			throw new RuntimeException('The payment row could not be locked: '.$this->db->lasterror());
		}

		return (bool) $this->db->fetch_object($res);
	}

	/**
	 * The step reached is committed before Dolibarr's step runs; the lock is then taken again.
	 *
	 * @param int $rowid Row id
	 * @return void
	 */
	private function checkpoint($rowid)
	{
		$this->commitAll();
		$this->db->begin();
		if (!$this->lock($rowid)) {
			throw new RuntimeException('The payment\'s row is gone.');
		}
	}

	/**
	 * The user payments are recorded as (the settings' "user recording payments"), as Dolibarr's Stripe
	 * module records them as STRIPE_USER_ACCOUNT_FOR_ACTIONS: the webhook and the customer's return come
	 * from no one signed in.
	 *
	 * @return User
	 */
	public function actingUser()
	{
		if ($this->acting) {
			return $this->acting;
		}
		require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
		$id = getDolGlobalInt('ORBONI_USER_FOR_ACTIONS');
		$acting = new User($this->db);
		if ($id <= 0 || $acting->fetch($id) <= 0 || (int) (isset($acting->status) ? $acting->status : $acting->statut) !== 1) {
			throw new RuntimeException('No active user to record payments as: choose one in the Orboni settings.');
		}
		if (method_exists($acting, 'loadRights')) {
			$acting->loadRights();
		} else {
			$acting->getrights();
		}

		return $this->acting = $acting;
	}

	/**
	 * Runs `$work` as the user payments are recorded as, the global user restored afterwards.
	 *
	 * @param callable $work Work
	 * @return mixed
	 */
	public function asActing($work)
	{
		global $user;

		$previous = $user;
		$user = $this->actingUser();
		self::$applying++;
		try {
			return call_user_func($work, $user);
		} finally {
			$user = $previous;
			self::$applying--;
		}
	}

	// Reading a session back
	// ----------------------

	/**
	 * One of the document's sessions read back and applied, with the document to itself: the webhook, the
	 * customer's return and a read-back can land in the same second, and a session read before the lock
	 * could be older than what another request has applied.
	 *
	 * Returns array(status, session): `applied`, `duplicate` (an event already taken), `none` (no such
	 * row) or `gone` (Orboni has no such session for this key); or, to be tried again, `busy`,
	 * `unavailable` (Orboni did not answer) or `failed`. Then the session, when it was read.
	 *
	 * @param int    $rowid   Row id
	 * @param string $sid     Session id
	 * @param string $event   Webhook event type
	 * @param string $eventId Webhook event id
	 * @return array{0:string,1:array<string,mixed>|null}
	 */
	public function sync($rowid, $sid, $event = '', $eventId = '')
	{
		try {
			$this->fresh();
			if (!$this->lock($rowid)) {
				$this->rollbackAll();

				return array('none', null);
			}
		} catch (OrboniBusy $e) {
			$this->rollbackAll();

			return array('busy', null);
		}

		$session = null;
		try {
			$row = $this->record($rowid);
			if ($eventId !== '' && in_array($eventId, $row['events'], true)) {
				$this->rollbackAll();

				return array('duplicate', null);
			}

			try {
				$session = self::client()->getSession($sid);
			} catch (OrboniApiError $e) {
				$this->rollbackAll();
				if ($e->notFound()) {
					self::debug('Row '.$rowid.': Orboni has no session '.$sid.' for this key.');

					return array('gone', null);
				}
				$this->retryLater($rowid, $sid, 'could not read session '.$sid.': '.$e->describe());

				return array('unavailable', null);
			}

			$self = $this;
			$this->asActing(function () use ($self, $rowid, $session, $event) {
				$self->apply($rowid, $session, $event);
			});
			$this->keepWatching($rowid, $session);

			$row = $this->record($rowid);
			$values = array();
			if ($eventId !== '') {
				$events = $row['events'];
				$events[] = $eventId;
				$values['events'] = array_slice($events, -self::EVENTS_KEPT);
			}
			$kept = array();
			foreach ($row['said'] as $said) {
				if (strpos($said, 'failed:'.$sid.':') !== 0) {
					$kept[] = $said;
				}
			}
			if ($kept !== $row['said']) {
				// Done now: a later failure is said again.
				$values['said'] = $kept;
			}
			if ($values) {
				$this->save($rowid, $values);
			}
			$this->commitAll();

			return array('applied', $session);
		} catch (OrboniBusy $e) {
			$this->rollbackAll();

			return array('busy', $session);
		} catch (Throwable $e) {
			// Everything since the last step reached is undone, Dolibarr's part included.
			$this->rollbackAll();
			$this->retryLater($rowid, $sid, 'session '.$sid.': '.dol_trunc($e->getMessage(), 160, 'right', 'UTF-8', 1), $e);

			return array('failed', $session);
		}
	}

	/**
	 * Another read-back soon, after one that could not be done. What went wrong goes to the log once for
	 * each session and kind, not at every try; a reversal Dolibarr refused is said to the merchant.
	 *
	 * @param int            $rowid Row id
	 * @param string         $sid   Session id
	 * @param string         $what  What went wrong
	 * @param Throwable|null $error The error
	 * @return void
	 */
	private function retryLater($rowid, $sid, $what, $error = null)
	{
		$key = 'failed:'.$sid.':'.($error ? get_class($error) : 'unreadable');
		$line = 'Row '.$rowid.', '.$what.($error && !($error instanceof OrboniReversalBlocked) && !($error instanceof RuntimeException) ? ' ('.get_class($error).' at '.basename($error->getFile()).':'.$error->getLine().')' : '').' Tried again later.';
		try {
			$this->fresh();
			try {
				$locked = $this->lock($rowid);
			} catch (OrboniBusy $b) {
				// The request that has it reads the payment itself.
				$locked = false;
			}
			if (!$locked) {
				$this->rollbackAll();
				self::logError($line);

				return;
			}
			$row = $this->record($rowid);
			if ($error instanceof OrboniReversalBlocked) {
				$this->sayBlocked($row, $error);
			} elseif (!in_array($key, $row['said'], true)) {
				self::logError($line);
				$said = $row['said'];
				$said[] = $key;
				$this->save($rowid, array('said' => $said));
			} else {
				self::debug($line);
			}
			$this->checkAgain($rowid);
			$this->commitAll();
		} catch (Throwable $t) {
			$this->rollbackAll();
			self::logError('Row '.$rowid.': the next read-back could not be scheduled: '.$t->getMessage());
		}
	}

	/**
	 * Once for each payment: the merchant is told, and the read-backs go on trying for a while.
	 *
	 * @param array<string,mixed>   $row   Row
	 * @param OrboniReversalBlocked $error Why
	 * @return void
	 */
	private function sayBlocked(array $row, OrboniReversalBlocked $error)
	{
		global $langs;

		if (in_array('blocked:'.$error->entry, $row['said'], true)) {
			return;
		}
		$reason = trim($error->reason);
		if (!preg_match('/[.!?]$/', $reason)) {
			$reason .= '.';
		}
		$self = $this;
		$this->asActing(function () use ($self, $row, $error, $langs, $reason) {
			$self->note($row, $langs->transnoentitiesnoconv('OrboniNoteReversalBlocked', $error->entry, $reason), true);
		});
		self::logError($this->label($row).': payment '.$error->entry.' of a reversed payment could not be deleted: '.$error->reason);
		$said = $row['said'];
		$said[] = 'blocked:'.$error->entry;
		$this->save($row['rowid'], array('said' => $said));
	}

	/**
	 * "Invoice FA2412-0001 (row 4)", for the log.
	 *
	 * @param array<string,mixed> $row Row
	 * @return string
	 */
	public function label(array $row)
	{
		return ($row['element'] === 'facture' ? 'Invoice ' : 'Order ').$row['ref'].' (row '.$row['rowid'].')';
	}

	/**
	 * This document's session, made for it by this site. The webhook checks the same before reading
	 * anything back, and a session read back is checked again here.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session Session
	 * @return bool
	 */
	public static function belongs(array $row, array $session)
	{
		$sid = isset($session['id']) ? (string) $session['id'] : '';
		$metadata = (isset($session['metadata']) && is_array($session['metadata'])) ? $session['metadata'] : array();

		return $sid !== ''
			&& in_array($sid, $row['sessions'], true)
			&& isset($metadata['dolibarr_object']) && (string) $metadata['dolibarr_object'] === self::objectKey($row)
			&& isset($metadata['dolibarr_site']) && (string) $metadata['dolibarr_site'] === (string) $row['site_key'];
	}

	/**
	 * @param int                 $rowid   Row id
	 * @param array<string,mixed> $session Session
	 * @param string              $event   Webhook event type
	 * @return void
	 */
	public function apply($rowid, array $session, $event = '')
	{
		$row = $this->record($rowid);
		$sid = (string) $session['id'];
		if (!self::belongs($row, $session)) {
			self::logError($this->label($row).': session '.$sid.' is not this document\'s; left alone.');

			return;
		}
		$this->applyState($row, $session, $event);
		$this->closeIdle($rowid, array($sid => $session));
	}

	/**
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session Session, this document's
	 * @param string              $event   Webhook event type
	 * @return void
	 */
	private function applyState(array $row, array $session, $event)
	{
		$rowid = $row['rowid'];
		$sid = (string) $session['id'];
		$doc = $this->document($row);
		$payment = isset($session['payment_status']) ? (string) $session['payment_status'] : '';
		$state = self::stateOf($session);
		$paidHere = $state === 'complete:paid';

		list($step, $paidBy) = self::stepOf($row);
		if ($paidBy !== '') {
			$this->follow($row, $doc, $session, $event, $step, $paidBy);

			return;
		}

		$before = isset($row['states'][$sid]) ? (string) $row['states'][$sid] : '';
		if ($before === $state) {
			return;
		}

		if (!$this->waiting($doc)) {
			// Paid another way, cancelled, deleted: not changed by itself. Money that arrives anyway is said.
			if ($paidHere || in_array($payment, array('processing', 'partially_paid', 'held'), true)) {
				$this->leftAlone($row, $doc, $session);
			}
		} elseif ($paidHere) {
			if (!$this->complete($row, $doc, $session)) {
				return;
			}
		} else {
			$beforeParts = self::split($before);
			if (!(in_array($payment, array('processing', 'held'), true) && $beforeParts[1] === $payment)) {
				// Said once for a payment on its way or held, whether its page is open or ran out since.
				$this->noteUnpaid($row, $session);
			}
		}

		$this->setState($rowid, $session);
	}

	/**
	 * Paid in full: the step committed, then Dolibarr records the payment. False when the state is kept
	 * already.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param CommonObject        $doc     Document
	 * @param array<string,mixed> $session Session
	 * @return bool
	 */
	public function complete(array $row, $doc, array $session)
	{
		global $conf, $langs;

		$sid = (string) $session['id'];
		$currency = strtoupper((string) $conf->currency);
		$asked = (int) (isset($session['amount_total']) ? $session['amount_total'] : 0);
		$askedIn = strtoupper(isset($session['currency']) ? (string) $session['currency'] : '');
		$due = self::dueMinor($doc, $currency);

		if ($askedIn !== $currency || $asked < $due) {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteAmountMismatch', OrboniMoney::formatMinor($asked, $askedIn), $sid, OrboniMoney::formatMinor($due, $currency)));
			self::logError($this->label($row).': session '.$sid.' paid '.$asked.' '.$askedIn.', the document asks '.$due.' '.$currency.'.');

			return true;
		}

		$this->note($row, $this->paidNote($session));
		$this->reach($row['rowid'], self::PAYING, $sid);
		$this->grant($row['rowid'], $session);

		return false;
	}

	/**
	 * The payment this module recorded for the row, while it is still that one: numbered with the session
	 * that paid, for its amount, on the row's invoice. A payment deleted by hand frees its id, and the
	 * database may give that id to another payment (InnoDB before MySQL 8.0 and MariaDB 10.2.4 counts
	 * again from the highest id after a restart): such a payment is never taken, nor deleted, as this
	 * module's.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session The session that paid
	 * @return string Its reference, or "" when there is none
	 */
	public function ownPayment(array $row, array $session)
	{
		global $conf;

		$id = (int) $row['fk_paiement'];
		if ($id <= 0) {
			return '';
		}
		$res = $this->db->query('SELECT ref, amount, num_paiement FROM '.MAIN_DB_PREFIX.'paiement WHERE rowid = '.$id);
		if (!$res) {
			throw new RuntimeException('The payment could not be read: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($res);
		if (!$obj || (string) $obj->num_paiement !== (string) $session['id']
			|| OrboniMoney::minor(price2num($obj->amount, 'MT'), strtoupper((string) $conf->currency)) !== (int) (isset($session['amount_total']) ? $session['amount_total'] : -1)) {
			return '';
		}
		if ((int) $row['fk_facture'] > 0) {
			$res = $this->db->query('SELECT COUNT(*) as nb FROM '.MAIN_DB_PREFIX.'paiement_facture WHERE fk_paiement = '.$id.' AND fk_facture = '.((int) $row['fk_facture']));
			$link = $res ? $this->db->fetch_object($res) : null;
			if (!$link || (int) $link->nb === 0) {
				return '';
			}
		}

		return (string) $obj->ref !== '' ? (string) $obj->ref : (string) $id;
	}

	/**
	 * An invoice this module's payment paid that Dolibarr turned into a discount for the customer (a down
	 * payment, once paid in full): its reference, or "". Dolibarr's own invoice card offers no "Reopen" for
	 * a credit note, a down payment or a situation invoice with a discount made from it, since the customer
	 * holds that credit, used on another invoice or not.
	 *
	 * @param array<string,mixed> $row Row
	 * @return string
	 */
	public function creditFrom(array $row)
	{
		$sql = 'SELECT f.ref FROM '.MAIN_DB_PREFIX.'paiement_facture as pf, '.MAIN_DB_PREFIX.'facture as f';
		$sql .= ' WHERE pf.fk_paiement = '.((int) $row['fk_paiement']).' AND f.rowid = pf.fk_facture AND f.type IN (2, 3, 5)';
		$sql .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'societe_remise_except as r WHERE r.fk_facture_source = f.rowid)';
		$sql .= ' ORDER BY f.rowid';
		$res = $this->db->query($sql);
		if (!$res) {
			throw new RuntimeException('The payment\'s invoices could not be read: '.$this->db->lasterror());
		}
		$obj = $this->db->fetch_object($res);

		return $obj ? (string) $obj->ref : '';
	}

	/**
	 * The id of the payment type "Crypto (Orboni)" the module adds.
	 *
	 * @return int
	 */
	public function paymentTypeId()
	{
		$id = (int) dol_getIdFromCode($this->db, self::PAYMENT_TYPE, 'c_paiement', 'code', 'id', 1);

		return $id > 0 ? $id : 0;
	}

	/**
	 * What is left of a paid document: the payment Dolibarr records, read back.
	 *
	 * Raises when Dolibarr did not record it.
	 *
	 * @param int                 $rowid   Row id
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	public function grant($rowid, array $session)
	{
		$sid = (string) $session['id'];
		$row = $this->record($rowid);
		$doc = $this->document($row);
		$entry = $this->ownPayment($row, $session) !== '' ? (int) $row['fk_paiement'] : 0;

		if (!$entry) {
			if ($this->waiting($doc)) {
				try {
					list($entry, $invoiceId) = $this->recordPayment($row, $doc, $session);
				} catch (OrboniCannotRecord $e) {
					$this->byHand($row, $session, $e->getMessage());
					$this->save($rowid, array('fk_paiement' => null));
					$this->settle($rowid, self::MANUAL, $session);

					return;
				}
				$this->save($rowid, array('fk_paiement' => (int) $entry, 'fk_facture' => (int) $invoiceId));
				if ($this->ownPayment($this->record($rowid), $session) === '') {
					throw new RuntimeException('Dolibarr did not record the payment.');
				}
			} else {
				// Paid another way, or cancelled, since this page's payment began to be recorded: left so.
				$this->leftAlone($row, $doc, $session);
			}
		}

		$this->settle($rowid, self::PAID, $session);
		$ref = $entry ? $this->ownPayment($this->record($rowid), $session) : '';
		self::debug($this->label($row).': paid by session '.$sid.', payment '.($ref !== '' ? $ref : '-').'.');
	}

	/**
	 * The payment, as Dolibarr's own online payment page records one (public/payment/paymentok.php): a
	 * Paiement that closes the invoice, its bank line on the account of the settings; an order is
	 * invoiced (its invoice made, validated, and the order classified billed) and its invoice paid. An
	 * order billed already has its validated invoices paid, oldest first.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param CommonObject        $doc     Document
	 * @param array<string,mixed> $session Session
	 * @return array{0:int,1:int} The payment and the (first) invoice it pays
	 * @throws OrboniCannotRecord
	 */
	private function recordPayment(array $row, $doc, array $session)
	{
		global $conf, $langs;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		// Paiement::create() compares the bank account's currency without loading its class (Dolibarr 17).
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

		$acting = $this->actingUser();
		$currency = strtoupper((string) $conf->currency);
		$amount = (int) $session['amount_total'];
		$typeId = $this->paymentTypeId();
		if (!$typeId) {
			throw new RuntimeException('The payment type '.self::PAYMENT_TYPE.' is missing: switch the Orboni module off and on again.');
		}
		$bank = 0;
		if (isModEnabled('banque')) {
			$bank = getDolGlobalInt('ORBONI_BANK_ACCOUNT');
			if ($bank <= 0) {
				throw new RuntimeException('No bank account in the Orboni settings to record the payment on.');
			}
		}

		$allocation = array();
		$codes = array();
		if ($doc->element === 'facture') {
			$remain = self::remainOf($doc);
			if (OrboniMoney::minor(price2num($remain, 'MT'), $currency) < $amount) {
				throw new OrboniCannotRecord($langs->transnoentitiesnoconv('OrboniCannotRecordInvoice', $doc->ref, OrboniMoney::formatDecimal(price2num($remain, 'MT'), $currency), OrboniMoney::formatMinor($amount, $currency)));
			}
			// What is left, to the cent Dolibarr keeps: the invoice is closed paid.
			$allocation[(int) $doc->id] = price2num($remain, 'MT');
			$codes[(int) $doc->id] = $doc->multicurrency_code;
		} elseif (empty($doc->billed)) {
			// Its total, before it is invoiced: an order changed since its page was made is not invoiced for
			// another amount than the one paid.
			$total = OrboniMoney::minor(price2num($doc->total_ttc, 'MT'), $currency);
			if ($total !== $amount) {
				throw new OrboniCannotRecord($langs->transnoentitiesnoconv('OrboniCannotRecordOrderTotal', $doc->ref, OrboniMoney::formatMinor($total, $currency), OrboniMoney::formatMinor($amount, $currency)));
			}
			$invoice = new Facture($this->db);
			if ($invoice->createFromOrder($doc, $acting) <= 0) {
				throw new RuntimeException('Dolibarr did not invoice the order: '.$invoice->error.' '.implode(', ', (array) $invoice->errors));
			}
			if ($doc->classifyBilled($acting) < 0) {
				throw new RuntimeException('Dolibarr did not classify the order billed: '.$doc->error);
			}
			if ($invoice->validate($acting) <= 0) {
				throw new RuntimeException('Dolibarr did not validate the order\'s invoice: '.$invoice->error.' '.implode(', ', (array) $invoice->errors));
			}
			$invoice->fetch($invoice->id);
			$remain = self::remainOf($invoice);
			if (OrboniMoney::minor(price2num($remain, 'MT'), $currency) !== $amount) {
				throw new RuntimeException('The order\'s invoice asks '.price2num($remain, 'MT').' '.$currency.', the payment was '.OrboniMoney::formatMinor($amount, $currency).'.');
			}
			$allocation[(int) $invoice->id] = price2num($remain, 'MT');
			$codes[(int) $invoice->id] = $invoice->multicurrency_code;
		} else {
			$invoices = $this->openInvoicesOf($doc);
			$outstanding = 0;
			foreach ($invoices as $invoice) {
				$outstanding += OrboniMoney::minor(price2num(self::remainOf($invoice), 'MT'), $currency);
			}
			if ($outstanding < $amount) {
				throw new OrboniCannotRecord($langs->transnoentitiesnoconv('OrboniCannotRecordOrder', $doc->ref, OrboniMoney::formatMinor($outstanding, $currency), OrboniMoney::formatMinor($amount, $currency)));
			}
			$left = $amount;
			foreach ($invoices as $invoice) {
				if ($left <= 0) {
					break;
				}
				$take = min(OrboniMoney::minor(price2num(self::remainOf($invoice), 'MT'), $currency), $left);
				$allocation[(int) $invoice->id] = OrboniMoney::toDecimal($take, $currency);
				$codes[(int) $invoice->id] = $invoice->multicurrency_code;
				$left -= $take;
			}
			// One payment pays invoices of one currency only, as Dolibarr checks.
			$named = array();
			foreach ($codes as $code) {
				$named[(string) $code !== '' ? (string) $code : $currency] = true;
			}
			if (count($named) > 1) {
				throw new OrboniCannotRecord($langs->transnoentitiesnoconv('OrboniCannotRecordCurrencies', $doc->ref, implode(', ', array_keys($named))));
			}
		}

		$note = $this->paidNote($session);
		$payment = new Paiement($this->db);
		$payment->datepaye = dol_now();
		$payment->amounts = $allocation;
		// Each invoice's own currency, as Dolibarr's payment form passes it (amounts are in the company's).
		foreach ($codes as $id => $code) {
			$codes[$id] = (string) $code !== '' ? (string) $code : $currency;
		}
		$payment->multicurrency_code = $codes;
		$payment->fk_account = $bank;
		$payment->paiementid = $typeId;
		$payment->num_payment = $session['id'];
		$payment->note_private = $note;
		$payment->note_public = $note;
		$payment->ext_payment_id = $session['id'];
		$payment->ext_payment_site = empty($session['livemode']) ? 'OrboniTest' : 'OrboniLive';
		$id = $payment->create($acting, 1);
		if ($id <= 0) {
			throw new RuntimeException('Dolibarr refused the payment: '.$langs->transnoentitiesnoconv((string) $payment->error).' '.implode(', ', (array) $payment->errors));
		}
		if ($bank > 0) {
			$result = $payment->addPaymentToBank($acting, 'payment', '(CustomerInvoicePayment)', $bank, '', '');
			if ($result <= 0) {
				throw new RuntimeException('Dolibarr did not record the payment on the bank account: '.$langs->transnoentitiesnoconv((string) $payment->error));
			}
		}
		$first = array_keys($allocation);
		if ($doc->element === 'facture') {
			$doc->fetch($doc->id);
			if (empty($doc->paye)) {
				throw new RuntimeException('Dolibarr did not close the invoice paid.');
			}
		}

		return array((int) $id, (int) $first[0]);
	}

	/**
	 * The money arrived and nothing in Dolibarr takes it: said once, to the merchant, and in the log.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session Session
	 * @param string              $reason  Why
	 * @return void
	 */
	private function byHand(array $row, array $session, $reason)
	{
		global $langs;

		$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteByHand', $this->received($session), (string) $session['id'], $reason), true);
		self::logError($this->label($row).': paid on session '.$session['id'].', left to record by hand: '.$reason);
	}

	/**
	 * What is left of taking a payment back: the payment this module recorded deleted, its invoice
	 * reopened first, as a person does in Dolibarr (an invoice closed paid keeps its payments).
	 *
	 * Raises when it is not done; OrboniReversalBlocked when Dolibarr refused it.
	 *
	 * @param int                 $rowid   Row id
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	public function takeBack($rowid, array $session)
	{
		global $langs;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		// Paiement::delete() reads the bank line without loading its class (Dolibarr 17).
		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

		$row = $this->record($rowid);
		$ref = $this->ownPayment($row, $session);
		if ($ref !== '') {
			$acting = $this->actingUser();
			$payment = new Paiement($this->db);
			if ($payment->fetch($row['fk_paiement']) <= 0) {
				throw new RuntimeException('Payment '.$ref.' could not be read.');
			}
			$res = $this->db->query('SELECT fk_facture FROM '.MAIN_DB_PREFIX.'paiement_facture WHERE fk_paiement = '.((int) $row['fk_paiement']));
			if (!$res) {
				throw new RuntimeException('The payment\'s invoices could not be read: '.$this->db->lasterror());
			}
			$invoiceIds = array();
			while ($obj = $this->db->fetch_object($res)) {
				$invoiceIds[] = (int) $obj->fk_facture;
			}
			foreach ($invoiceIds as $invoiceId) {
				$invoice = new Facture($this->db);
				if ($invoice->fetch($invoiceId) > 0 && (self::statusOf($invoice) === 2 || !empty($invoice->paye))) {
					if ($invoice->setUnpaid($acting) < 0) {
						throw new OrboniReversalBlocked($ref, $langs->transnoentitiesnoconv('OrboniReopenRefused', $invoice->ref, $langs->transnoentitiesnoconv((string) $invoice->error)));
					}
				}
			}
			$method = new ReflectionMethod($payment, 'delete');
			$params = $method->getParameters();
			$result = (count($params) && $params[0]->getName() === 'user') ? $payment->delete($acting) : $payment->delete();
			if ($result < 0) {
				throw new OrboniReversalBlocked($ref, $langs->transnoentitiesnoconv((string) $payment->error));
			}
			$res = $this->db->query('SELECT COUNT(*) as nb FROM '.MAIN_DB_PREFIX.'paiement WHERE rowid = '.((int) $row['fk_paiement']));
			$left = $res ? $this->db->fetch_object($res) : null;
			if (!$left || (int) $left->nb > 0) {
				throw new RuntimeException('Payment '.$ref.' was not deleted.');
			}
			$this->save($rowid, array('fk_paiement' => null));
		}

		$this->settle($rowid, self::REVERSED, $session);
		self::debug($this->label($row).': payment on session '.$session['id'].' taken back, payment '.($ref !== '' ? $ref : '-').'.');
	}

	/**
	 * The step and the page, read back; before Dolibarr's step, committed, with a read-back of its own,
	 * so the step is finished even when nothing else comes.
	 *
	 * @param int    $rowid Row id
	 * @param string $step  Step
	 * @param string $sid   Session id
	 * @return void
	 */
	public function reach($rowid, $step, $sid)
	{
		$value = $step.' '.$sid;
		$this->save($rowid, array('step' => $value));
		$row = $this->record($rowid);
		if (!$row || $row['step'] !== $value) {
			throw new RuntimeException('The payment\'s step was not saved.');
		}
		if ($step === self::PAYING || $step === self::REVERSING) {
			$this->addCheck($rowid, time() + self::CHECK_AGAIN * 60);
			$this->checkpoint($rowid);
		}
	}

	/**
	 * Paid, or taken back, all of it: read again for two days.
	 *
	 * @param int                 $rowid   Row id
	 * @param string              $step    Step
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	private function settle($rowid, $step, array $session)
	{
		$this->reach($rowid, $step, (string) $session['id']);
		$this->setState($rowid, $session);
		$now = time();
		// Beside the read-backs still due for its other pages: a payment late on one of them is still seen.
		$times = self::upcoming($this->record($rowid), $now);
		foreach (self::CHECK_AFTER_PAID as $minutes) {
			$times[] = $now + $minutes * 60;
		}
		$this->setChecks($rowid, $times);
	}

	/**
	 * A document a page paid: the rest of a step that failed, its money gone or back, and money on
	 * another page.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param CommonObject|null   $doc     Document
	 * @param array<string,mixed> $session Session
	 * @param string              $event   Webhook event type
	 * @param string              $step    Step
	 * @param string              $paidBy  The page that paid it
	 * @return void
	 */
	private function follow(array $row, $doc, array $session, $event, $step, $paidBy)
	{
		global $langs;

		$rowid = $row['rowid'];
		$sid = (string) $session['id'];
		$state = self::stateOf($session);
		$paidHere = $state === 'complete:paid';
		$new = !isset($row['states'][$sid]) || $row['states'][$sid] !== $state;

		if ($paidBy === $sid) {
			$left = !$paidHere && ($event === self::REVERSED_EVENT || (isset($session['review_reason']) && $session['review_reason'] === 'reversed'));

			if ($paidHere && !in_array($step, array(self::PAID, self::MANUAL), true)) {
				// The rest of a step that failed, or paid in full again after its money left the chain.
				if ($step !== self::PAYING) {
					if ($this->waiting($doc)) {
						$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePaidAgain', $sid));
					}
					$this->reach($rowid, self::PAYING, $sid);
				}
				$this->grant($rowid, $session);
			} elseif (!$paidHere && ($step === self::REVERSING || ($left && in_array($step, array(self::PAYING, self::PAID, self::MANUAL), true)))) {
				$entry = $this->ownPayment($row, $session);
				$credit = $entry !== '' ? $this->creditFrom($row) : '';
				if ($credit !== '') {
					$this->keepCredit($row, $session, $entry, $credit);

					return;
				}
				if ($step !== self::REVERSING) {
					if ($entry !== '') {
						$text = $langs->transnoentitiesnoconv('OrboniNoteReversed', $this->received($session), $entry);
					} else {
						$text = $langs->transnoentitiesnoconv('OrboniNoteReversedNothing', $this->received($session));
					}
					$this->note($row, $text, true);
					self::logError($this->label($row).': payment reversed on session '.$sid.'.');
					$this->reach($rowid, self::REVERSING, $sid);
				}
				$this->takeBack($rowid, $session);
			}

			if ($event === self::EXTRA_EVENT) {
				$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteExtra', $this->received($session)), true);
			}

			return;
		}

		if ($paidHere && $new) {
			if ($step === self::REVERSING) {
				throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
			}
			if ($step === self::REVERSED && $this->waiting($doc)) {
				// The money that paid it first is gone: this pays it now.
				if ($this->complete($this->record($rowid), $doc, $session)) {
					$this->setState($rowid, $session);
				}

				return;
			}

			// Another of its pages paid too.
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePaidTwice', $sid, $this->received($session)), true);
			$this->setState($rowid, $session);
			self::logError($this->label($row).': paid twice, again by session '.$sid.'.');
		}
	}

	/**
	 * Money that paid a down payment left the chain, and Dolibarr made the down payment a discount for the
	 * customer: not reopened, as Dolibarr does not reopen one, nor tried again; said once, and the merchant
	 * settles it.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session Session
	 * @param string              $entry   The payment's reference
	 * @param string              $credit  The invoice made a discount
	 * @return void
	 */
	private function keepCredit(array $row, array $session, $entry, $credit)
	{
		global $langs;

		$sid = (string) $session['id'];
		if (in_array('credit:'.$sid, $row['said'], true)) {
			return;
		}
		$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteReversedCredit', $this->received($session), $entry, $credit), true);
		self::logError($this->label($row).': payment reversed on session '.$sid.', but invoice '.$credit.' is a discount now: payment '.$entry.' left to settle by hand.');
		$said = $row['said'];
		$said[] = 'credit:'.$sid;
		$this->save($row['rowid'], array('said' => $said));
		$this->settle($row['rowid'], self::MANUAL, $session);
	}

	/**
	 * The document's pages open with nothing paid on them, closed at Orboni once it needs no payment any
	 * more: paid, here or another way, cancelled, or its payment arrived and left to the merchant. Never a
	 * page with money on its way, held or part paid. A transfer that still arrives on a closed page is held
	 * for the merchant's review instead of paying it again. Each page is read once: one found closed, or
	 * closed here, is kept as such in the row.
	 *
	 * @param int                                 $rowid Row id
	 * @param array<string,array<string,mixed>> $read  Sessions read already, by id
	 * @return void
	 */
	private function closeIdle($rowid, array $read = array())
	{
		global $langs;

		try {
			$row = $this->record($rowid);
			$doc = $this->document($row);
			$step = self::stepOf($row);
			if (!$doc || ($this->waiting($doc) && $step[0] !== self::MANUAL)) {
				return;
			}
			$sessions = $row['sessions'];
			if ($this->waiting($doc)) {
				// Paid on a page and left to the merchant: its older pages. One made after it is the one the
				// customer pays on now.
				$at = array_search($step[1], $sessions, true);
				$sessions = $at === false ? array() : array_slice($sessions, 0, $at);
			}
			$closed = array();
			foreach (array_slice($sessions, -self::PAGES_READ) as $sid) {
				$state = isset($row['states'][$sid]) ? (string) $row['states'][$sid] : '';
				if ($state !== '' && $state !== 'open:unpaid') {
					continue;
				}
				try {
					$session = isset($read[$sid]) ? $read[$sid] : self::client()->getSession($sid);
					if (self::stateOf($session) === 'open:unpaid') {
						$session = self::client()->expireSession($sid);
						if (isset($session['status']) && $session['status'] === 'expired') {
							$closed[] = $sid;
						}
					}
				} catch (OrboniApiError $e) {
					if (!$e->notFound()) {
						self::logError($this->label($row).': session '.$sid.' could not be closed: '.$e->describe());
					}
					continue;
				}
				if (isset($session['payment_status']) && $session['payment_status'] === 'unpaid' && isset($session['id']) && (string) $session['id'] === $sid) {
					// Nothing paid on it: no event is lost by keeping it as read.
					$this->setState($rowid, $session);
				}
			}
			if ($closed) {
				$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePagesClosedIdle', implode(', ', $closed)));
				self::debug($this->label($row).': no longer waiting, pages '.implode(', ', $closed).' closed at Orboni.');
			}
		} catch (OrboniBusy $e) {
			throw $e;
		} catch (Throwable $e) {
			// The payment just applied stays: its other pages are closed at another call.
			self::logError('Row '.$rowid.': its idle pages could not be closed: '.$e->getMessage());
		}
	}

	/**
	 * Money arrived for a document that is not waiting for it.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param CommonObject|null   $doc     Document
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	private function leftAlone(array $row, $doc, array $session)
	{
		global $langs;

		$sid = (string) $session['id'];
		if ($this->paidAlready($doc)) {
			// Paid another way: a payment someone recorded.
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePaidAnotherWay', $sid, $this->received($session)), true);

			return;
		}

		$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteLeftAlone', $sid, $this->received($session), $this->stateWord($doc)), true);
		self::logError($this->label($row).': paid on session '.$sid.' while '.$this->stateWord($doc, false).'.');
	}

	/**
	 * "cancelled", "a draft", "deleted": what the document is, in a sentence.
	 *
	 * @param CommonObject|null $doc        Document
	 * @param bool              $translated In the merchant's language
	 * @return string
	 */
	private function stateWord($doc, $translated = true)
	{
		global $langs;

		if (!$doc) {
			$key = 'OrboniStateDeleted';
		} elseif (self::statusOf($doc) === 0) {
			$key = 'OrboniStateDraft';
		} elseif ($doc->element === 'facture' && self::statusOf($doc) === 3) {
			$key = 'OrboniStateAbandoned';
		} elseif ($doc->element === 'commande' && self::statusOf($doc) === -1) {
			$key = 'OrboniStateCancelled';
		} elseif ($doc->element === 'commande' && !empty($doc->billed)) {
			$key = 'OrboniStateBilled';
		} else {
			$key = 'OrboniStateNotWaiting';
		}

		return $translated ? $langs->transnoentitiesnoconv($key) : $key;
	}

	/**
	 * The event for a session that has not paid the document.
	 *
	 * @param array<string,mixed> $row     Row
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	private function noteUnpaid(array $row, array $session)
	{
		global $langs;

		$status = isset($session['status']) ? (string) $session['status'] : '';
		$payment = isset($session['payment_status']) ? (string) $session['payment_status'] : '';
		$due = OrboniMoney::formatDecimal(isset($session['amount_due']) ? $session['amount_due'] : 0, isset($session['currency']) ? $session['currency'] : '');

		if ($payment === 'processing') {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteProcessing'));
		} elseif ($payment === 'partially_paid' && $status === 'expired') {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePartPaidClosed', $this->received($session), $due));
		} elseif ($payment === 'partially_paid') {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePartPaid', $this->received($session), $due));
		} elseif ($payment === 'held') {
			$reason = isset($session['review_reason']) && $session['review_reason'] !== '' ? (string) $session['review_reason'] : '-';
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteHeld', $reason));
		} elseif ($status === 'expired' && $payment === 'unpaid' && $this->record($row['rowid'])['session_id'] === (string) $session['id']) {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNoteExpired'));
		}
	}

	/**
	 * "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…."
	 *
	 * @param array<string,mixed> $session Session
	 * @return string
	 */
	public function paidNote(array $session)
	{
		global $langs;

		$payment = (isset($session['payment']) && is_array($session['payment'])) ? $session['payment'] : array();
		$extra = '';
		if (empty($session['livemode'])) {
			$extra .= ' '.$langs->transnoentitiesnoconv('OrboniTestPayment');
		}
		if (!empty($session['paid_late'])) {
			$extra .= ' '.$langs->transnoentitiesnoconv('OrboniPaidLate');
		}
		if (!empty($payment['coin']) && !empty($payment['amount'])) {
			$chain = isset($payment['chain']) ? (string) $payment['chain'] : '';
			$names = self::CHAIN_NAMES;
			$chainName = isset($names[$chain]) ? $names[$chain] : ucfirst($chain);

			return $langs->transnoentitiesnoconv('OrboniNotePaidWith', (string) $payment['amount'].' '.(string) $payment['coin'], $chainName, $this->received($session), (string) $session['id']).$extra;
		}

		return $langs->transnoentitiesnoconv('OrboniNotePaid', $this->received($session), (string) $session['id']).$extra;
	}

	/**
	 * @param array<string,mixed> $session Session
	 * @return string "25.00 USD"
	 */
	public function received(array $session)
	{
		return OrboniMoney::formatDecimal(isset($session['amount_received']) ? $session['amount_received'] : 0, isset($session['currency']) ? $session['currency'] : '');
	}

	/**
	 * An event on the document (and, with `$alsoInvoice`, on the invoice made from an order), which the
	 * merchant reads in its Events: the system's, as the user payments are recorded as.
	 *
	 * @param array<string,mixed> $row         Row
	 * @param string              $text        What to say
	 * @param bool                $alsoInvoice On the order's invoice too
	 * @return void
	 */
	public function note(array $row, $text, $alsoInvoice = false)
	{
		global $user;

		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';

		$targets = array(array($row['element'] === 'facture' ? 'invoice' : 'order', $row['element'], (int) $row['fk_object']));
		if ($alsoInvoice && $row['element'] === 'commande') {
			// Where the accountant looks: the invoice this module paid, otherwise the order's invoices.
			$invoiceIds = (int) $row['fk_facture'] > 0 ? array((int) $row['fk_facture']) : $this->invoiceIdsOf((int) $row['fk_object']);
			foreach ($invoiceIds as $invoiceId) {
				$targets[] = array('invoice', 'facture', $invoiceId);
			}
		}
		try {
			$author = $this->actingUser();
		} catch (RuntimeException $e) {
			$author = $user;
		}
		$sentence = preg_split('/(?<=[.:;])\s/', (string) $text, 2);

		foreach ($targets as $target) {
			$res = $this->db->query('SELECT fk_soc FROM '.MAIN_DB_PREFIX.$target[1].' WHERE rowid = '.((int) $target[2]));
			$obj = $res ? $this->db->fetch_object($res) : null;
			if (!$obj) {
				continue;
			}
			$event = new ActionComm($this->db);
			$event->type_code = 'AC_OTH_AUTO';
			$event->code = 'AC_ORBONI';
			$event->label = dol_trunc('Orboni: '.$sentence[0], 250, 'right', 'UTF-8', 1);
			$event->note_private = $text;
			$event->datep = dol_now();
			$event->datef = dol_now();
			$event->percentage = -1;
			$event->socid = (int) $obj->fk_soc;
			$event->authorid = (int) $author->id;
			$event->userownerid = (int) $author->id;
			$event->fk_element = $target[2];
			$event->elementtype = $target[0];
			if ($event->create($author) <= 0) {
				throw new RuntimeException('The event could not be added: '.$event->error.' '.implode(', ', (array) $event->errors));
			}
		}
	}

	// Read-backs
	// ----------

	/**
	 * @param int   $rowid Row id
	 * @param int[] $times Unix times
	 * @return void
	 */
	public function setChecks($rowid, array $times)
	{
		$times = array_values(array_unique(array_map('intval', $times)));
		sort($times);
		$this->save($rowid, array('checks' => $times, 'next_check' => $times ? (int) $times[0] : 0));
	}

	/**
	 * @param array<string,mixed> $row Row
	 * @param int                 $now Unix time
	 * @return int[]
	 */
	private static function upcoming(array $row, $now)
	{
		$times = array();
		foreach ($row['checks'] as $t) {
			if ((int) $t > $now) {
				$times[] = (int) $t;
			}
		}

		return $times;
	}

	/**
	 * A read-back at `$at`, unless one comes sooner.
	 *
	 * @param int $rowid Row id
	 * @param int $at    Unix time
	 * @return void
	 */
	private function addCheck($rowid, $at)
	{
		$upcoming = self::upcoming($this->record($rowid), time());
		if (!$upcoming || min($upcoming) > $at) {
			$upcoming[] = (int) $at;
			$this->setChecks($rowid, $upcoming);
		}
	}

	/**
	 * Read-backs for a new page, beside those still due for its older ones: the document is right even
	 * when no webhook is set up and the customer never comes back, and a payment that arrives up to a day
	 * after the page expired is still found.
	 *
	 * @param int $rowid     Row id
	 * @param int $expiresAt Unix time
	 * @return void
	 */
	public function schedule($rowid, $expiresAt)
	{
		$now = time();
		$times = self::upcoming($this->record($rowid), $now);
		foreach (self::CHECK_AFTER_CREATED as $minutes) {
			$times[] = $now + $minutes * 60;
		}
		foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
			$times[] = (int) $expiresAt + $minutes * 60;
		}
		$this->setChecks($rowid, $times);
	}

	/**
	 * Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes.
	 *
	 * @param int $since   Seconds since the page ended
	 * @param int $longest Seconds at most
	 * @return int
	 */
	private static function backOff($since, $longest)
	{
		return (int) min(max(self::CHECK_AGAIN * 60, $since / 4), $longest);
	}

	/**
	 * Another read-back soon, after one that could not be done; further apart the longer ago the page
	 * ended, for three days, or for 14 while a payment is watched (watched()): a read that fails on the
	 * fifth day must not end the watch, since keepWatching() schedules only after a read that worked.
	 * Then a step still unfinished is left to the merchant, said once.
	 *
	 * @param int $rowid Row id
	 * @return void
	 */
	private function checkAgain($rowid)
	{
		$row = $this->record($rowid);
		$now = time();
		$since = $now - (int) $row['expires_at'];
		if ($since < self::CHECK_AGAIN_DAYS * 86400) {
			$this->addCheck($rowid, $now + self::backOff($since, 86400));
		} elseif ($since < self::WATCH_DAYS * 86400 && $this->watched($row)) {
			$this->addCheck($rowid, $now + self::backOff($since, self::WATCH_LONGEST * 60));
		} elseif (self::unfinished($row)) {
			$this->sayGaveUp($row);
		}
	}

	/**
	 * A page of the row last read with money on its way, held for review or part paid while open, for a
	 * document still waiting: what keepWatching() reads back for 14 days.
	 *
	 * @param array<string,mixed> $row Row
	 * @return bool
	 */
	private function watched(array $row)
	{
		foreach ($row['states'] as $state) {
			if (self::onItsWayState((string) $state)) {
				return $this->waiting($this->document($row));
			}
		}

		return false;
	}

	/**
	 * @param array<string,mixed> $row Row
	 * @return void
	 */
	private function sayGaveUp(array $row)
	{
		global $langs;

		if (in_array('gave_up:'.$row['step'], $row['said'], true)) {
			return;
		}
		list($step, $sid) = self::stepOf($row);
		$key = $step === self::PAYING ? 'OrboniNoteGaveUpPaying' : 'OrboniNoteGaveUpReversing';
		$self = $this;
		$this->asActing(function () use ($self, $row, $langs, $key, $sid) {
			$self->note($row, $langs->transnoentitiesnoconv($key, $sid), true);
		});
		self::logError($this->label($row).': stopped trying to finish step '.$row['step'].'.');
		$said = $row['said'];
		$said[] = 'gave_up:'.$row['step'];
		$this->save($row['rowid'], array('said' => $said));
	}

	/**
	 * A payment on its way, held for review, or part paid on a page still open, for a document still
	 * waiting: read back again, further apart the longer ago its page ended, for 14 days, so it is
	 * recorded once final even when no webhook comes.
	 *
	 * @param int                 $rowid   Row id
	 * @param array<string,mixed> $session Session
	 * @return void
	 */
	private function keepWatching($rowid, array $session)
	{
		$row = $this->record($rowid);
		if (!self::onItsWayState(self::stateOf($session)) || !self::belongs($row, $session)) {
			return;
		}
		if (!$this->waiting($this->document($row))) {
			return;
		}
		$now = time();
		$since = $now - (int) (isset($session['expires_at']) ? $session['expires_at'] : 0);
		if ($since < self::WATCH_DAYS * 86400) {
			$this->addCheck($rowid, $now + self::backOff($since, self::WATCH_LONGEST * 60));
		}
	}

	/**
	 * The scheduled run (Dolibarr's scheduled job "Orboni read-backs", every five minutes): every
	 * document with a read-back due, as many as fit in its time.
	 *
	 * @return int 0 when done, as Dolibarr's scheduler asks
	 */
	public function checkDue()
	{
		global $conf;

		$this->output = '';
		if (!self::secretKey()) {
			$this->output = 'No Orboni secret key: nothing read back.';

			return 0;
		}
		$started = microtime(true);
		$now = time();
		$sql = 'SELECT rowid FROM '.MAIN_DB_PREFIX.self::TABLE.' WHERE entity = '.((int) $conf->entity);
		$sql .= ' AND next_check > 0 AND next_check <= '.((int) $now).' ORDER BY next_check ASC'.$this->db->plimit(self::CHECKS_PER_RUN);
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();

			return -1;
		}
		$due = array();
		while ($obj = $this->db->fetch_object($res)) {
			$due[] = (int) $obj->rowid;
		}
		$done = 0;
		$deadline = $started + self::CHECK_SECONDS;
		foreach ($due as $rowid) {
			if (microtime(true) > $deadline) {
				// The rest stay due, for the next run.
				break;
			}
			$this->check($rowid, $now, $deadline);
			$done++;
		}
		$this->output = $done.' of '.count($due).' due read back.';

		return 0;
	}

	/**
	 * A read-back: the document's newest pages, the oldest of them first. The read-backs that were due are
	 * taken off only once it is done, and one that could not finish comes back soon.
	 *
	 * A run's time ends between two pages too: the pages not read then stay due, and the next run reads the
	 * document again.
	 *
	 * @param int        $rowid    Row id
	 * @param int|null   $now      Unix time
	 * @param float|null $deadline The run's end (microtime), after the first page
	 * @return void
	 */
	public function check($rowid, $now = null, $deadline = null)
	{
		$now = $now === null ? time() : (int) $now;
		try {
			$this->fresh();
			if (!$this->lock($rowid)) {
				$this->rollbackAll();

				return;
			}
			$row = $this->record($rowid);
			$this->commitAll();
		} catch (OrboniBusy $e) {
			// Still due: read at the next run.
			$this->rollbackAll();

			return;
		}

		$results = array();
		$whole = true;
		foreach (array_slice($row['sessions'], -self::PAGES_READ) as $sid) {
			if ($results && $deadline !== null && microtime(true) > $deadline) {
				$whole = false;
				break;
			}
			$result = $this->sync($rowid, $sid);
			$results[] = $result[0];
		}
		if (!$whole) {
			// Still due, whatever a page read meanwhile scheduled: the next run reads it from its first page.
			try {
				$this->fresh();
				if ($this->lock($rowid)) {
					$this->addCheck($rowid, time());
				}
				$this->commitAll();
			} catch (Throwable $e) {
				$this->rollbackAll();
			}
			self::debug('Row '.$rowid.': read back in part, the run\'s time is up.');

			return;
		}

		try {
			$this->fresh();
			if (!$this->lock($rowid)) {
				$this->rollbackAll();

				return;
			}
			$this->setChecks($rowid, self::upcoming($this->record($rowid), $now));
			if (array_intersect($results, array('busy', 'unavailable', 'failed'))) {
				$this->checkAgain($rowid);
			}
			$this->commitAll();
		} catch (OrboniBusy $e) {
			// Still due: read at the next run.
			$this->rollbackAll();
		} catch (Throwable $e) {
			$this->rollbackAll();
			self::logError('Row '.$rowid.': its read-back could not finish: '.$e->getMessage());
		}
	}

	// The document's own events
	// -------------------------

	/**
	 * Cancelled, set back to draft or deleted (Dolibarr's trigger, inside its transaction): refused while
	 * a payment is on its way, has arrived and is not recorded yet, or is being recorded — it would be
	 * paid and recorded nowhere; otherwise its pages that can still be paid are closed at Orboni — the
	 * open ones, and those that ran out less than a day ago, on which Orboni would still complete a late
	 * payment. Money that still arrives on a closed page is held for the merchant's review.
	 *
	 * @param CommonObject $doc    Document
	 * @param string       $action Trigger code
	 * @return string What refuses it, or "" when it may go on
	 */
	public function onDocumentChange($doc, $action)
	{
		global $langs;

		$row = $this->rowFor($doc->element, $doc->id);
		if (!$row || !self::secretKey()) {
			if ($row && substr($action, -7) === '_DELETE') {
				$this->deleteRow($row['rowid']);
			}

			return '';
		}
		try {
			if (!$this->lock($row['rowid'])) {
				return '';
			}
		} catch (OrboniBusy $e) {
			return $langs->transnoentitiesnoconv('OrboniRefuseBusy');
		}
		$row = $this->record($row['rowid']);
		if (self::unfinished($row)) {
			return $langs->transnoentitiesnoconv('OrboniRefuseMoving');
		}

		$client = self::client();
		$read = array();
		foreach (array_slice($row['sessions'], -self::PAGES_READ) as $sid) {
			$state = isset($row['states'][$sid]) ? (string) $row['states'][$sid] : '';
			if (strpos($state, 'complete:') === 0) {
				continue;
			}
			try {
				$read[$sid] = $client->getSession($sid);
				$state = self::stateOf($read[$sid]);
			} catch (OrboniApiError $e) {
				// The merchant cancels it knowingly: a page that cannot be read now does not stop it.
				if (!$e->notFound()) {
					$read[$sid] = $e;
				}
				continue;
			}
			list($status, $payment) = self::split($state);
			$notRecorded = $state === 'complete:paid' && (!isset($row['states'][$sid]) || $row['states'][$sid] !== $state);
			if ($payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || $notRecorded) {
				return $langs->transnoentitiesnoconv('OrboniRefuseMoving');
			}
		}

		$deleting = substr($action, -7) === '_DELETE';
		$now = time();
		foreach ($read as $sid => $session) {
			if ($session instanceof OrboniApiError) {
				$this->notClosed($row, $sid, $session, $deleting);
				continue;
			}
			$status = isset($session['status']) ? (string) $session['status'] : '';
			$late = $status === 'expired' && empty($session['closed_at'])
				&& (int) (isset($session['expires_at']) ? $session['expires_at'] : 0) > $now - self::LATE_HOURS * 3600;
			if ($status !== 'open' && !$late) {
				continue;
			}
			try {
				$closed = $client->expireSession($sid);
			} catch (OrboniApiError $e) {
				if (!$e->notFound()) {
					$this->notClosed($row, $sid, $e, $deleting);
				}
				continue;
			}
			if (isset($closed['status']) && $closed['status'] === 'expired') {
				// Paid meanwhile, it stays paid: the webhook or a read-back says so on the document.
				if ($deleting) {
					self::debug($this->label($row).': deleted, its page '.$sid.' closed at Orboni.');
				} else {
					$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePageClosed', $sid));
				}
			}
		}
		if ($deleting) {
			$this->deleteRow($row['rowid']);
		}

		return '';
	}

	/**
	 * @param array<string,mixed> $row      Row
	 * @param string              $sid      Session id
	 * @param OrboniApiError      $error    Why
	 * @param bool                $deleting The document is being deleted
	 * @return void
	 */
	private function notClosed(array $row, $sid, OrboniApiError $error, $deleting)
	{
		global $langs;

		self::logError($this->label($row).': '.($deleting ? 'deleted' : 'cancelled').', but session '.$sid.' could not be closed: '.$error->describe());
		if (!$deleting) {
			$this->note($row, $langs->transnoentitiesnoconv('OrboniNotePageNotClosed', $sid));
		}
	}

	/**
	 * A document deleted takes its row with it.
	 *
	 * @param int $rowid Row id
	 * @return void
	 */
	public function deleteRow($rowid)
	{
		if (!$this->db->query('DELETE FROM '.MAIN_DB_PREFIX.self::TABLE.' WHERE rowid = '.((int) $rowid))) {
			throw new RuntimeException('The payment row could not be deleted: '.$this->db->lasterror());
		}
	}
}
