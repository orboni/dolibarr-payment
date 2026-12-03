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
 * \file    orboni/class/actions_orboni.class.php
 * \ingroup orboni
 * \brief   Orboni among Dolibarr's online payment methods, and its button on the online payment page.
 */

require_once __DIR__.'/orbonicheckout.class.php';

/**
 * Dolibarr's hooks:
 *
 * - getValidPayment: Orboni counts as an online payment method for invoices and orders, so Dolibarr
 *   offers their payment link (on the card from Dolibarr 20, in emails as __ONLINE_PAYMENT_URL__, on
 *   the PDF with PDF_SHOW_LINK_TO_ONLINE_PAYMENT) and opens its online payment page for them;
 * - doAddButton: "Pay with crypto" on that page, for an invoice or an order waiting for its money;
 * - formObjectOptions: before Dolibarr 20 the card shows the payment link only for PayPal, Stripe and
 *   Paybox, so this module shows it on the invoice and order cards itself.
 */
class ActionsOrboni
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var array<string,mixed> */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @param array<string,mixed> $parameters Hook parameters
	 * @return string[]
	 */
	private static function contexts(array $parameters)
	{
		return explode(':', isset($parameters['context']) ? (string) $parameters['context'] : '');
	}

	/**
	 * The document the online payment page is about, from its address.
	 *
	 * @return string invoice, order, or "" for any other
	 */
	private static function source()
	{
		$source = GETPOST('source', 'aZ09') ? GETPOST('source', 'aZ09') : GETPOST('s', 'aZ09');

		return isset(OrboniCheckout::SOURCES[$source]) ? $source : '';
	}

	/**
	 * Orboni, an online payment method for invoices and orders, once its settings are done.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param object              $object     Not used
	 * @param string              $action     Not used
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function getValidPayment($parameters, &$object, &$action, $hookmanager)
	{
		$this->results = array();
		$this->resprints = '';

		if (!OrboniCheckout::configured()) {
			return 0;
		}
		if (!empty($parameters['paymentmethod']) && $parameters['paymentmethod'] !== 'orboni') {
			return 0;
		}
		$contexts = self::contexts($parameters);
		$ours = array_intersect($contexts, array('invoicecard', 'ordercard', 'invoicelist', 'orderlist'));
		if (!$ours && !(in_array('newpayment', $contexts, true) && self::source() !== '')) {
			// A member's subscription, a donation, a contract line: not taken by Orboni.
			return 0;
		}
		if (in_array('ordercard', $contexts, true) && getDolGlobalString('ORDER_HIDE_ONLINE_PAYMENT_ON_ORDER')) {
			return 0;
		}

		$this->results['validpaymentmethod']['orboni'] = empty($parameters['mode']) ? 'valid' : array('label' => 'Orboni', 'status' => 'valid');

		return 0;
	}

	/**
	 * "Pay with crypto" on Dolibarr's online payment page, for a document waiting for its money whose
	 * link carries its own key.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param object              $object      The invoice or order
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function doAddButton($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs;

		$this->results = array();
		$this->resprints = '';

		if (!in_array('newpayment', self::contexts($parameters), true) || !OrboniCheckout::configured()) {
			return 0;
		}
		if (!empty($parameters['paymentmethod']) && $parameters['paymentmethod'] !== 'orboni') {
			return 0;
		}
		$source = self::source();
		if ($source === '' || !is_object($object) || empty($object->element) || $object->element !== OrboniCheckout::SOURCES[$source]) {
			return 0;
		}
		$ref = GETPOST('ref', 'alpha');
		if ((string) $object->ref !== $ref || !OrboniCheckout::keyOk($source, $ref, GETPOST('securekey', 'alpha'))) {
			return 0;
		}
		$checkout = new OrboniCheckout($this->db);
		if (!$checkout->payable($object) || !OrboniMoney::supports($conf->currency)) {
			return 0;
		}

		$langs->load('orboni@orboni');
		// Printed here: Dolibarr 17 to 19 print a hook's output only when it returns more than 0, and that
		// would hide the other methods' buttons.
		print '<div class="button buttonpayment" id="div_dopayment_orboni">';
		print '<a id="dopayment_orboni" class="nounderline" href="'.dol_escape_htmltag(OrboniCheckout::payLink($source, $ref)).'" rel="nofollow">';
		print '<span class="fa fa-coins"></span> '.dol_escape_htmltag($langs->trans('OrboniPayButton'));
		print '<br><span class="buttonpaymentsmall">'.dol_escape_htmltag($langs->trans('OrboniPayButtonCoins')).'</span>';
		print '</a></div>'."\n";

		return 0;
	}

	/**
	 * Before Dolibarr 20: the payment link on the invoice and order cards, as Dolibarr shows it there
	 * for its own online payment modules.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param object              $object      The invoice or order
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$this->results = array();
		$this->resprints = '';

		if (OrboniCheckout::dolibarrAtLeast(20) || !OrboniCheckout::configured() || !empty($action) || !is_object($object) || empty($object->id)) {
			return 0;
		}
		$contexts = self::contexts($parameters);
		if (in_array('invoicecard', $contexts, true) && $object->element === 'facture') {
			$source = 'invoice';
		} elseif (in_array('ordercard', $contexts, true) && $object->element === 'commande' && !getDolGlobalString('ORDER_HIDE_ONLINE_PAYMENT_ON_ORDER')) {
			$source = 'order';
		} else {
			return 0;
		}
		if (OrboniPayments::statusOf($object) === 0 || isModEnabled('paypal') || isModEnabled('stripe') || isModEnabled('paybox')) {
			// A draft has no link yet; with those modules on Dolibarr shows it itself.
			return 0;
		}

		require_once DOL_DOCUMENT_ROOT.'/core/lib/payments.lib.php';
		$langs->load('orboni@orboni');
		$this->resprints = '<tr><td class="titlefield">'.dol_escape_htmltag($langs->trans('OrboniPaymentLink')).'</td><td id="orboni-payment-link">'.showOnlinePaymentUrl($source, $object->ref).'</td></tr>'."\n";

		return 0;
	}
}
