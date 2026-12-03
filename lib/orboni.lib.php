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
 * \file    orboni/lib/orboni.lib.php
 * \ingroup orboni
 * \brief   The settings page's tabs, and the short pages a customer sees.
 */

/**
 * @return array<int,array<int,string>>
 */
function orboniAdminPrepareHead()
{
	global $langs;

	$langs->load('orboni@orboni');
	$head = array();
	$head[0][0] = dol_buildpath('/orboni/admin/setup.php', 1);
	$head[0][1] = $langs->trans('Settings');
	$head[0][2] = 'settings';

	return $head;
}

/**
 * The texts of the pages a customer may see, by kind: title, text, whether the action is to pay again
 * ("pay"), to check again ("check") or none, and the HTTP status.
 *
 * @return array<string,array{0:string,1:string,2:string,3:string,4:int}>
 */
function orboniPages()
{
	return array(
		'invalid' => array('OrboniPageInvalidTitle', 'OrboniPageInvalid', '', '', 404),
		'closed' => array('OrboniPageNothingTitle', 'OrboniPageClosed', '', '', 200),
		'amount' => array('OrboniPageNothingTitle', 'OrboniPageAmount', '', '', 200),
		'currency' => array('OrboniPageNotAvailableTitle', 'OrboniPageCurrency', '', '', 200),
		'minimum_usd' => array('OrboniPageNotAvailableTitle', 'OrboniPageMinimumUsd', '', '', 200),
		'minimum' => array('OrboniPageNotAvailableTitle', 'OrboniPageMinimum', '', '', 200),
		'maximum' => array('OrboniPageNotAvailableTitle', 'OrboniPageMaximum', '', '', 200),
		'unavailable' => array('OrboniPageUnavailableTitle', 'OrboniPageUnavailable', 'pay', 'OrboniTryAgain', 503),
		'busy' => array('OrboniPageBusyTitle', 'OrboniPageBusy', 'pay', 'OrboniTryAgain', 200),
		'moving' => array('OrboniPageMovingTitle', 'OrboniPageMoving', '', '', 200),
		'received' => array('OrboniPageReceivedTitle', 'OrboniPageReceived', '', '', 200),
		'paid' => array('OrboniPageReceivedTitle', 'OrboniPagePaid', '', '', 200),
		'arrived' => array('OrboniPageReceivedTitle', 'OrboniPageArrived', '', '', 200),
		'part_paid' => array('OrboniPagePartPaidTitle', 'OrboniPagePartPaid', '', '', 200),
		'expired' => array('OrboniPageExpiredTitle', 'OrboniPageExpired', 'pay', 'OrboniPayAgain', 200),
		'checking' => array('OrboniPageCheckingTitle', 'OrboniPageChecking', 'check', 'OrboniCheckAgain', 200),
	);
}

/**
 * The answer to the customer's browser: a redirect, or a short page in plain words.
 *
 * @param string $kind     Kind of page
 * @param string $url      Where a redirect goes
 * @param string $payLink  This module's pay link for the document, if known
 * @param string $checkUrl The way back, to check again, if known
 * @return void
 */
function orboniRespond($kind, $url = '', $payLink = '', $checkUrl = '')
{
	global $conf, $langs, $mysoc, $dolibarr_main_url_root;

	if ($kind === 'redirect' && preg_match('#^https?://#i', (string) $url)) {
		header('Cache-Control: no-store');
		header('Location: '.$url, true, 302);

		return;
	}

	$langs->loadLangs(array('main', 'orboni@orboni'));
	$pages = orboniPages();
	$page = isset($pages[$kind]) ? $pages[$kind] : $pages['unavailable'];
	$seller = (is_object($mysoc) && !empty($mysoc->name)) ? $mysoc->name : $langs->transnoentitiesnoconv('OrboniTheSeller');
	$currency = isset($conf->currency) ? $conf->currency : '';
	$text = $langs->transnoentitiesnoconv($page[1], $kind === 'currency' ? $currency : $seller, $seller, $seller);
	$action = '';
	if ($page[2] === 'pay' && $payLink !== '') {
		$action = $payLink;
	} elseif ($page[2] === 'check' && $checkUrl !== '') {
		$action = $checkUrl;
	}

	http_response_code($page[4]);
	header('Cache-Control: no-store');
	header('Referrer-Policy: no-referrer');

	$conf->dol_hide_topmenu = 1;
	$conf->dol_hide_leftmenu = 1;
	llxHeader('', $langs->transnoentitiesnoconv($page[0]), '', '', 0, 0, '', '', '', 'onlinepaymentbody', '<div>');

	print '<span id="dolpaymentspan"></span>'."\n";
	print '<div id="dolpaymentdiv" class="center">'."\n";

	// The company's logo, as Dolibarr's own payment pages show it.
	$logosmall = is_object($mysoc) ? $mysoc->logo_small : '';
	$logo = is_object($mysoc) ? $mysoc->logo : '';
	if (getDolGlobalString('ONLINE_PAYMENT_LOGO')) {
		$logosmall = getDolGlobalString('ONLINE_PAYMENT_LOGO');
	}
	$urllogo = '';
	if (!empty($logosmall) && is_readable($conf->mycompany->dir_output.'/logos/thumbs/'.$logosmall)) {
		$urllogo = DOL_URL_ROOT.'/viewimage.php?modulepart=mycompany&amp;entity='.((int) $conf->entity).'&amp;file='.urlencode('logos/thumbs/'.$logosmall);
	} elseif (!empty($logo) && is_readable($conf->mycompany->dir_output.'/logos/'.$logo)) {
		$urllogo = DOL_URL_ROOT.'/viewimage.php?modulepart=mycompany&amp;entity='.((int) $conf->entity).'&amp;file='.urlencode('logos/'.$logo);
	}
	if ($urllogo) {
		print '<div class="backgreypublicpayment"><div class="logopublicpayment"><img id="dolpaymentlogo" src="'.$urllogo.'" alt=""></div></div>'."\n";
	}

	print '<br><br>'."\n";
	print '<div id="orboni-page" data-kind="'.dol_escape_htmltag($kind).'">'."\n";
	print '<div class="size15x"><strong>'.dol_escape_htmltag($langs->transnoentitiesnoconv($page[0])).'</strong></div><br>'."\n";
	print '<div class="orboni-text">'.dol_escape_htmltag($text).'</div><br>'."\n";
	if ($action !== '') {
		print '<div class="center"><a class="butAction" id="orboni-action" href="'.dol_escape_htmltag($action).'">'.dol_escape_htmltag($langs->transnoentitiesnoconv($page[3])).'</a></div>'."\n";
	}
	print '</div>'."\n";
	print '</div>'."\n";

	require_once DOL_DOCUMENT_ROOT.'/core/lib/payments.lib.php';
	if (is_readable(DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php')) {
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
	}
	if (function_exists('htmlPrintOnlineFooter')) {
		htmlPrintOnlineFooter($mysoc, $langs);
	} elseif (function_exists('htmlPrintOnlinePaymentFooter')) {
		htmlPrintOnlinePaymentFooter($mysoc, $langs);
	}
	llxFooter('', 'public');
}

/**
 * A whole number from the request, on every Dolibarr version (GETPOSTINT is there from 20).
 *
 * @param string $name Field
 * @return int
 */
function orboniPostInt($name)
{
	return (int) GETPOST($name, 'alpha');
}
