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
 * \file    orboni/public/return.php
 * \ingroup orboni
 * \brief   Back from Orboni's page: `action` "return" once paid (or to pay later), "cancel" from its back
 *          link. The page is read back from Orboni and applied before the customer is told anything.
 *
 * Open to the customer, who is not signed in: the address carries the document's row and its random
 * token, and the session's id, which is only taken when it is one of that document's pages.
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
 * @var Translate $langs
 */

if (!isModEnabled('orboni')) {
	http_response_code(404);
	print 'Not found';
	exit;
}

require_once __DIR__.'/../class/orbonicheckout.class.php';
require_once __DIR__.'/../lib/orboni.lib.php';
$langs->loadLangs(array('main', 'bills', 'orders', 'orboni@orboni'));

header('X-Robots-Tag: noindex, nofollow');

$checkout = new OrboniCheckout($db);
$row = $checkout->tokenOk(GETPOST('o', 'aZ09'), GETPOST('k', 'aZ09'));
if (!$row) {
	orboniRespond('invalid');
	exit;
}

$action = GETPOST('action', 'aZ09') === 'cancel' ? 'cancel' : 'return';
$session = GETPOST('session', 'aZ09');
$sid = preg_match(OrboniApi::SESSION_ID, (string) $session) ? (string) $session : '';

list($kind, $url) = $checkout->onReturn($row, $sid, $action);

$doc = $checkout->payments->document($row);
$source = $row['element'] === 'facture' ? 'invoice' : 'order';
$payLink = OrboniCheckout::uniqueKeys() ? OrboniCheckout::payLink($source, $doc ? (string) $doc->ref : (string) $row['ref']) : '';
orboniRespond($kind, $url, $payLink, OrboniCheckout::backLink($row, 'return', $sid !== '' ? $sid : (string) $row['session_id']));

$db->close();
