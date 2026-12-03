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
 * \file    orboni/core/triggers/interface_99_modOrboni_OrboniTriggers.class.php
 * \ingroup orboni
 * \brief   An invoice or order cancelled, set back to draft or deleted: its Orboni pages follow.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Refused while a payment is on its way, has arrived and is not recorded yet, or is being recorded: the
 * money would come and be recorded nowhere. Otherwise the document's pages that can still be paid are
 * closed at Orboni. Runs inside Dolibarr's own transaction, so a refusal undoes the whole change.
 */
class InterfaceOrboniTriggers extends DolibarrTriggers
{
	/** The events that stop a document waiting for its money. */
	const ACTIONS = array('BILL_CANCEL', 'BILL_UNVALIDATE', 'BILL_DELETE', 'ORDER_CANCEL', 'ORDER_UNVALIDATE', 'ORDER_DELETE');

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'interface';
		$this->description = 'Orboni: closes the payment pages of a cancelled or deleted invoice or order.';
		$this->version = '1.0.1';
		$this->picto = 'orboni@orboni';
	}

	/**
	 * @param string       $action Event code
	 * @param CommonObject $object The invoice or order
	 * @param User         $user   Who did it
	 * @param Translate    $langs  Languages
	 * @param Conf         $conf   Configuration
	 * @return int <0 to refuse, 0 when nothing was done, >0 when done
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('orboni') || !in_array($action, self::ACTIONS, true) || !is_object($object) || empty($object->id)) {
			return 0;
		}
		require_once __DIR__.'/../../class/orbonipayments.class.php';
		if (OrboniPayments::$applying > 0) {
			// This module's own change, while it records or takes back a payment.
			return 0;
		}
		$element = strpos($action, 'BILL_') === 0 ? 'facture' : 'commande';
		if ($object->element !== $element) {
			return 0;
		}

		$payments = new OrboniPayments($this->db);
		try {
			$refusal = $payments->onDocumentChange($object, $action);
		} catch (Throwable $e) {
			// The merchant's change goes on: what could not be done is in the log.
			OrboniPayments::logError(($element === 'facture' ? 'Invoice ' : 'Order ').$object->ref.': '.$action.' went on, but its pages could not be followed: '.$e->getMessage());

			return 0;
		}
		if ($refusal !== '') {
			$this->error = $refusal;
			$this->errors[] = $refusal;
			dol_syslog('Orboni: '.$action.' of '.$object->ref.' refused: '.$refusal, LOG_WARNING);

			return -1;
		}

		return 1;
	}
}
