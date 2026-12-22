<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/class/banksyncmatcher.class.php
 * \ingroup banksync
 * \brief   Matching engine comparing imported statement lines against
 *          open invoices, recorded payments, bank movements and transfers.
 */

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

/**
 * Class BankSyncMatcher
 *
 * Classification statuses written to llx_banksync_line.status:
 *  - verified    : aligns perfectly with an existing record
 *  - suggested   : probable match, requires user confirmation
 *  - discrepancy : no counterpart found in Dolibarr
 *  - transfer    : internal transfer (own bank account or Transfer Library keyword)
 *  - ignored     : user marked as bank fee / irrelevant
 *
 * Match types (match_type): invoice (customer invoice), invoice_supplier, payment (customer payment),
 * payment_supplier, bank (bank movement), transfer. Customer and supplier invoices have separate ids,
 * so the type always says in which table match_id is.
 *
 * Amounts are compared WITH their sign, as the money moves on the statement account:
 * customer invoice = money in (+remaining), supplier invoice = money out (-remaining);
 * a credit note has a negative remaining, so its expected movement is the other way round.
 */
class BankSyncMatcher
{
	/** Invoice status validated */
	const STATUS_VALIDATED = 1;

	/** @var DoliDB */
	public $db;

	/** @var int */
	public $entity = 1;

	/** @var array Transfer library keywords */
	public $keywords = array('Wero', 'SumUp', 'Storting');

	/** @var int Date tolerance in days */
	public $dateTolerance = 3;

	/** @var float Amount tolerance */
	public $amountTolerance = 0.01;

	/** @var array Statistics of last run */
	public $stats = array();

	/** @var int Bank account of the import being analysed */
	public $accountId = 0;

	/** @var array<string,int> Normalized IBAN/number => id of the other own bank accounts */
	public $ownAccounts = array();

	/** @var array<string,int> The same for the bank account of the import itself */
	public $thisAccount = array();

	/** @var array<int,int> Ids of the other own bank accounts that are open */
	public $openAccounts = array();

	/**
	 * Constructor
	 *
	 * @param DoliDB $db            Database handler
	 * @param int    $entity        Entity id
	 * @param string $keywords      Comma separated transfer keywords
	 * @param int    $dateTolerance Date tolerance in days
	 */
	public function __construct($db, $entity = 1, $keywords = '', $dateTolerance = 3)
	{
		$this->db = $db;
		$this->entity = ($entity ? (int) $entity : 1);
		if ($keywords !== '') {
			$this->keywords = array_filter(array_map('trim', explode(',', $keywords)));
		} elseif (getDolGlobalString('BANKSYNC_TRANSFER_KEYWORDS')) {
			$this->keywords = array_filter(array_map('trim', explode(',', getDolGlobalString('BANKSYNC_TRANSFER_KEYWORDS'))));
		}
		if (getDolGlobalInt('BANKSYNC_DATE_TOLERANCE') > 0) {
			$this->dateTolerance = getDolGlobalInt('BANKSYNC_DATE_TOLERANCE');
		} elseif ($dateTolerance) {
			$this->dateTolerance = (int) $dateTolerance;
		}
	}

	/**
	 * Run the full analysis for one import.
	 *
	 * @param  int $importId Import rowid
	 * @return array Statistics
	 */
	public function run($importId)
	{
		$importId = (int) $importId;

		$this->accountId = 0;
		$resql = $this->db->query("SELECT fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".$importId);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$this->accountId = (int) $obj->fk_bank_account;
		}
		$this->loadOwnAccounts();

		$lines = $this->loadLines($importId);
		if (empty($lines)) {
			$this->stats = array('total' => 0);
			return $this->stats;
		}

		$invoiceIndex = $this->loadInvoices();
		$bankIndex = $this->loadBankMovements($lines, $importId);
		$paymentIndex = $this->loadPayments($lines);

		$statusCount = array(
			'verified' => 0,
			'suggested' => 0,
			'discrepancy' => 0,
			'transfer' => 0,
			'ignored' => 0,
		);

		// Documents already taken by a human decision or a booking stay reserved for that line.
		$used = array();
		$open = array();
		foreach ($lines as $line) {
			if ($line['status'] === 'verified' || $line['fk_bank'] != 0) {
				if (!empty($line['match_type']) && $line['match_id'] > 0) {
					$used[$line['match_type'].'_'.$line['match_id']] = true;
				}
				if ($line['fk_bank'] > 0) {
					$used['bank_'.$line['fk_bank']] = true;
				}
				if ($line['status'] === 'verified') {
					$statusCount['verified']++;
				} elseif (isset($statusCount[$line['status']])) {
					$statusCount[$line['status']]++;
				}
				continue;
			}
			$open[] = $line;
		}

		// All proposals of all lines, best first: each document goes to the line it fits best (one to one).
		$proposals = array();
		$decisions = array();
		foreach ($open as $line) {
			$transferTo = $this->transferAccount($line);
			$isTransfer = ($transferTo > 0 || $this->isTransfer($line));
			$decisions[$line['rowid']] = array('status' => $isTransfer ? 'transfer' : 'discrepancy', 'match_type' => $isTransfer ? 'transfer' : null, 'match_id' => 0, 'match_label' => $transferTo > 0 ? 'transfer_iban' : '', 'match_score' => 0, 'fk_account_transfer' => $transferTo);
			// Money to or from an own account never pays an invoice: only an entry that is already in Dolibarr can match
			$groups = $transferTo > 0 ? array('bank' => $bankIndex) : array('bank' => $bankIndex, 'invoice' => $invoiceIndex, 'payment' => $paymentIndex);
			foreach ($groups as $group => $index) {
				$key = (string) round($line['amount'], 2);
				if (empty($index[$key])) {
					continue;
				}
				foreach ($index[$key] as $candidate) {
					$score = $this->score($line, $candidate, $group);
					if ($score >= 30) {
						$proposals[] = array('line' => $line['rowid'], 'candidate' => $candidate, 'score' => $score, 'transfer' => $isTransfer);
					}
				}
			}
		}
		usort($proposals, function ($a, $b) {
			if ($a['score'] == $b['score']) {
				return $a['line'] - $b['line'];
			}
			return ($a['score'] > $b['score']) ? -1 : 1;
		});
		$done = array();
		foreach ($proposals as $p) {
			$docKey = $p['candidate']['type'].'_'.$p['candidate']['id'];
			if (isset($done[$p['line']]) || isset($used[$docKey])) {
				continue;
			}
			$done[$p['line']] = true;
			$used[$docKey] = true;
			$status = $p['transfer'] ? 'transfer' : ($p['score'] >= 85 ? 'verified' : 'suggested');
			$decisions[$p['line']] = array(
				'status' => $status,
				'match_type' => $p['candidate']['type'],
				'match_id' => $p['candidate']['id'],
				'match_label' => $p['candidate']['label'],
				'match_score' => $p['score'],
				'fk_account_transfer' => $decisions[$p['line']]['fk_account_transfer'],
			);
		}

		// No match at all: is it an internal transfer?
		$unmatched = array();
		foreach ($open as $line) {
			if (!isset($done[$line['rowid']]) && $decisions[$line['rowid']]['fk_account_transfer'] <= 0) {
				$unmatched[] = $line;
			}
		}
		$guesses = $this->guessTransfers($unmatched);
		foreach (array_keys($guesses) as $rowid) {
			$decisions[$rowid]['status'] = 'transfer';
		}

		foreach ($decisions as $rowid => $decision) {
			$this->updateLine($rowid, $decision);
			if (isset($statusCount[$decision['status']])) {
				$statusCount[$decision['status']]++;
			}
		}

		$this->saveTransferGuesses($guesses);

		$this->pairTransfers($importId);

		$this->saveImportCounters($importId, $statusCount, count($lines));

		$this->stats = array('total' => count($lines)) + $statusCount;

		return $this->stats;
	}

	/**
	 * Suggest internal transfers for the lines that have no match and no account yet, without touching any other line.
	 * Runs when a statement is opened, so a transfer booked on one line shows up as suggestion on the next ones.
	 *
	 * @param  int $importId Import rowid
	 * @return int           Number of lines that got a suggestion
	 */
	public function suggestTransfers($importId)
	{
		$resql = $this->db->query("SELECT fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $importId));
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		$this->accountId = $obj ? (int) $obj->fk_bank_account : 0;
		if ($this->accountId <= 0) {
			return 0;
		}
		$lines = array();
		foreach ($this->loadLines($importId) as $line) {
			if ($line['fk_bank'] == 0 && $line['match_id'] == 0 && $line['fk_account_transfer'] <= 0 && in_array($line['status'], array('discrepancy', 'transfer'))) {
				$lines[] = $line;
			}
		}
		if (empty($lines)) {
			return 0;
		}
		$this->loadOwnAccounts();
		$guesses = array();
		$rest = array();
		foreach ($lines as $line) {
			$account = $this->transferAccount($line);
			if ($account > 0) {
				$guesses[$line['rowid']] = array($account, 'iban');
			} else {
				$rest[] = $line;
			}
		}
		$guesses += $this->guessTransfers($rest);
		$this->saveTransferGuesses($guesses);
		return count($guesses);
	}

	/**
	 * Store suggested transfers.
	 *
	 * @param  array $guesses Line id => array(account id or 0, reason, opposite line when found that way)
	 * @return void
	 */
	protected function saveTransferGuesses($guesses)
	{
		foreach ($guesses as $rowid => $guess) {
			$this->updateLine($rowid, array('status' => 'transfer', 'match_type' => 'transfer', 'match_id' => 0, 'match_label' => 'transfer_'.$guess[1], 'match_score' => 0, 'fk_account_transfer' => $guess[0]));
			if (!empty($guess[2])) {
				// The opposite line gets the same suggestion, back to this account
				$this->updateLine($guess[2], array('status' => 'transfer', 'match_type' => 'transfer', 'match_id' => 0, 'match_label' => 'transfer_mirror', 'match_score' => 0, 'fk_account_transfer' => $this->accountId));
			}
		}
	}

	/**
	 * Load the other bank accounts of the company (for transfers between own accounts), by IBAN and number.
	 *
	 * @return void
	 */
	protected function loadOwnAccounts()
	{
		$this->ownAccounts = array();
		$this->thisAccount = array();
		$this->openAccounts = array();
		$sql = "SELECT rowid, iban_prefix, number FROM ".MAIN_DB_PREFIX."bank_account";
		$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") AND (clos = 0 OR rowid = ".((int) $this->accountId).")";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$isThis = ((int) $obj->rowid == (int) $this->accountId);
			if (!$isThis) {
				$this->openAccounts[(int) $obj->rowid] = (int) $obj->rowid;
			}
			foreach (array($obj->iban_prefix, $obj->number) as $nr) {
				// The IBAN can be stored encrypted
				if (function_exists('dolDecrypt') && strpos((string) $nr, 'dolcrypt:') === 0) {
					$nr = dolDecrypt($nr);
				}
				$nr = self::normalizeAccountNumber($nr);
				if (strlen($nr) >= 8) {
					if ($isThis) {
						$this->thisAccount[$nr] = (int) $obj->rowid;
					} else {
						$this->ownAccounts[$nr] = (int) $obj->rowid;
					}
				}
			}
		}
	}

	/**
	 * IBAN or account number without spaces, dots and dashes, in upper case.
	 *
	 * @param  string $nr Number
	 * @return string
	 */
	public static function normalizeAccountNumber($nr)
	{
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $nr));
	}

	/**
	 * Other own bank account the line goes to or comes from: the counterparty IBAN is one of our accounts, or, when the
	 * file gives no counterparty IBAN, the IBAN of one of our accounts is in the communication.
	 *
	 * @param  array $line Imported line
	 * @return int         Bank account id, 0 if none
	 */
	protected function transferAccount($line)
	{
		$nr = self::normalizeAccountNumber($line['counterparty_account']);
		if ($nr !== '') {
			return isset($this->ownAccounts[$nr]) ? $this->ownAccounts[$nr] : 0;
		}
		$text = self::normalizeAccountNumber($line['description'].' '.$line['reference'].' '.$line['counterparty_name']);
		foreach ($this->ownAccounts as $own => $id) {
			if (preg_match('/^[A-Z]{2}[0-9]{2}/', (string) $own) && strpos($text, (string) $own) !== false) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Recognise internal transfers among the lines that match nothing in Dolibarr. In this order:
	 * 1. learned: a line with the same counterparty was booked before as transfer with that account;
	 * 2. mirror: another own account has the opposite, unbooked amount within the date tolerance. Only when the match is
	 *    unique on both sides and neither line has the IBAN of somebody else;
	 * 3. name: the counterparty is our own company (account only filled in when there is just one other account).
	 *
	 * @param  array $lines Lines without a match
	 * @return array        Line id => array(account id or 0, reason, opposite line when found that way)
	 */
	protected function guessTransfers($lines)
	{
		global $mysoc;

		$found = array();
		$dates = array_filter(array_column($lines, 'date_op'));
		if ($this->accountId <= 0 || empty($dates) || empty($this->openAccounts)) {
			return $found;
		}
		$from = " FROM ".MAIN_DB_PREFIX."banksync_line as l INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import WHERE l.entity = ".((int) $this->entity);

		// 1. Counterparties of transfers booked earlier from this account; the last one counts
		$ownName = $this->normalizeText(is_object($mysoc) ? $mysoc->name : '');
		$learned = array();
		$sql = "SELECT l.counterparty_name, l.counterparty_account, l.match_id".$from;
		$sql .= " AND i.fk_bank_account = ".((int) $this->accountId)." AND l.match_type = 'transfer' AND l.match_id > 0 AND l.fk_bank > 0 ORDER BY l.rowid";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$key = $this->counterpartyKey($o->counterparty_name, $o->counterparty_account);
			if ($key !== '' && $key !== 'name:'.$ownName && isset($this->openAccounts[(int) $o->match_id])) {
				$learned[$key] = (int) $o->match_id;
			}
		}

		// 2. Unbooked lines without a match on the other own accounts
		$mirror = array();
		$sql = "SELECT l.rowid, l.date_op, l.amount, l.counterparty_account, i.fk_bank_account".$from;
		$sql .= " AND i.fk_bank_account IN (".implode(',', array_map('intval', $this->openAccounts)).") AND (l.fk_bank IS NULL OR l.fk_bank = 0)";
		$sql .= " AND l.status IN ('discrepancy', 'transfer') AND (l.match_id IS NULL OR l.match_id = 0)";
		$sql .= " AND (l.fk_account_transfer IS NULL OR l.fk_account_transfer IN (0, ".((int) $this->accountId)."))";
		$sql .= " AND l.date_op BETWEEN '".$this->db->escape(date('Y-m-d', strtotime(min($dates).' -'.$this->dateTolerance.' days')))."' AND '".$this->db->escape(date('Y-m-d', strtotime(max($dates).' +'.$this->dateTolerance.' days')))."'";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$nr = self::normalizeAccountNumber($o->counterparty_account);
			if ($nr === '' || isset($this->thisAccount[$nr])) {
				$mirror[(string) round(-1 * (float) $o->amount * 100)][] = $o;
			}
		}
		$pairs = array();
		$taken = array();

		foreach ($lines as $line) {
			$id = $line['rowid'];
			$nr = self::normalizeAccountNumber($line['counterparty_account']);
			$key = $this->counterpartyKey($line['counterparty_name'], $line['counterparty_account']);
			if ($key !== '' && isset($learned[$key])) {
				$found[$id] = array($learned[$key], 'learned');
				continue;
			}
			$cents = (string) round((float) $line['amount'] * 100);
			if ($nr === '' && (float) $line['amount'] != 0.0 && !empty($mirror[$cents])) {
				foreach ($mirror[$cents] as $o) {
					if (abs(strtotime(substr($line['date_op'], 0, 10)) - strtotime(substr($o->date_op, 0, 10))) <= $this->dateTolerance * 86400 + 7200) {
						$pairs[$id][] = $o;
						$taken[(int) $o->rowid] = (isset($taken[(int) $o->rowid]) ? $taken[(int) $o->rowid] : 0) + 1;
					}
				}
			}
			if ($ownName !== '' && $this->normalizeText($line['counterparty_name']) === $ownName) {
				$found[$id] = array(($nr === '' && count($this->openAccounts) == 1) ? (int) reset($this->openAccounts) : 0, 'name');
			}
		}
		foreach ($pairs as $id => $list) {
			if (count($list) == 1 && $taken[(int) $list[0]->rowid] == 1) {
				$found[$id] = array((int) $list[0]->fk_bank_account, 'mirror', (int) $list[0]->rowid);
			}
		}
		return $found;
	}

	/**
	 * Key to recognise the same counterparty again: the account number, else the name.
	 *
	 * @param  string $name    Counterparty name
	 * @param  string $account Counterparty account number
	 * @return string          '' when both are empty
	 */
	protected function counterpartyKey($name, $account)
	{
		$nr = self::normalizeAccountNumber($account);
		if ($nr !== '') {
			return 'account:'.$nr;
		}
		$name = $this->normalizeText($name);
		return $name !== '' ? 'name:'.$name : '';
	}

	/**
	 * Load the imported lines of an import.
	 *
	 * @param  int $importId Import rowid
	 * @return array
	 */
	protected function loadLines($importId)
	{
		$lines = array();
		$sql = "SELECT rowid, date_op, amount, description, reference, counterparty_name, counterparty_account, movement_type, status, match_type, match_id, fk_bank, fk_account_transfer";
		$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line";
		$sql .= " WHERE fk_import = ".((int) $importId)." AND entity = ".((int) $this->entity)." AND status <> 'ignored'";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$lines[] = array(
					'rowid' => (int) $obj->rowid,
					'date_op' => $obj->date_op,
					'amount' => (float) $obj->amount,
					'description' => (string) $obj->description,
					'reference' => (string) $obj->reference,
					'counterparty_name' => (string) $obj->counterparty_name,
					'counterparty_account' => (string) $obj->counterparty_account,
					'movement_type' => (string) $obj->movement_type,
					'status' => $obj->status,
					'match_type' => (string) $obj->match_type,
					'match_id' => (int) $obj->match_id,
					'fk_bank' => (int) $obj->fk_bank,
					'fk_account_transfer' => (int) $obj->fk_account_transfer,
				);
			}
			$this->db->free($resql);
		}

		return $lines;
	}

	/**
	 * Open customer and supplier invoices, credit notes included, indexed by the signed amount
	 * expected on the statement (remaining to pay: total - payments - credit notes and deposits used).
	 *
	 * @return array
	 */
	protected function loadInvoices()
	{
		$index = array();
		foreach (self::openInvoices($this->db) as $inv) {
			$expected = ($inv->itype == 'customer' ? 1 : -1) * (float) $inv->remaining;
			$this->addToIndex($index, round($expected, 2), array(
				'id' => (int) $inv->id,
				'label' => $inv->itype.'_'.$inv->ref,
				'ref' => (string) $inv->ref,
				'amount' => $expected,
				'date' => $inv->datef,
				'socid' => (int) $inv->fk_soc,
				'socname' => (string) $inv->nom,
				'type' => ($inv->itype == 'customer' ? 'invoice' : 'invoice_supplier'),
				'ogm' => ($inv->itype == 'customer' ? self::structuredCommunication($inv->ref, $inv->type) : ''),
			));
		}

		return $index;
	}

	/**
	 * SQL of the open (validated, unpaid) customer and supplier invoices of every type (standard, replacement,
	 * credit note, deposit) with their remaining amount. Columns: id, ref, type, total_ttc, datef, fk_soc, nom, itype, remaining.
	 *
	 * @param  DoliDB $db Database handler
	 * @return string
	 */
	public static function openInvoicesSql($db)
	{
		$p = MAIN_DB_PREFIX;
		$remCustomer = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".$p."paiement_facture as pf WHERE pf.fk_facture = f.rowid), 0)";
		$remCustomer .= " - COALESCE((SELECT SUM(re.amount_ttc) FROM ".$p."societe_remise_except as re WHERE re.fk_facture = f.rowid), 0))";
		$remSupplier = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".$p."paiementfourn_facturefourn as pf WHERE pf.fk_facturefourn = f.rowid), 0)";
		$remSupplier .= " - COALESCE((SELECT SUM(re.amount_ttc) FROM ".$p."societe_remise_except as re WHERE re.fk_invoice_supplier = f.rowid), 0))";

		$sql = "SELECT f.rowid as id, f.ref, f.type, f.total_ttc, f.datef, f.fk_soc, s.nom, 'customer' as itype, ".$remCustomer." as remaining";
		$sql .= " FROM ".$p."facture as f LEFT JOIN ".$p."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('invoice').") AND f.fk_statut = ".self::STATUS_VALIDATED." AND f.paye = 0";
		$sql .= " UNION ALL";
		$sql .= " SELECT f.rowid as id, f.ref, f.type, f.total_ttc, f.datef, f.fk_soc, s.nom, 'supplier' as itype, ".$remSupplier." as remaining";
		$sql .= " FROM ".$p."facture_fourn as f LEFT JOIN ".$p."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('supplier_invoice').") AND f.fk_statut = ".self::STATUS_VALIDATED." AND f.paye = 0";

		return $sql;
	}

	/**
	 * Open customer and supplier invoices with something left to pay (or to refund, for credit notes).
	 *
	 * @param  DoliDB $db Database handler
	 * @return object[]
	 */
	public static function openInvoices($db)
	{
		$list = array();
		$resql = $db->query("SELECT * FROM (".self::openInvoicesSql($db).") as t WHERE ABS(t.remaining) > 0.005 ORDER BY t.datef DESC, t.id DESC");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$list[] = $obj;
		}
		return $list;
	}

	/**
	 * Bank movements of the statement account in the statement period that are not reconciled yet
	 * (or were reconciled for a line of this import), indexed by their signed amount.
	 *
	 * @param  array $lines    Imported lines (used for the date window)
	 * @param  int   $importId Import rowid
	 * @return array
	 */
	protected function loadBankMovements($lines, $importId)
	{
		$index = array();
		$dates = array();
		foreach ($lines as $line) {
			if (!empty($line['date_op'])) {
				$dates[] = $line['date_op'];
			}
		}
		if (empty($dates) || $this->accountId <= 0) {
			return $index;
		}
		sort($dates);
		$dateMin = date('Y-m-d', strtotime($dates[0].' -90 days'));
		$dateMax = date('Y-m-d', strtotime($dates[count($dates) - 1].' +90 days'));

		$sql = "SELECT b.rowid, b.datev, b.dateo, b.amount, b.label, ba.ref as accountref, ba.label as accountlabel";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank as b";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account";
		$sql .= " WHERE b.fk_account = ".((int) $this->accountId);
		$sql .= " AND b.datev BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)."'";
		$sql .= " AND (b.rappro = 0 OR b.rappro IS NULL OR b.rowid IN (SELECT bl.fk_bank FROM ".MAIN_DB_PREFIX."banksync_line as bl WHERE bl.fk_import = ".((int) $importId)."))";
		// Not booked for a line of another import, and not created by BankSync before 1.8.0 (label "BankSync <ref>")
		$sql .= " AND b.rowid NOT IN (SELECT bo.fk_bank FROM ".MAIN_DB_PREFIX."banksync_line as bo WHERE bo.fk_import <> ".((int) $importId)." AND bo.fk_bank > 0)";
		$sql .= " AND b.label NOT LIKE 'BankSync %'";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$this->addToIndex($index, round((float) $obj->amount, 2), array(
					'id' => (int) $obj->rowid,
					'label' => (string) $obj->label,
					'amount' => (float) $obj->amount,
					'date' => $obj->datev,
					'accountref' => (string) $obj->accountref,
					'accountlabel' => (string) $obj->accountlabel,
					'type' => 'bank',
				));
			}
			$this->db->free($resql);
		}

		return $index;
	}

	/**
	 * Customer and supplier payments in the statement period that are not on any bank account yet
	 * (payments booked on a bank account are found as bank movements). Customer payment = money in,
	 * supplier payment = money out. Cash payments are left out.
	 *
	 * @param  array $lines Imported lines (used for the date window)
	 * @return array
	 */
	protected function loadPayments($lines)
	{
		$index = array();
		$dates = array();
		foreach ($lines as $line) {
			if (!empty($line['date_op'])) {
				$dates[] = $line['date_op'];
			}
		}
		if (empty($dates)) {
			return $index;
		}
		sort($dates);
		$dateMin = date('Y-m-d', strtotime($dates[0].' -30 days'));
		$dateMax = date('Y-m-d', strtotime($dates[count($dates) - 1].' +30 days'));

		foreach (array('payment' => 'paiement', 'payment_supplier' => 'paiementfourn') as $type => $table) {
			$sql = "SELECT p.rowid, p.ref, p.datep, p.amount";
			$sql .= " FROM ".MAIN_DB_PREFIX.$table." as p";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as pt ON pt.id = p.fk_paiement";
			$sql .= " WHERE p.entity IN (".getEntity($type == 'payment' ? 'payment' : 'supplier_invoice', 1).")";
			$sql .= " AND p.datep BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)." 23:59:59'";
			$sql .= " AND (p.fk_bank IS NULL OR p.fk_bank = 0)";
			$sql .= " AND (pt.code IS NULL OR pt.code NOT IN ('LIQ', 'CASH'))";

			$resql = $this->db->query($sql);
			if ($resql) {
				while ($obj = $this->db->fetch_object($resql)) {
					$amount = ($type == 'payment' ? 1 : -1) * (float) $obj->amount;
					$this->addToIndex($index, round($amount, 2), array(
						'id' => (int) $obj->rowid,
						'label' => $type.'_'.($obj->ref != '' ? $obj->ref : $obj->rowid),
						'amount' => $amount,
						'date' => substr((string) $obj->datep, 0, 10),
						'type' => $type,
					));
				}
				$this->db->free($resql);
			}
		}

		return $index;
	}

	/**
	 * Append a candidate to the amount index.
	 *
	 * @param  array  $index  Index (modified by reference)
	 * @param  float  $amount Rounded signed amount key
	 * @param  array  $entry  Candidate
	 * @return void
	 */
	protected function addToIndex(&$index, $amount, $entry)
	{
		$key = (string) $amount;
		if (!isset($index[$key])) {
			$index[$key] = array();
		}
		$index[$key][] = $entry;
	}

	/**
	 * Compute similarity score between a line and a candidate (0-100). The amount must be equal, sign included.
	 *
	 * @param  array  $line      Imported line
	 * @param  array  $candidate Candidate
	 * @param  string $group     Candidate group (bank/invoice/payment)
	 * @return int
	 */
	protected function score($line, $candidate, $group)
	{
		$amount = (float) $line['amount'];
		$expected = (float) $candidate['amount'];
		if (abs($amount - $expected) > $this->amountTolerance) {
			return 0;
		}
		// Belgian structured communication of the invoice (as Dolibarr prints it) with the right amount: certain
		if ($group === 'invoice' && !empty($candidate['ogm']) && self::ogmDigits($line['reference'].' '.$line['description']) === $candidate['ogm']) {
			return 100;
		}
		$score = 40;

		$dateScore = 0;
		if (!empty($line['date_op']) && !empty($candidate['date'])) {
			$diff = abs(strtotime($line['date_op']) - strtotime($candidate['date'])) / 86400;
			if ($diff <= $this->dateTolerance) {
				$dateScore = 30;
			} elseif ($diff <= $this->dateTolerance * 5) {
				$dateScore = 12;
			}
		}
		$score += $dateScore;

		$nameScore = 0;
		if ($group === 'invoice') {
			$nameSim = $this->nameSimilarity($line['counterparty_name'], $candidate['socname']);
			$nameScore = $nameSim * 30;
			if ($nameSim >= 0.9) {
				// Clear name match: push the score above the auto-verify threshold.
				$nameScore += 10;
			}
			// Invoice reference in the communication: as good as a structured reference
			$ref = $this->normalizeText($candidate['ref']);
			if ($ref !== '' && strpos(' '.$this->normalizeText($line['description'].' '.$line['reference']).' ', ' '.$ref.' ') !== false) {
				$nameScore += 30;
			}
		} elseif ($group === 'bank') {
			$nameScore = $this->textSimilarity($line['description'].' '.$line['counterparty_name'], $candidate['label']) * 15;
		} else {
			$nameScore = 10;
		}
		$score += min(40, $nameScore);

		return (int) min(100, round($score));
	}

	/**
	 * Name similarity (token overlap) as 0..1.
	 *
	 * @param  string $a First name
	 * @param  string $b Second name
	 * @return float
	 */
	protected function nameSimilarity($a, $b)
	{
		$a = $this->normalizeText($a);
		$b = $this->normalizeText($b);
		if ($a === '' || $b === '') {
			return 0;
		}
		if ($a === $b) {
			return 1;
		}

		$tokensA = preg_split('/\s+/', $a);
		$tokensB = preg_split('/\s+/', $b);
		$common = array_intersect($tokensA, $tokensB);

		if (empty($common)) {
			return 0;
		}

		return count($common) / max(count($tokensA), count($tokensB));
	}

	/**
	 * Loose text similarity as 0..1.
	 *
	 * @param  string $haystack Haystack
	 * @param  string $needle   Needle
	 * @return float
	 */
	protected function textSimilarity($haystack, $needle)
	{
		$haystack = $this->normalizeText($haystack);
		$needle = $this->normalizeText($needle);
		if ($haystack === '' || $needle === '') {
			return 0;
		}
		if (strpos($haystack, $needle) !== false || strpos($needle, $haystack) !== false) {
			return 1;
		}

		return $this->nameSimilarity($haystack, $needle);
	}

	/**
	 * Belgian structured communication (12 digits, no separators) that Dolibarr prints on a customer invoice.
	 *
	 * @param  string $ref  Invoice ref
	 * @param  int    $type Invoice type
	 * @return string
	 */
	public static function structuredCommunication($ref, $type)
	{
		// Same rule as Dolibarr's dolBECalculateStructuredCommunication() (core 21+): type prefix + last 8 digits of the ref + mod 97
		$prefixes = array(0 => '20', 1 => '30', 2 => '40', 3 => '21', 5 => '20');
		$base = (isset($prefixes[(int) $type]) ? $prefixes[(int) $type] : '00').substr('00000000'.preg_replace('/[^0-9]/', '', (string) $ref), -8);
		$mod = (int) ((int) $base % 97);
		return $base.sprintf('%02d', $mod === 0 ? 97 : $mod);
	}

	/**
	 * The 12 digits of a structured communication (+++123/4567/89012+++ or 123456789012) found in a text, or ''.
	 *
	 * @param  string $text Communication
	 * @return string
	 */
	public static function ogmDigits($text)
	{
		if (preg_match('/(?:\+\+\+|\*\*\*)?\s*(\d{3})\s*\/?\s*(\d{4})\s*\/?\s*(\d{5})\s*(?:\+\+\+|\*\*\*)?/', (string) $text, $m)) {
			$d = $m[1].$m[2].$m[3];
			$mod = (int) ((int) substr($d, 0, 10) % 97);
			if ((int) substr($d, 10) === ($mod === 0 ? 97 : $mod)) {
				return $d;
			}
		}
		return '';
	}

	/**
	 * Lowercase alphanumerical normalization.
	 *
	 * @param  string $text Text
	 * @return string
	 */
	protected function normalizeText($text)
	{
		$text = mb_strtolower((string) $text);
		$converted = @iconv('UTF-8', 'ASCII//TRANSLIT', $text);
		$text = ($converted === false ? $text : $converted);
		$text = preg_replace('/[^a-z0-9 ]+/', ' ', (string) $text);

		return trim(preg_replace('/\s+/', ' ', (string) $text));
	}

	/**
	 * Does the line belong to the Transfer Library?
	 *
	 * @param  array $line Imported line
	 * @return bool
	 */
	protected function isTransfer($line)
	{
		$haystack = $line['description'].' '.$line['movement_type'].' '.$line['counterparty_name'];
		foreach ($this->keywords as $keyword) {
			if ($keyword !== '' && stripos($haystack, $keyword) !== false) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pair "Out" and "In" transfer lines of the same import.
	 *
	 * @param  int $importId Import rowid
	 * @return int Number of pairs
	 */
	protected function pairTransfers($importId)
	{
		$transfers = array();
		$sql = "SELECT rowid, date_op, amount, counterparty_name, description";
		$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line";
		$sql .= " WHERE fk_import = ".((int) $importId)." AND entity = ".((int) $this->entity)." AND status = 'transfer'";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$transfers[] = array(
					'rowid' => (int) $obj->rowid,
					'date_op' => $obj->date_op,
					'amount' => (float) $obj->amount,
					'name' => (string) $obj->counterparty_name,
					'description' => (string) $obj->description,
				);
			}
			$this->db->free($resql);
		}

		if (count($transfers) < 2) {
			return 0;
		}

		$used = array();
		$pairs = 0;

		foreach ($transfers as $i => $a) {
			if (isset($used[$a['rowid']])) {
				continue;
			}
			foreach ($transfers as $j => $b) {
				if ($i === $j || isset($used[$b['rowid']])) {
					continue;
				}
				if (abs($a['amount'] + $b['amount']) > $this->amountTolerance) {
					continue;
				}
				$days = abs(strtotime($a['date_op']) - strtotime($b['date_op'])) / 86400;
				if ($days > $this->dateTolerance * 2) {
					continue;
				}
				$this->setPair($a['rowid'], $b['rowid']);
				$used[$a['rowid']] = true;
				$used[$b['rowid']] = true;
				$pairs++;
				break;
			}
		}

		return $pairs;
	}

	/**
	 * Store a transfer pairing on both lines.
	 *
	 * @param  int $rowidA First line
	 * @param  int $rowidB Second line
	 * @return void
	 */
	protected function setPair($rowidA, $rowidB)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = ".((int) $rowidB);
		$sql .= " WHERE rowid = ".((int) $rowidA);
		$this->db->query($sql);

		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = ".((int) $rowidA);
		$sql .= " WHERE rowid = ".((int) $rowidB);
		$this->db->query($sql);
	}

	/**
	 * Persist the decision of one line.
	 *
	 * @param  int   $lineId   Line rowid
	 * @param  array $decision Classifier output
	 * @return void
	 */
	protected function updateLine($lineId, $decision)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET";
		$sql .= " status = '".$this->db->escape($decision['status'])."',";
		$sql .= " match_type = ".($decision['match_type'] ? "'".$this->db->escape($decision['match_type'])."'" : "null").",";
		$sql .= " match_id = ".((int) $decision['match_id']).",";
		$sql .= " match_label = '".$this->db->escape(mb_substr((string) $decision['match_label'], 0, 250, 'UTF-8'))."',";
		$sql .= " match_score = ".((float) $decision['match_score']).",";
		$sql .= " fk_account_transfer = ".((int) $decision['fk_account_transfer'] > 0 ? (int) $decision['fk_account_transfer'] : "null");
		$sql .= " WHERE rowid = ".((int) $lineId);

		$this->db->query($sql);
	}

	/**
	 * Save aggregate counters on the import record.
	 *
	 * @param  int   $importId    Import rowid
	 * @param  array $statusCount Status counts
	 * @param  int   $total       Total lines
	 * @return void
	 */
	protected function saveImportCounters($importId, $statusCount, $total)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_import SET";
		$sql .= " nb_verified = ".((int) $statusCount['verified']).",";
		$sql .= " nb_suggested = ".((int) $statusCount['suggested']).",";
		$sql .= " nb_discrepancy = ".((int) $statusCount['discrepancy']).",";
		$sql .= " nb_transfer = ".((int) $statusCount['transfer']).",";
		$sql .= " nb_ignored = ".((int) $statusCount['ignored']).",";
		$sql .= " nb_lines = ".((int) $total).",";
		$sql .= " status = 'analyzed'";
		$sql .= " WHERE rowid = ".((int) $importId);

		$this->db->query($sql);
	}

	/**
	 * Lines of one import in the order of the bank. The file may list the newest line first or last.
	 *
	 * @param  array $lines Lines (date, amount, balance) in the order of the file
	 * @return array        Oldest first
	 */
	public static function orderLines($lines)
	{
		$lines = array_values($lines);
		// File order or reverse order: whichever makes more balances add up.
		$forward = 0;
		$backward = 0;
		for ($i = 1; $i < count($lines); $i++) {
			if (abs($lines[$i - 1]['balance'] + $lines[$i]['amount'] - $lines[$i]['balance']) < 0.005) {
				$forward++;
			}
			if (abs($lines[$i]['balance'] + $lines[$i - 1]['amount'] - $lines[$i - 1]['balance']) < 0.005) {
				$backward++;
			}
		}
		if ($backward > $forward) {
			$lines = array_reverse($lines);
		}
		// Within one chronological order, a later date never comes first
		foreach ($lines as $i => $l) {
			$lines[$i]['pos'] = $i;
		}
		usort($lines, function ($a, $b) {
			$c = strcmp($a['date'], $b['date']);
			return $c != 0 ? $c : ($a['pos'] - $b['pos']);
		});

		return $lines;
	}

	/**
	 * Check the running balance of a statement, when the file has a balance column.
	 *
	 * 1. Statement chain: balance of the previous line + amount must give the balance of the line.
	 *    A difference means lines are missing (or were already imported in an earlier import) or doubled.
	 * 2. Dolibarr: at the end of every day, the statement balance is compared with the balance of the
	 *    bank account in Dolibarr (all its bank lines up to that value date). The difference itself can be
	 *    old; a day where the difference CHANGES is where Dolibarr and the bank disagree: a movement is
	 *    missing or doubled in Dolibarr, has another amount, or is on another date.
	 *
	 * The file may list the newest line first or last: the order that fits the balances is used.
	 *
	 * @param  DoliDB $db       Database handler
	 * @param  int    $importId Import id
	 * @return array  has, lines (rowid => balance, gap, dolibarr, diff, shift), opening, closing, closingdate, dolibarr, diff, gaps, shifts
	 */
	public static function balanceCheck($db, $importId)
	{
		$res = array('has' => false, 'lines' => array(), 'opening' => null, 'closing' => null, 'closingdate' => '', 'dolibarr' => null, 'diff' => null, 'gaps' => 0, 'shifts' => 0);

		$resql = $db->query("SELECT fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $importId));
		$obj = $resql ? $db->fetch_object($resql) : null;
		$accountId = $obj ? (int) $obj->fk_bank_account : 0;

		// All lines, ignored ones too: they are on the statement and count in its balance.
		$lines = array();
		$resql = $db->query("SELECT rowid, date_op, amount, balance FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $importId)." AND balance IS NOT NULL ORDER BY rowid");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$lines[] = array('rowid' => (int) $o->rowid, 'date' => substr((string) $o->date_op, 0, 10), 'amount' => (float) $o->amount, 'balance' => (float) $o->balance);
		}
		if (empty($lines)) {
			return $res;
		}
		$res['has'] = true;

		$lines = self::orderLines($lines);

		$prev = null;
		foreach ($lines as $l) {
			$entry = array('balance' => $l['balance']);
			if ($prev !== null) {
				$gap = round($l['balance'] - ($prev['balance'] + $l['amount']), 2);
				if (abs($gap) >= 0.005) {
					$entry['gap'] = $gap;
					$res['gaps']++;
				}
			}
			$res['lines'][$l['rowid']] = $entry;
			$prev = $l;
		}
		$first = $lines[0];
		$last = $lines[count($lines) - 1];
		$res['opening'] = round($first['balance'] - $first['amount'], 2);
		$res['closing'] = $last['balance'];
		$res['closingdate'] = $last['date'];

		if ($accountId <= 0) {
			return $res;
		}

		// Dolibarr balance per day: everything before the first day, then the movements per value date.
		$base = 0.0;
		$resql = $db->query("SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."bank WHERE fk_account = ".$accountId." AND datev < '".$db->escape($first['date'])."'");
		if ($resql && ($o = $db->fetch_object($resql))) {
			$base = (float) $o->total;
		}
		$perDay = array();
		$resql = $db->query("SELECT datev, SUM(amount) as total FROM ".MAIN_DB_PREFIX."bank WHERE fk_account = ".$accountId." AND datev BETWEEN '".$db->escape($first['date'])."' AND '".$db->escape($last['date'])."' GROUP BY datev");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$perDay[substr((string) $o->datev, 0, 10)] = (float) $o->total;
		}

		// Last line of each day carries the day's comparison.
		$lastOfDay = array();
		foreach ($lines as $l) {
			$lastOfDay[$l['date']] = $l;
		}
		$running = $base;
		$prevDiff = null;
		$days = array_unique(array_merge(array_keys($perDay), array_keys($lastOfDay)));
		sort($days);
		foreach ($days as $day) {
			$running += isset($perDay[$day]) ? $perDay[$day] : 0.0;
			if (!isset($lastOfDay[$day])) {
				continue;
			}
			$l = $lastOfDay[$day];
			$diff = round($l['balance'] - $running, 2);
			$res['lines'][$l['rowid']]['dolibarr'] = round($running, 2);
			$res['lines'][$l['rowid']]['diff'] = $diff;
			if ($prevDiff !== null && abs($diff - $prevDiff) >= 0.005) {
				$res['lines'][$l['rowid']]['shift'] = round($diff - $prevDiff, 2);
				$res['shifts']++;
			}
			$prevDiff = $diff;
			$res['dolibarr'] = round($running, 2);
			$res['diff'] = $diff;
		}

		return $res;
	}

	/**
	 * Customer and supplier payments in the statement period that are not on the statement:
	 * booked on the statement account but not reconciled and not matched to a line of this import.
	 *
	 * @param  int $importId Import rowid
	 * @return array
	 */
	public function getOrphanPayments($importId)
	{
		$importId = (int) $importId;
		$orphans = array();

		$sqlRange = "SELECT MIN(l.date_op) as dmin, MAX(l.date_op) as dmax, MAX(i.fk_bank_account) as account FROM ".MAIN_DB_PREFIX."banksync_line as l";
		$sqlRange .= " INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import WHERE l.fk_import = ".$importId;
		$resql = $this->db->query($sqlRange);
		if (!$resql) {
			return $orphans;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj || empty($obj->dmin) || empty($obj->account)) {
			return $orphans;
		}

		$dateMin = date('Y-m-d', strtotime($obj->dmin));
		$dateMax = date('Y-m-d', strtotime($obj->dmax));

		foreach (array('payment' => array('paiement', 'payment', '/compta/paiement/card.php'), 'payment_supplier' => array('paiementfourn', 'payment_supplier', '/fourn/paiement/card.php')) as $type => $def) {
			$sql = "SELECT p.rowid, p.ref, p.datep, p.amount, p.num_paiement as num_payment";
			$sql .= " FROM ".MAIN_DB_PREFIX.$def[0]." as p";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank as b ON b.rowid = p.fk_bank";
			$sql .= " WHERE p.entity IN (".getEntity($def[1], 1).")";
			$sql .= " AND b.fk_account = ".((int) $obj->account)." AND (b.rappro = 0 OR b.rappro IS NULL)";
			$sql .= " AND b.dateo BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)."'";
			$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as bl WHERE bl.fk_import = ".$importId;
			$sql .= " AND ((bl.match_type = 'bank' AND bl.match_id = b.rowid) OR bl.fk_bank = b.rowid))";

			$resql = $this->db->query($sql);
			if ($resql) {
				while ($o = $this->db->fetch_object($resql)) {
					$orphans[] = array(
						'id' => (int) $o->rowid,
						'ref' => (string) $o->ref,
						'date' => substr((string) $o->datep, 0, 10),
						'amount' => ($type == 'payment' ? 1 : -1) * (float) $o->amount,
						'num' => (string) $o->num_payment,
						'url' => $def[2].'?id='.(int) $o->rowid,
					);
				}
				$this->db->free($resql);
			}
		}

		return $orphans;
	}
}
