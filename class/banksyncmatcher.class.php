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
 *  - verified    : aligns perfectly with an existing record (read only)
 *  - suggested   : probable match, requires user confirmation
 *  - discrepancy : no counterpart found in Dolibarr
 *  - transfer    : internal transfer (Transfer Library keyword)
 *  - ignored     : user marked as bank fee / irrelevant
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
		global $conf;

		$this->db = $db;
		$this->entity = ($entity ? (int) $entity : 1);
		if ($keywords !== '') {
			$this->keywords = array_filter(array_map('trim', explode(',', $keywords)));
		} elseif (!empty($conf->global->BANKSYNC_TRANSFER_KEYWORDS)) {
			$this->keywords = array_filter(array_map('trim', explode(',', $conf->global->BANKSYNC_TRANSFER_KEYWORDS)));
		}
		if ($dateTolerance) {
			$this->dateTolerance = (int) $dateTolerance;
		} elseif (!empty($conf->global->BANKSYNC_DATE_TOLERANCE)) {
			$this->dateTolerance = (int) $conf->global->BANKSYNC_DATE_TOLERANCE;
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

		$lines = $this->loadLines($importId);
		if (empty($lines)) {
			$this->stats = array('total' => 0);
			return $this->stats;
		}

		$invoiceIndex = $this->loadInvoices();
		$bankIndex = $this->loadBankMovements($lines);
		$paymentIndex = $this->loadPayments($lines);

		$statusCount = array(
			'verified' => 0,
			'suggested' => 0,
			'discrepancy' => 0,
			'transfer' => 0,
			'ignored' => 0,
		);

		foreach ($lines as $line) {
			if ($line['status'] === 'verified') {
				// Human decision: keep it, only count it for the counters.
				$statusCount['verified']++;
				continue;
			}
			$decision = $this->classify($line, $invoiceIndex, $bankIndex, $paymentIndex);
			$this->updateLine($line['rowid'], $decision);
			if (isset($statusCount[$decision['status']])) {
				$statusCount[$decision['status']]++;
			}
		}

		$this->pairTransfers($importId);

		$this->saveImportCounters($importId, $statusCount, count($lines));

		$this->stats = array('total' => count($lines)) + $statusCount;

		return $this->stats;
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
		$sql = "SELECT rowid, date_op, amount, description, reference, counterparty_name, counterparty_account, movement_type, status";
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
				);
			}
			$this->db->free($resql);
		}

		return $lines;
	}

	/**
	 * Load open customer and supplier invoices indexed by rounded amount.
	 *
	 * @return array
	 */
	protected function loadInvoices()
	{
		$index = array();

		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.datef, f.fk_soc, s.nom as socname, 'customer' as invtype";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('facture', 1).") AND f.fk_statut = ".self::STATUS_VALIDATED." AND f.paye = 0";
		$sql .= " AND f.total_ttc > 0";
		$sql .= " AND (f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture as pf WHERE pf.fk_facture = f.rowid), 0)) > 0.005";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$remaining = (float) $obj->total_ttc - $this->paidAmount($obj->rowid, 'customer');
				if ($remaining <= 0.005) {
					continue;
				}
				$this->addToIndex($index, round($remaining, 2), array(
					'id' => (int) $obj->rowid,
					'label' => $obj->invtype.'_'.$obj->ref,
					'url' => '/compta/facture/card.php?id='.(int) $obj->rowid,
					'amount' => $remaining,
					'date' => $obj->datef,
					'socid' => (int) $obj->fk_soc,
					'socname' => (string) $obj->socname,
					'type' => 'invoice',
					'direction' => 'in',
				));
			}
			$this->db->free($resql);
		}

		$sql = "SELECT ff.rowid, ff.ref, ff.total_ttc, ff.datef, ff.fk_soc, s.nom as socname, 'supplier' as invtype";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as ff";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = ff.fk_soc";
		$sql .= " WHERE ff.entity IN (".getEntity('facture_fourn', 1).") AND ff.fk_statut = ".self::STATUS_VALIDATED." AND ff.paye = 0";
		$sql .= " AND ff.total_ttc > 0";
		$sql .= " AND (ff.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf WHERE pf.fk_facturefourn = ff.rowid), 0)) > 0.005";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$remaining = (float) $obj->total_ttc - $this->paidAmount($obj->rowid, 'supplier');
				if ($remaining <= 0.005) {
					continue;
				}
				$this->addToIndex($index, round($remaining, 2), array(
					'id' => (int) $obj->rowid,
					'label' => $obj->invtype.'_'.$obj->ref,
					'url' => '/fourn/facture/card.php?id='.(int) $obj->rowid,
					'amount' => $remaining,
					'date' => $obj->datef,
					'socid' => (int) $obj->fk_soc,
					'socname' => (string) $obj->socname,
					'type' => 'invoice',
					'direction' => 'out',
				));
			}
			$this->db->free($resql);
		}

		return $index;
	}

	/**
	 * Sum of already recorded payments for an invoice.
	 *
	 * @param  int    $invoiceId Invoice rowid
	 * @param  string $type      'customer' or 'supplier'
	 * @return float
	 */
	protected function paidAmount($invoiceId, $type)
	{
		$invoiceId = (int) $invoiceId;
		if ($type === 'customer') {
			$sql = "SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."paiement_facture WHERE fk_facture = ".$invoiceId;
		} else {
			$sql = "SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn WHERE fk_facturefourn = ".$invoiceId;
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$this->db->free($resql);
			return $obj && $obj->total !== null ? (float) $obj->total : 0.0;
		}

		return 0.0;
	}

	/**
	 * Load existing bank movements in the statement period, indexed by rounded amount.
	 *
	 * @param  array $lines Imported lines (used for the date window)
	 * @return array
	 */
	protected function loadBankMovements($lines)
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
		$dateMin = date('Y-m-d', strtotime($dates[0].' -90 days'));
		$dateMax = date('Y-m-d', strtotime($dates[count($dates) - 1].' +90 days'));

		$sql = "SELECT b.rowid, b.datev, b.dateo, b.amount, b.label, ba.ref as accountref, ba.label as accountlabel";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank as b";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account";
		$sql .= " WHERE b.datev BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)."'";
		$sql .= " AND ba.entity IN (".getEntity('bank_account', 1).")";
		// Skip movements created by BankSync itself (payments booked from this
		// module carry a "BankSync <ref>" label) so they never shadow real matches.
		$sql .= " AND b.label NOT LIKE 'BankSync %'";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$this->addToIndex($index, round((float) $obj->amount, 2), array(
					'id' => (int) $obj->rowid,
					'label' => (string) $obj->label,
					'url' => '/compta/bank/line.php?rowid='.(int) $obj->rowid,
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
	 * Load recorded payments (not yet matched to a bank movement) in the statement period.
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

		$sql = "SELECT p.rowid, p.datep, p.amount, p.fk_paiement, pt.ref as typeref";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as pt ON pt.id = p.fk_paiement";
		$sql .= " WHERE p.entity IN (".getEntity('payment', 1).")";
		$sql .= " AND p.datep BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)." 23:59:59'";
		// Cash payments never touch a bank account, so they can never be a
		// candidate match for a bank line of the statement.
		$sql .= " AND (pt.code IS NULL OR pt.code <> 'CASH')";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$this->addToIndex($index, round((float) $obj->amount, 2), array(
					'id' => (int) $obj->rowid,
					'label' => 'payment_'.$obj->rowid,
					'url' => '/compta/paiement/card.php?id='.(int) $obj->rowid,
					'amount' => (float) $obj->amount,
					'date' => substr((string) $obj->datep, 0, 10),
					'type' => 'payment',
					'direction' => 'in',
				));
			}
			$this->db->free($resql);
		}

		return $index;
	}

	/**
	 * Append a candidate to the amount index.
	 *
	 * @param  array  $index  Index (modified by reference)
	 * @param  string $amount Rounded amount key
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
	 * Classify a single line against all candidate sets.
	 *
	 * @param  array $line         Imported line
	 * @param  array $invoiceIndex Open invoice index
	 * @param  array $bankIndex    Bank movement index
	 * @param  array $paymentIndex Payment index
	 * @return array array('status'=>..., 'match_type'=>..., 'match_id'=>..., 'match_label'=>..., 'match_score'=>...)
	 */
	protected function classify($line, $invoiceIndex, $bankIndex, $paymentIndex)
	{
		$amountKey = (string) round($line['amount'], 2);
		$absKey = (string) round(abs($line['amount']), 2);
		$best = null;

		if ($this->isTransfer($line)) {
			// Transfers keep their status but still carry the closest Dolibarr
			// document (invoice, payment or bank movement) so the transfer
			// review list can compare both sides.
			$best = $this->pickBest($line, $this->candidatesFor($bankIndex, $amountKey, $absKey, $line['amount']), 'bank', $best);
			$best = $this->pickBest($line, $this->candidatesFor($invoiceIndex, $absKey, $amountKey, $line['amount']), 'invoice', $best);
			$best = $this->pickBest($line, $this->candidatesFor($paymentIndex, $amountKey, $absKey, $line['amount']), 'payment', $best);
			if ($best !== null) {
				return array(
					'status' => 'transfer',
					'match_type' => $best['type'],
					'match_id' => $best['candidate']['id'],
					'match_label' => $best['candidate']['label'],
					'match_score' => $best['score'],
				);
			}
			return array('status' => 'transfer', 'match_type' => 'transfer', 'match_id' => 0, 'match_label' => '', 'match_score' => 0);
		}

		$best = $this->pickBest($line, $this->candidatesFor($bankIndex, $amountKey, $absKey, $line['amount']), 'bank', $best);
		$best = $this->pickBest($line, $this->candidatesFor($invoiceIndex, $absKey, $amountKey, $line['amount']), 'invoice', $best);
		$best = $this->pickBest($line, $this->candidatesFor($paymentIndex, $amountKey, $absKey, $line['amount']), 'payment', $best);

		if ($best === null) {
			return array('status' => 'discrepancy', 'match_type' => null, 'match_id' => 0, 'match_label' => '', 'match_score' => 0);
		}

		if ($best['score'] >= 85) {
			$status = 'verified';
		} else {
			$status = 'suggested';
		}

		return array(
			'status' => $status,
			'match_type' => $best['type'],
			'match_id' => $best['candidate']['id'],
			'match_label' => $best['candidate']['label'],
			'match_score' => $best['score'],
		);
	}

	/**
	 * Collect candidates with a matching amount (exact or opposite sign).
	 *
	 * @param  array  $index    Amount index
	 * @param  string $primary  Exact key
	 * @param  string $opposite Opposite sign key
	 * @param  float  $amount   Line amount
	 * @return array
	 */
	protected function candidatesFor($index, $primary, $opposite, $amount)
	{
		$candidates = array();
		if (isset($index[$primary])) {
			$candidates = $index[$primary];
		}
		if (isset($index[$opposite])) {
			foreach ($index[$opposite] as $c) {
				$candidates[] = $c;
			}
		}

		return $candidates;
	}

	/**
	 * Score one candidate group and keep the best proposal.
	 *
	 * @param  array  $line       Imported line
	 * @param  array  $candidates Candidate list
	 * @param  string $type       Candidate type (bank/invoice/payment)
	 * @param  array|null $best   Current best proposal
	 * @return array|null
	 */
	protected function pickBest($line, $candidates, $type, $best)
	{
		foreach ($candidates as $candidate) {
			$score = $this->score($line, $candidate, $type);
			if ($score < 30) {
				continue;
			}
			if ($best === null || $score > $best['score']) {
				$best = array('type' => $type, 'candidate' => $candidate, 'score' => $score);
			}
		}

		return $best;
	}

	/**
	 * Compute similarity score between a line and a candidate (0-100).
	 *
	 * @param  array  $line      Imported line
	 * @param  array  $candidate Candidate
	 * @param  string $type      Candidate type
	 * @return int
	 */
	protected function score($line, $candidate, $type)
	{
		$score = 0;
		$amount = (float) $line['amount'];
		$expected = (float) $candidate['amount'];

		if (abs($amount - $expected) <= $this->amountTolerance) {
			$score += 40;
		} elseif (abs(abs($amount) - abs($expected)) <= $this->amountTolerance) {
			$score += 25;
		} else {
			return 0;
		}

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
		if ($type === 'invoice') {
			$nameSim = $this->nameSimilarity($line['counterparty_name'], $candidate['socname']);
			$nameScore = $nameSim * 30;
			if ($nameSim >= 0.9) {
				// Clear name match: push the score above the auto-verify threshold.
				$nameScore += 10;
			}
			if ($line['reference'] !== '' && $candidate['label'] !== '' && stripos($line['description'].' '.$line['reference'], preg_replace('/^(customer|supplier)_/', '', $candidate['label'])) !== false) {
				$nameScore += 10;
			}
		} elseif ($type === 'bank') {
			$nameScore = $this->textSimilarity($line['description'].' '.$line['counterparty_name'], $candidate['label']) * 15;
		} else {
			$nameScore = 10;
		}
		$score += min(40, $nameScore);

		return min(100, $score);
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
	 * Lowercase alphanumerical normalization.
	 *
	 * @param  string $text Text
	 * @return string
	 */
	protected function normalizeText($text)
	{
		$text = mb_strtolower((string) $text);
		$text = iconv('UTF-8', 'ASCII//TRANSLIT', $text);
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
		$sql .= " match_label = '".$this->db->escape($decision['match_label'])."',";
		$sql .= " match_score = ".((float) $decision['match_score']);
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
	 * List Dolibarr payments in the statement period that have no imported counterpart.
	 * (Orphan payments: recorded in Dolibarr but absent from the statement.)
	 *
	 * @param  int $importId Import rowid
	 * @return array
	 */
	public function getOrphanPayments($importId)
	{
		$importId = (int) $importId;
		$orphans = array();

		$sqlRange = "SELECT MIN(date_op) as dmin, MAX(date_op) as dmax FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".$importId;
		$resql = $this->db->query($sqlRange);
		if (!$resql) {
			return $orphans;
		}
		$obj = $this->db->fetch_object($resql);
		$this->db->free($resql);
		if (!$obj || empty($obj->dmin)) {
			return $orphans;
		}

		$dateMin = date('Y-m-d', strtotime($obj->dmin.' -30 days'));
		$dateMax = date('Y-m-d', strtotime($obj->dmax.' +30 days'));

		$sql = "SELECT p.rowid, p.datep, p.amount, p.num_payment";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as pt ON pt.id = p.fk_paiement";
		$sql .= " WHERE p.entity IN (".getEntity('payment', 1).")";
		$sql .= " AND p.datep BETWEEN '".$this->db->escape($dateMin)."' AND '".$this->db->escape($dateMax)." 23:59:59'";
		// Cash payments never touch a bank account: they are not orphans of
		// a bank statement and must not appear in this list.
		$sql .= " AND (pt.code IS NULL OR pt.code <> 'CASH')";
		$sql .= " AND NOT EXISTS (";
		$sql .= "   SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as bl";
		$sql .= "   WHERE bl.fk_import = ".$importId." AND bl.match_type = 'payment' AND bl.match_id = p.rowid";
		$sql .= " )";
		$sql .= " AND NOT EXISTS (";
		$sql .= "   SELECT 1 FROM ".MAIN_DB_PREFIX."bank_url as bu WHERE bu.type = 'payment' AND bu.url_id = p.rowid";
		$sql .= " )";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($o = $this->db->fetch_object($resql)) {
				$orphans[] = array(
					'id' => (int) $o->rowid,
					'date' => substr((string) $o->datep, 0, 10),
					'amount' => (float) $o->amount,
					'num' => (string) $o->num_payment,
					'url' => '/compta/paiement/card.php?id='.(int) $o->rowid,
				);
			}
			$this->db->free($resql);
		}

		return $orphans;
	}
}
