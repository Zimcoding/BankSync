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


	/** Email collector operation code: Dolibarr only runs module operations whose code starts with "hook" */
	const OPERATION = 'hookBankSyncCoda';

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
	 * Add "Import CODA bank statement" to the operations of the email collector card.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param mixed               $object     Email collector
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0 = merge our results into the list
	 */
	public function addMoreActionsEmailCollector($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;
		$langs->load('banksync@banksync');
		$this->results = array(self::OPERATION => 'BankSyncCodaOperation');
		return 0;
	}

	/**
	 * Email collector operation: import the CODA attachments of a mail (CODA files or a zip of them).
	 *
	 * @param array<string,mixed> $parameters Hook parameters (from, subject, attachments...)
	 * @param mixed               $object     Email collector
	 * @param string              $action     Operation type
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0 = OK, -1 = error (the mail stays in the mailbox and is tried again)
	 */
	public function doCollectImapOneCollector($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if ($action !== self::OPERATION) {
			return 0;
		}
		$langs->load('banksync@banksync');
		require_once __DIR__.'/banksynccoda.class.php';

		// Only from the senders set in the BankSync setup (the bank, CodaBox, the accountant...)
		$from = strtolower(trim((string) (isset($parameters['from']) ? $parameters['from'] : '')));
		if (preg_match('/<([^>]+)>/', $from, $m)) {
			$from = trim($m[1]);
		}
		$allowed = false;
		foreach (explode(',', getDolGlobalString('BANKSYNC_CODA_SENDERS')) as $sender) {
			$sender = strtolower(trim($sender));
			if ($sender !== '' && ($from === $sender || ($sender[0] === '@' && substr($from, -strlen($sender)) === $sender))) {
				$allowed = true;
			}
		}
		if (!$allowed) {
			dol_syslog(__METHOD__.' CODA mail ignored, sender not allowed: '.$from, LOG_WARNING);
			$hookmanager->resPrint = 'BankSync: '.$langs->transnoentities('BankSyncCodaSenderRefused', $from);
			return 0;	// not an error: the mail is handled (moved) and not retried
		}

		$coda = new BankSyncCoda($this->db);
		$found = 0;
		$attachments = (isset($parameters['attachments']) ? $parameters['attachments'] : array());
		if (is_array($attachments) || $attachments instanceof Traversable) {
			foreach ($attachments as $key => $att) {
				if (is_object($att) && method_exists($att, 'getContent')) {
					$name = '';
					try {
						$name = (string) $att->getName();
					} catch (Throwable $e) {
						$name = '';
					}
					$content = (string) $att->getContent();
				} else {
					$name = (string) $key;
					$content = (string) $att;
				}
				if ($content === '' || !BankSyncCoda::isCoda($content)) {
					continue;
				}
				$found++;
				$coda->import($user, $content, 'mail: '.dol_sanitizeFileName(basename(str_replace('\\', '/', $name))));
			}
		}

		$summary = array_merge($coda->messages, $coda->errors);
		if (!$found) {
			$summary[] = $langs->transnoentities('BankSyncCodaNoAttachment');
		}
		dol_syslog(__METHOD__.' '.implode(' | ', $summary), empty($coda->errors) ? LOG_INFO : LOG_ERR);
		$hookmanager->resPrint = 'BankSync: '.implode(' | ', $summary);
		if (!empty($coda->errors)) {
			$this->error = implode(', ', $coda->errors);
			$this->errors = $coda->errors;
			return -1;
		}
		return 0;
	}

	/**
	 * Bank entry card and customer payment card: show the statement line this entry is linked to,
	 * or a button to pick it (bankpick.php).
	 *
	 * @param array       $parameters  Hook parameters
	 * @param object      $object      AccountLine (bankline) or Paiement (paymentcard)
	 * @param string      $action      Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;
		$contexts = explode(':', (string) $parameters['context']);
		if (!in_array('bankline', $contexts) && !in_array('paymentcard', $contexts)) {
			return 0;
		}
		if (!$user->hasRight('banksync', 'import', 'read')) {
			return 0;
		}
		$bankId = in_array('bankline', $contexts) ? (int) $object->id : (int) (isset($object->bank_line) ? $object->bank_line : 0);
		if ($bankId <= 0) {
			return 0;
		}
		$langs->load('banksync@banksync');
		$resql = $this->db->query("SELECT l.rowid, i.ref, i.statement_ref FROM ".MAIN_DB_PREFIX."banksync_line as l INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import WHERE l.fk_bank = ".((int) $bankId));
		$linked = $resql ? $this->db->fetch_object($resql) : null;
		$out = '<tr><td>BankSync</td><td>';
		if ($linked) {
			$out .= '<a href="'.dol_buildpath('/banksync/line.php', 1).'?lineid='.((int) $linked->rowid).'">'.$langs->trans("BankSyncLinkedToStatement", $linked->statement_ref != '' ? $linked->statement_ref : $linked->ref).'</a>';
		} else {
			$resql = $this->db->query("SELECT rappro FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".((int) $bankId));
			$b = $resql ? $this->db->fetch_object($resql) : null;
			if ($b && empty($b->rappro) && $user->hasRight('banksync', 'import', 'write')) {
				$out .= '<a class="butAction smallpaddingimp" style="margin: 0" href="'.dol_buildpath('/banksync/bankpick.php', 1).'?bankid='.((int) $bankId).'">'.$langs->trans("BankSyncPickLine").'</a>';
			} else {
				$out .= '<span class="opacitymedium">'.$langs->trans("BankSyncNotLinked").'</span>';
			}
		}
		$out .= '</td></tr>';
		$this->resprints = $out;
		return 0;
	}

	/**
	 * Add the BankSync column header to the bank transaction list.
	 *
	 * @param array  $parameters Hook parameters
	 * @param object $object     Object
	 * @param string $action     Action
	 * @return int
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

		// A bank entry was verified by BankSync when a statement line was booked on it or confirmed
		// against it (banksync_line.fk_bank). Lines paid before 1.8.0 are found through their payment.
		static $cache = array();
		if (!array_key_exists($entryId, $cache)) {
			$verified = false;
			$sql = "SELECT l.rowid FROM ".MAIN_DB_PREFIX."banksync_line as l WHERE l.fk_bank = ".$entryId." AND l.entity = ".((int) $conf->entity);
			$sql .= " UNION SELECT l.rowid FROM ".MAIN_DB_PREFIX."bank_url as bu";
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
