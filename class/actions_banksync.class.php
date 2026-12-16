<?php
/* Copyright (C) 2026 Zimcoding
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
 */

/**
 * Hooks for the BankSync module.
 *
 * Adds a checkmark column to the standard bank transaction list
 * (compta/bank/bankentries_list.php) showing which bank entries were
 * verified by BankSync (a verified BankSync line matched to the payment
 * that created the bank entry).
 */
class ActionsBanksync
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Error message
	 */
	public $error = '';

	/**
	 * @var string[] Error messages
	 */
	public $errors = array();

	/**
	 * @var array Hook results
	 */
	public $results = array();

	/**
	 * @var string Hook output to print
	 */
	public $resprints = '';


	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Add the BankSync column header to the bank transaction list.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param mixed               $object     Current object
	 * @param string              $action     Current action
	 * @return int  <0 if KO, 0 if OK
	 */
	public function printFieldListTitle($parameters, &$object, &$action)
	{
		global $langs;

		if (in_array('banktransactionlist', explode(':', (string) $parameters['context']))) {
			$langs->loadLangs(array('banksync@banksync'));
			$this->resprints = '<th class="center nowraponall">'.dol_escape_htmltag($langs->trans("BankSyncCheckmarkCol")).'</th>';
		}

		return 0;
	}

	/**
	 * Print the checkmark cell for each bank entry of the transaction list.
	 *
	 * @param array<string,mixed> $parameters Hook parameters (obj = bank entry row, i = row index)
	 * @param mixed               $object     Current object
	 * @param string              $action     Current action
	 * @return int  <0 if KO, 0 if OK
	 */
	public function printFieldListValue($parameters, &$object, &$action)
	{
		global $langs, $conf;

		if (!in_array('banktransactionlist', explode(':', (string) $parameters['context']))) {
			return 0;
		}
		$langs->loadLangs(array('banksync@banksync'));

		$obj = $parameters['obj'];
		$entryId = (int) $obj->rowid;

		// A bank entry was verified by BankSync when it is linked to a payment
		// that a verified BankSync line was matched to (match_label = payment_<id>).
		static $cache = array();
		if (!array_key_exists($entryId, $cache)) {
			$verified = false;
			$sql = "SELECT l.rowid FROM ".MAIN_DB_PREFIX."bank_url as bu";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."banksync_line as l ON l.match_label = CONCAT('payment_', bu.url_id) AND l.status = 'verified' AND l.entity = ".((int) $conf->entity);
			$sql .= " WHERE bu.fk_bank = ".$entryId." AND bu.type IN ('payment', 'payment_supplier')";
			$resql = $this->db->query($sql);
			if ($resql) {
				$verified = ($this->db->num_rows($resql) > 0);
				$this->db->free($resql);
			}
			$cache[$entryId] = $verified;
		}

		if ($cache[$entryId]) {
			$this->resprints = '<td class="center"><span class="badge badge-success" title="'.dol_escape_htmltag($langs->trans("BankSyncVerifiedMark")).'">&#10003;</span></td>';
		} else {
			$this->resprints = '<td></td>';
		}
		if (empty($parameters['i'])) {
			$parameters['totalarray']['nbfield']++;
		}

		return 0;
	}
}
