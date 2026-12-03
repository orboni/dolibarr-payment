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
 * \defgroup orboni Orboni
 * \brief    Crypto payments for invoices and orders through Orboni.
 *
 * \file    orboni/core/modules/modOrboni.class.php
 * \ingroup orboni
 * \brief   The module's descriptor.
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Orboni: customers pay invoices and orders in crypto from Dolibarr's online payment page.
 */
class modOrboni extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		// The first of 210390 to 210399, free on https://wiki.dolibarr.org/index.php/List_of_modules_id: to be
		// reserved there for Orboni before the first release.
		$this->numero = 210390;
		$this->rights_class = 'orboni';
		$this->family = 'interface';
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'ModuleOrboniDesc';
		$this->descriptionlong = 'ModuleOrboniDescLong';
		$this->editor_name = 'Orboni';
		$this->editor_url = 'https://orboni.com';
		// Keep in step with OrboniApi::version().
		$this->version = '1.0.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'orboni@orboni';

		$this->module_parts = array(
			'triggers' => 1,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array(
				'data' => array('newpayment', 'invoicecard', 'ordercard', 'invoicelist', 'orderlist'),
				'entity' => '0',
			),
			'moduleforexternal' => 0,
		);

		$this->dirs = array('/orboni');
		$this->config_page_url = array('setup.php@orboni');

		$this->hidden = false;
		// Invoices to record payments on, and the agenda for what happens to each payment.
		$this->depends = array('modFacture', 'modAgenda');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('orboni@orboni');
		$this->phpmin = array(7, 1);
		// getValidPayment, the hook that adds a payment method to Dolibarr's online payment page, is there from 17.
		$this->need_dolibarr_version = array(17, 0);
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		$this->const = array();

		if (!isset($conf->orboni) || !isset($conf->orboni->enabled)) {
			$conf->orboni = new stdClass();
			$conf->orboni->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		// Every five minutes: the documents with a read-back due. Dolibarr's scheduled jobs must run
		// (the Scheduled jobs module, and its cron entry or a call of its URL).
		$this->cronjobs = array(
			0 => array(
				'label' => 'OrboniReadBacks',
				'jobtype' => 'method',
				'class' => '/orboni/class/orbonipayments.class.php',
				'objectname' => 'OrboniPayments',
				'method' => 'checkDue',
				'parameters' => '',
				'comment' => 'OrboniReadBacksComment',
				'frequency' => 5,
				'unitfrequency' => 60,
				'status' => 1,
				'test' => 'isModEnabled("orboni")',
				'priority' => 50,
			),
		);

		$this->rights = array();
		$this->menu = array();
	}

	/**
	 * Switched on: its table, the payment type "Crypto (Orboni)", its scheduled job.
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/orboni/sql/');
		if ($result < 0) {
			return -1;
		}

		$this->remove($options);

		return $this->_init(array(), $options);
	}

	/**
	 * Switched off: its hooks, trigger and scheduled job go; its settings, its table and its payment type
	 * stay, so the payments it recorded keep their type, and switching it on again goes on from there.
	 *
	 * @param string $options Options when disabling module ('', 'noboxes')
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
