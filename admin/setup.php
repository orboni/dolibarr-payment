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
 * \file    orboni/admin/setup.php
 * \ingroup orboni
 * \brief   The Orboni settings: the secret key, the webhook, the bank account and the user payments are
 *          recorded as. A key or a secret saved is never shown again: an empty field keeps it.
 */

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
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../class/orbonicheckout.class.php';
require_once __DIR__.'/../lib/orboni.lib.php';

$langs->loadLangs(array('admin', 'banks', 'bills', 'orboni@orboni'));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

// Every action here changes a setting: only from this page's own forms, a POST with the session's token,
// whatever Dolibarr's own CSRF check (MAIN_SECURITY_CSRF_WITH_TOKEN) covers. Its level 2, the default before
// Dolibarr 24, lets through a GET whose action does not start with one of its words, so a link on another
// site could forget the key or change every payment link's key.
if ($action !== '') {
	$sent = (string) GETPOST('token', 'alpha');
	$expected = (string) currentToken();
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $sent === '' || $expected === '' || !hash_equals($expected, $sent)) {
		setEventMessages($langs->trans('SecurityTokenHasExpiredSoActionHasBeenCanceledPleaseRetry'), null, 'warnings');
		dol_syslog('Orboni settings: action '.$action.' refused, not a POST of this page with its token', LOG_WARNING);
		$action = '';
	}
}

/*
 * Actions
 */

if ($action === 'save') {
	$error = 0;
	$key = trim((string) GETPOST('ORBONI_SECRET_KEY', 'alphanohtml'));
	$secret = trim((string) GETPOST('ORBONI_WEBHOOK_SECRET', 'alphanohtml'));

	if ($key !== '') {
		if (!preg_match(OrboniApi::SECRET_KEY, $key)) {
			setEventMessages($langs->trans('OrboniErrorKeyFormat'), null, 'errors');
			$error++;
		} else {
			try {
				$client = new OrboniApi($key, getDolGlobalString('ORBONI_API_URL'));
				$client->checkKey();
			} catch (OrboniApiError $e) {
				if ($e->status == 401 || $e->status == 403 || $e->type === 'authentication_error') {
					setEventMessages($langs->trans('OrboniErrorKeyRefused'), null, 'errors');
					$error++;
				} else {
					// Orboni not reached now: the key is saved, and checked by the first payment.
					setEventMessages($langs->trans('OrboniWarningKeyNotChecked', $e->getMessage()), null, 'warnings');
				}
			}
		}
	}
	if ($secret !== '' && !preg_match(OrboniApi::WEBHOOK_SECRET, $secret)) {
		setEventMessages($langs->trans('OrboniErrorSecretFormat'), null, 'errors');
		$error++;
	}

	$bank = orboniPostInt('ORBONI_BANK_ACCOUNT');
	$actingId = orboniPostInt('ORBONI_USER_FOR_ACTIONS');
	if ($actingId <= 0) {
		$actingId = (int) $user->id;
	}
	if (isModEnabled('banque') && $bank <= 0) {
		setEventMessages($langs->trans('OrboniErrorBankAccount'), null, 'errors');
		$error++;
	}

	if (!$error) {
		$db->begin();
		$result = 1;
		if ($key !== '') {
			$result = min($result, dolibarr_set_const($db, 'ORBONI_SECRET_KEY', $key, 'chaine', 0, '', $conf->entity));
		}
		if ($secret !== '') {
			$result = min($result, dolibarr_set_const($db, 'ORBONI_WEBHOOK_SECRET', $secret, 'chaine', 0, '', $conf->entity));
		}
		$result = min($result, dolibarr_set_const($db, 'ORBONI_BANK_ACCOUNT', (string) max(0, $bank), 'chaine', 0, '', $conf->entity));
		$result = min($result, dolibarr_set_const($db, 'ORBONI_USER_FOR_ACTIONS', (string) $actingId, 'chaine', 0, '', $conf->entity));
		$result = min($result, dolibarr_set_const($db, 'ORBONI_DEBUG_LOG', GETPOST('ORBONI_DEBUG_LOG', 'alpha') ? '1' : '0', 'chaine', 0, '', $conf->entity));
		if ($result > 0) {
			$db->commit();
			setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		} else {
			$db->rollback();
			setEventMessages($langs->trans('Error'), null, 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'forgetkey') {
	dolibarr_del_const($db, 'ORBONI_SECRET_KEY', $conf->entity);
	setEventMessages($langs->trans('OrboniKeyForgotten'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'maketoken' && getDolGlobalString('PAYMENT_SECURITY_TOKEN') === '') {
	// As Dolibarr's own online payment setup makes one.
	dolibarr_set_const($db, 'PAYMENT_SECURITY_TOKEN', bin2hex(random_bytes(12)), 'chaine', 0, '', $conf->entity);
	setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

if ($action === 'uniquekeys' && !OrboniCheckout::dolibarrAtLeast(24)) {
	dolibarr_set_const($db, 'PAYMENT_SECURITY_TOKEN_UNIQUE', '1', 'chaine', 0, '', $conf->entity);
	setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$form = new Form($db);
$title = $langs->trans('OrboniSetup');
if (empty($_SESSION['mainmenu'])) {
	// Opened straight after signing in: the menu of the setup pages (Dolibarr 17 warns without one).
	$_SESSION['mainmenu'] = 'home';
}
llxHeader('', $title);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

$head = orboniAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', '', -1, 'orboni@orboni');

print '<span class="opacitymedium">'.$langs->trans('OrboniSetupIntro').'</span><br><br>';

// What is missing, first.
$notes = array();
$key = OrboniPayments::secretKey();
if ($key === '') {
	$notes[] = array('warning', $langs->trans('OrboniNoteNoKey'), '');
}
if (OrboniPayments::webhookSecret() === '') {
	$notes[] = array('warning', $langs->trans('OrboniNoteNoSecret'), '');
}
if (getDolGlobalString('PAYMENT_SECURITY_TOKEN') === '') {
	$notes[] = array('warning', $langs->trans('OrboniNoteNoToken'), 'maketoken');
} elseif (!OrboniCheckout::uniqueKeys()) {
	$notes[] = array('warning', $langs->trans('OrboniNoteNotUnique'), 'uniquekeys');
}
if (!OrboniMoney::supports($conf->currency)) {
	$notes[] = array('warning', $langs->trans('OrboniNoteCurrency', $conf->currency), '');
}
if (isModEnabled('banque') && getDolGlobalInt('ORBONI_BANK_ACCOUNT') <= 0) {
	$notes[] = array('warning', $langs->trans('OrboniNoteNoBank'), '');
}
if (!isModEnabled('cron')) {
	$notes[] = array('warning', $langs->trans('OrboniNoteNoCron'), '');
}
foreach ($notes as $note) {
	print '<div class="'.$note[0].'">'.dol_escape_htmltag($note[1]);
	if ($note[2] !== '') {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block marginleftonly">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="'.$note[2].'">';
		print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans($note[2] === 'maketoken' ? 'OrboniMakeToken' : 'OrboniTurnOnUnique')).'">';
		print '</form>';
	}
	print '</div>';
}

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" autocomplete="off">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefield">'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';

// The secret key: never printed back.
print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans('OrboniSecretKey').'</td><td>';
print '<input type="password" name="ORBONI_SECRET_KEY" id="ORBONI_SECRET_KEY" class="minwidth300" value="" autocomplete="new-password" placeholder="'.dol_escape_htmltag($key !== '' ? $langs->trans('OrboniSavedKeepEmpty') : 'sk_live_… / sk_test_…').'">';
if ($key !== '') {
	print ' <span class="badge badge-status4" id="orboni-key-mode">'.dol_escape_htmltag($langs->trans(strpos($key, 'sk_test_') === 0 ? 'OrboniTestKeySaved' : 'OrboniLiveKeySaved')).'</span>';
}
print '<br><span class="opacitymedium">'.$langs->trans('OrboniSecretKeyHelp').'</span>';
print '</td></tr>';

// The webhook: its address here, its signing secret never printed back.
$webhookUrl = OrboniPayments::publicUrl('webhook.php');
print '<tr class="oddeven"><td>'.$langs->trans('OrboniWebhookUrl').'</td><td>';
print '<input type="text" readonly class="minwidth500 quatrevingtpercent" id="orboni-webhook-url" value="'.dol_escape_htmltag($webhookUrl).'">';
print '<br><span class="opacitymedium">'.$langs->trans('OrboniWebhookUrlHelp').'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('OrboniWebhookSecret').'</td><td>';
print '<input type="password" name="ORBONI_WEBHOOK_SECRET" id="ORBONI_WEBHOOK_SECRET" class="minwidth300" value="" autocomplete="new-password" placeholder="'.dol_escape_htmltag(OrboniPayments::webhookSecret() !== '' ? $langs->trans('OrboniSavedKeepEmpty') : 'whsec_…').'">';
print '<br><span class="opacitymedium">'.$langs->trans('OrboniWebhookSecretHelp').'</span>';
print '</td></tr>';

// The bank account payments are recorded on.
print '<tr class="oddeven"><td'.(isModEnabled('banque') ? ' class="fieldrequired"' : '').'>'.$langs->trans('OrboniBankAccount').'</td><td>';
if (isModEnabled('banque')) {
	print $form->select_comptes(getDolGlobalInt('ORBONI_BANK_ACCOUNT'), 'ORBONI_BANK_ACCOUNT', 0, '', 1, '', 0, 'minwidth300', 1);
	print '<br><span class="opacitymedium">'.$langs->trans('OrboniBankAccountHelp').'</span>';
} else {
	print '<span class="opacitymedium">'.$langs->trans('OrboniBankModuleOff').'</span>';
}
print '</td></tr>';

// The user payments and events are recorded as.
print '<tr class="oddeven"><td>'.$langs->trans('OrboniUserForActions').'</td><td>';
print $form->select_dolusers(getDolGlobalInt('ORBONI_USER_FOR_ACTIONS') > 0 ? getDolGlobalInt('ORBONI_USER_FOR_ACTIONS') : $user->id, 'ORBONI_USER_FOR_ACTIONS', 0, null, 0, '', '', '0', 0, 0, '', 0, '', 'minwidth300');
print '<br><span class="opacitymedium">'.$langs->trans('OrboniUserForActionsHelp').'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans('OrboniDebugLog').'</td><td>';
print '<input type="checkbox" name="ORBONI_DEBUG_LOG" id="ORBONI_DEBUG_LOG" value="1"'.(getDolGlobalInt('ORBONI_DEBUG_LOG') ? ' checked' : '').'>';
print ' <label for="ORBONI_DEBUG_LOG" class="opacitymedium">'.$langs->trans('OrboniDebugLogHelp', dol_escape_htmltag(OrboniPayments::logDir().'/orboni.log')).'</label>';
print '</td></tr>';

print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"></div>';
print '</form>';

if ($key !== '') {
	print '<div class="right"><form method="POST" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="forgetkey">';
	print '<input type="submit" class="button button-cancel smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('OrboniForgetKey')).'">';
	print '</form></div>';
}

// The last errors of the module's own log, where a payment that could not be recorded is said.
$logFile = OrboniPayments::logDir().'/orboni.log';
$errors = array();
if (is_readable($logFile)) {
	$lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	if (is_array($lines)) {
		foreach (array_reverse($lines) as $line) {
			if (strpos($line, ' ERROR ') !== false) {
				$errors[] = $line;
				if (count($errors) >= 20) {
					break;
				}
			}
		}
	}
}
print '<br>';
print load_fiche_titre($langs->trans('OrboniLastErrors'), '', '');
if ($errors) {
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent" id="orboni-errors">';
	foreach ($errors as $line) {
		print '<tr class="oddeven"><td class="small">'.dol_escape_htmltag($line).'</td></tr>';
	}
	print '</table></div>';
} else {
	print '<span class="opacitymedium" id="orboni-errors-none">'.$langs->trans('OrboniNoErrors').'</span>';
}

print dol_get_fiche_end();

llxFooter();
$db->close();
