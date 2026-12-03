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
 * \file    orboni/public/webhook.php
 * \ingroup orboni
 * \brief   Orboni's webhook: the event names a session, which is read back from Orboni and applied.
 *
 * 200 when taken (`received`, `duplicate`, `ignored`); 400 for a bad signature or body; 503 when it could
 * not be applied now (busy, Orboni not answering, a step that failed), so Orboni sends it again. Nothing
 * is taken from the event but the session's id: its state is read from Orboni's API.
 */

if (!defined('NOLOGIN')) {
	define('NOLOGIN', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}
if (!defined('NOIPCHECK')) {
	define('NOIPCHECK', '1');
}
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
}
if (!defined('NOSESSION')) {
	define('NOSESSION', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
$entity = !empty($_GET['e']) ? (int) $_GET['e'] : 1;
if (!defined('DOLENTITY')) {
	define('DOLENTITY', $entity > 0 ? $entity : 1);
}

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

/**
 * @var Conf $conf
 * @var DoliDB $db
 */

/**
 * @param int    $code   HTTP status
 * @param string $status What became of the event
 * @return void
 */
function orboniWebhookAnswer($code, $status)
{
	global $db;

	http_response_code($code);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	print json_encode(array('status' => $status));
	if (is_object($db)) {
		$db->close();
	}
	exit;
}

if (empty($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
	header('Allow: POST');
	orboniWebhookAnswer(405, 'method_not_allowed');
}
if (!isModEnabled('orboni')) {
	orboniWebhookAnswer(503, 'not_configured');
}

require_once __DIR__.'/../class/orbonipayments.class.php';
require_once __DIR__.'/../class/orbonisignature.class.php';

$secret = OrboniPayments::webhookSecret();
if (!$secret) {
	OrboniPayments::logError('A webhook arrived, but the Orboni settings have no webhook signing secret: it was not read.');
	orboniWebhookAnswer(503, 'not_configured');
}

$body = (string) file_get_contents('php://input');
$header = isset($_SERVER['HTTP_WEBHOOK_SIGNATURE']) ? (string) $_SERVER['HTTP_WEBHOOK_SIGNATURE'] : '';
if (!OrboniSignature::verify($secret, $body, $header)) {
	orboniWebhookAnswer(400, 'bad_signature');
}

$event = json_decode($body, true);
$data = (is_array($event) && isset($event['data']) && is_array($event['data'])) ? $event['data'] : null;
$session = ($data && isset($data['object']) && is_array($data['object'])) ? $data['object'] : null;
if (!$session || !isset($event['type']) || !is_string($event['type']) || !isset($event['id']) || !is_string($event['id'])) {
	orboniWebhookAnswer(400, 'bad_body');
}

$eventType = $event['type'];
$eventId = $event['id'];
$sid = isset($session['id']) ? $session['id'] : null;
if (strpos($eventType, 'checkout.session.') !== 0 || !is_string($sid) || !preg_match(OrboniApi::SESSION_ID, $sid)) {
	orboniWebhookAnswer(200, 'ignored');
}

$metadata = (isset($session['metadata']) && is_array($session['metadata'])) ? $session['metadata'] : array();
$object = isset($metadata['dolibarr_object']) ? (string) $metadata['dolibarr_object'] : '';
$payments = new OrboniPayments($db);
$row = null;
if (preg_match('/^(invoice|order):(\d{1,18})$/', $object, $m)) {
	$row = $payments->rowFor($m[1] === 'invoice' ? 'facture' : 'commande', (int) $m[2]);
}
if (!$row || !isset($metadata['dolibarr_site']) || (string) $metadata['dolibarr_site'] !== (string) $row['site_key']) {
	// Another site's, or not made by this module: several may share one Orboni project, and another
	// Dolibarr has its own invoice of the same number.
	OrboniPayments::debug('Webhook '.$eventId.': session '.$sid.' is not this site\'s; ignored.');
	orboniWebhookAnswer(200, 'ignored');
}
if (!in_array($sid, $row['sessions'], true)) {
	OrboniPayments::logError('Webhook '.$eventId.': session '.$sid.' is not one of '.$payments->label($row).'\'s; ignored.');
	orboniWebhookAnswer(200, 'ignored');
}

list($status, $read) = $payments->sync($row['rowid'], $sid, $eventType, $eventId);
if ($status === 'applied') {
	orboniWebhookAnswer(200, 'received');
}
if ($status === 'duplicate') {
	orboniWebhookAnswer(200, 'duplicate');
}
if ($status === 'none' || $status === 'gone') {
	orboniWebhookAnswer(200, 'ignored');
}
orboniWebhookAnswer(503, $status);
