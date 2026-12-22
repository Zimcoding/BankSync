<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/lib/banksync.compare.lib.php
 * \ingroup banksync
 * \brief   One statement per month, and the comparison bank statement <-> Dolibarr bank account per month.
 */

require_once __DIR__.'/../class/banksyncmatcher.class.php';

/**
 * Months (YYYY-MM) an import has lines in, oldest first. Empty for CODA: the bank numbers those statements itself.
 *
 * @param DoliDB $db       Database handler
 * @param int    $importId Import id
 * @return string[]
 */
function banksyncImportMonths($db, $importId)
{
	$resql = $db->query("SELECT mapping FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $importId));
	$obj = $resql ? $db->fetch_object($resql) : null;
	if (!$obj || strpos((string) $obj->mapping, '"format":"coda"') !== false) {
		return array();
	}
	$months = array();
	$resql = $db->query("SELECT DISTINCT date_op FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $importId)." AND date_op IS NOT NULL");
	while ($resql && ($o = $db->fetch_object($resql))) {
		$months[substr((string) $o->date_op, 0, 7)] = 1;
	}
	ksort($months);
	return array_map('strval', array_keys($months));
}

/**
 * Split an import into one statement per month, numbered YYYYMM. Lines keep everything (matches, bookings, ignored).
 * A month that already has its own statement on the same account gets the lines added. Dolibarr bank entries that were
 * reconciled with the old number of this import get the number of their month.
 *
 * @param DoliDB    $db       Database handler
 * @param Translate $langs    Langs
 * @param int       $importId Import id
 * @return array{ok:bool,error:string,id:int,months:int,renumbered:int} id = statement of the last month
 */
function banksyncSplitByMonth($db, $langs, $importId)
{
	global $conf;

	$importId = (int) $importId;
	$res = array('ok' => false, 'error' => '', 'id' => $importId, 'months' => 0, 'renumbered' => 0);

	$resql = $db->query("SELECT rowid, ref, entity, fk_bank_account, statement_ref FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".$importId." AND entity = ".((int) $conf->entity));
	$import = $resql ? $db->fetch_object($resql) : null;
	$months = banksyncImportMonths($db, $importId);
	if (!$import || empty($months)) {
		$res['error'] = $langs->trans("BankSyncSplitNothing");
		return $res;
	}
	$oldRef = trim((string) $import->statement_ref);
	$accountId = (int) $import->fk_bank_account;
	$regex = getDolGlobalString('BANK_STATEMENT_REGEX_RULE');
	if ($regex !== '' && !preg_match('/'.$regex.'/', str_replace('-', '', $months[0]))) {
		$res['error'] = $langs->trans("ErrorBankStatementNameMustFollowRegex", $regex);
		return $res;
	}

	$db->begin();
	$ok = true;
	$originalUsed = false;
	$targets = array();
	foreach (array_reverse($months) as $month) {
		$number = str_replace('-', '', $month);
		$first = $month.'-01';
		$last = date('Y-m-t', strtotime($first));
		$between = "date_op BETWEEN '".$db->escape($first)."' AND '".$db->escape($last)."'";

		// Statement of this month that already exists on the account (and holds only this month)
		$target = 0;
		$sql = "SELECT i.rowid FROM ".MAIN_DB_PREFIX."banksync_import as i WHERE i.entity = ".((int) $conf->entity)." AND i.fk_bank_account = ".$accountId;
		$sql .= " AND i.statement_ref = '".$db->escape($number)."' AND i.rowid <> ".$importId;
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as l WHERE l.fk_import = i.rowid AND (l.date_op < '".$db->escape($first)."' OR l.date_op > '".$db->escape($last)."'))";
		$sql .= " ORDER BY i.rowid";
		$resql = $db->query($sql);
		while ($resql && !$target && ($o = $db->fetch_object($resql))) {
			if (banksyncImportMonths($db, (int) $o->rowid)) {
				$target = (int) $o->rowid;
			}
		}
		if (!$target && !$originalUsed) {
			$target = $importId;	// the import itself stays as the statement of its last month
			$originalUsed = true;
			$ok = $ok && $db->query("UPDATE ".MAIN_DB_PREFIX."banksync_import SET statement_ref = '".$db->escape($number)."' WHERE rowid = ".$importId);
		} elseif (!$target) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."banksync_import (ref, entity, fk_bank_account, statement_ref, filename, status, mapping, date_import, fk_user_creat, datec)";
			$sql .= " SELECT '".$db->escape(substr($import->ref, 0, 22).'-'.$number)."', entity, fk_bank_account, '".$db->escape($number)."', filename, status, mapping, date_import, fk_user_creat, datec";
			$sql .= " FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".$importId;
			$ok = $ok && $db->query($sql);
			$target = $ok ? (int) $db->last_insert_id(MAIN_DB_PREFIX.'banksync_import') : 0;
			$ok = $ok && ($target > 0);
		}
		if ($ok && $oldRef !== '' && $oldRef !== $number) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."bank SET num_releve = '".$db->escape($number)."' WHERE fk_account = ".$accountId." AND rappro = 1 AND num_releve = '".$db->escape($oldRef)."'";
			$sql .= " AND rowid IN (SELECT fk_bank FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".$importId." AND fk_bank > 0 AND ".$between.")";
			$resql = $db->query($sql);
			$ok = (bool) $resql;
			$res['renumbered'] += $ok ? (int) $db->affected_rows($resql) : 0;
		}
		if ($ok && $target != $importId) {
			$ok = (bool) $db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET fk_import = ".$target." WHERE fk_import = ".$importId." AND ".$between);
		}
		if (!$ok) {
			break;
		}
		$targets[] = $target;
	}
	if ($ok && !$originalUsed) {
		// Every month went to a statement that existed: the import is empty
		$ok = (bool) $db->query("DELETE FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".$importId);
	}
	if (!$ok) {
		$res['error'] = $db->lasterror();
		$db->rollback();
		return $res;
	}
	foreach ($targets as $target) {
		$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $target));
		$o = $resql ? $db->fetch_object($resql) : null;
		$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_import SET nb_lines = ".($o ? (int) $o->nb : 0)." WHERE rowid = ".((int) $target));
		banksyncRefreshImportCounters($db, $target);
	}
	$db->commit();

	$res['ok'] = true;
	$res['id'] = $targets[0];
	$res['months'] = count($targets);
	return $res;
}

/**
 * Load all statement lines and all Dolibarr bank entries of an account and compare them per month.
 *
 * @param DoliDB $db        Database handler
 * @param int    $accountId Bank account
 * @return array            See banksyncCompareCompute()
 */
function banksyncCompare($db, $accountId)
{
	global $conf;

	$lines = array();
	$sql = "SELECT l.rowid, l.fk_import, l.date_op, l.amount, l.balance, l.counterparty_name, l.description, l.status, l.match_type, l.match_id, l.fk_bank";
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import";
	$sql .= " WHERE i.entity = ".((int) $conf->entity)." AND i.fk_bank_account = ".((int) $accountId)." AND l.date_op IS NOT NULL ORDER BY l.rowid";
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$lines[(int) $o->rowid] = array(
			'rowid' => (int) $o->rowid, 'import' => (int) $o->fk_import, 'date' => substr((string) $o->date_op, 0, 10), 'amount' => (float) $o->amount,
			'balance' => ($o->balance === null || $o->balance === '') ? null : (float) $o->balance, 'name' => (string) $o->counterparty_name, 'text' => (string) $o->description,
			'status' => (string) $o->status, 'match_type' => (string) $o->match_type, 'match_id' => (int) $o->match_id, 'fk_bank' => (int) $o->fk_bank,
		);
	}
	$bank = array();
	$resql = $db->query("SELECT rowid, datev, amount, label, rappro, num_releve FROM ".MAIN_DB_PREFIX."bank WHERE fk_account = ".((int) $accountId)." ORDER BY datev, rowid");
	while ($resql && ($o = $db->fetch_object($resql))) {
		$bank[(int) $o->rowid] = array('rowid' => (int) $o->rowid, 'date' => substr((string) $o->datev, 0, 10), 'amount' => (float) $o->amount, 'label' => (string) $o->label, 'rappro' => (int) $o->rappro, 'num_releve' => (string) $o->num_releve);
	}
	$tolerance = getDolGlobalInt('BANKSYNC_DATE_TOLERANCE');
	return banksyncCompareCompute($lines, $bank, $tolerance ? $tolerance : 3);
}

/**
 * Compare statement lines with Dolibarr bank entries, per month, over the period the statements cover.
 *
 * Every line is paired with its entry: linked, else suggested by the matcher, else same amount within the date tolerance.
 * What is left over is what makes the two diverge. For each month:
 * difference (statement - Dolibarr) = only on the statement - only in Dolibarr + pairs with another amount or month.
 *
 * @param array $lines     Statement lines by id
 * @param array $bank      Bank entries of the account by id
 * @param int   $tolerance Days
 * @return array from, to, hasbalance, startdiff, firstbad (month or ''), months (YYYY-MM => ...)
 */
function banksyncCompareCompute($lines, $bank, $tolerance)
{
	$res = array('from' => '', 'to' => '', 'hasbalance' => false, 'startdiff' => null, 'firstbad' => '', 'months' => array());
	if (empty($lines)) {
		return $res;
	}
	$dates = array_column($lines, 'date');
	$from = $res['from'] = min($dates);
	$to = $res['to'] = max($dates);

	for ($m = substr($from, 0, 7); $m <= substr($to, 0, 7); $m = date('Y-m', strtotime($m.'-01 +1 month'))) {
		$res['months'][$m] = array('stmt' => 0.0, 'doli' => 0.0, 'nblines' => 0, 'imports' => array(), 'only_stmt' => array(), 'only_doli' => array(), 'other' => array(), 'unlinked' => array(), 'missing' => 0.0, 'balance' => null, 'dolibalance' => null);
	}
	$months = &$res['months'];

	// 1. Pairs line => entry: linked, then suggested, then same amount within the tolerance (closest date first)
	$pair = array();
	$used = array();
	$sure = array();
	foreach ($lines as $id => $l) {
		if ($l['fk_bank'] > 0 && isset($bank[$l['fk_bank']]) && !isset($used[$l['fk_bank']])) {
			$pair[$id] = $l['fk_bank'];
			$used[$l['fk_bank']] = $id;
			$sure[$id] = true;
		}
	}
	foreach ($lines as $id => $l) {
		if (!isset($pair[$id]) && $l['status'] != 'ignored' && $l['match_type'] == 'bank' && isset($bank[$l['match_id']]) && !isset($used[$l['match_id']])) {
			$pair[$id] = $l['match_id'];
			$used[$l['match_id']] = $id;
		}
	}
	$free = array();
	foreach ($bank as $bid => $b) {
		if (!isset($used[$bid])) {
			$free[(string) round($b['amount'] * 100)][] = $bid;
		}
	}
	$candidates = array();
	foreach ($lines as $id => $l) {
		$key = (string) round($l['amount'] * 100);
		if (isset($pair[$id]) || $l['status'] == 'ignored' || empty($free[$key])) {
			continue;
		}
		foreach ($free[$key] as $bid) {
			$days = banksyncDaysBetween($l['date'], $bank[$bid]['date']);
			if ($days <= $tolerance) {
				$candidates[] = array($days, $id, $bid);
			}
		}
	}
	sort($candidates);
	foreach ($candidates as $c) {
		if (!isset($pair[$c[1]]) && !isset($used[$c[2]])) {
			$pair[$c[1]] = $c[2];
			$used[$c[2]] = $c[1];
		}
	}

	// 2. Statement side
	$cancelled = array();
	foreach ($lines as $id => $l) {
		$m = substr($l['date'], 0, 7);
		$months[$m]['stmt'] += $l['amount'];
		$months[$m]['nblines']++;
		$months[$m]['imports'][$l['import']] = $l['import'];
		if (!isset($pair[$id])) {
			if ($l['status'] == 'ignored' && $l['match_type'] == 'cancel') {
				$cancelled[$m][] = $l;
				continue;
			}
			$l['reason'] = ($l['status'] == 'ignored') ? 'ignored' : ($l['fk_bank'] < 0 ? 'oldversion' : ($l['fk_bank'] > 0 ? 'deleted' : 'notbooked'));
			$months[$m]['only_stmt'][] = $l;
			continue;
		}
		$b = $bank[$pair[$id]];
		$bm = ($b['date'] >= $from && $b['date'] <= $to) ? substr($b['date'], 0, 7) : '';
		if ($bm !== $m || abs($l['amount'] - $b['amount']) >= 0.005) {
			$months[$m]['other'][] = array('line' => $l, 'bank' => $b, 'effect' => round($l['amount'] - ($bm === $m ? $b['amount'] : 0), 2));
			if ($bm !== $m && $bm !== '') {
				$months[$bm]['other'][] = array('line' => $l, 'bank' => $b, 'effect' => round(-$b['amount'], 2));
			}
		}
		if (!isset($sure[$id])) {
			$months[$m]['unlinked'][] = array('line' => $l, 'bank' => $b);
		}
	}
	// Lines cancelled out against each other only matter when the two sides are in different months
	foreach ($cancelled as $m => $list) {
		if (abs(array_sum(array_column($list, 'amount'))) >= 0.005) {
			foreach ($list as $l) {
				$l['reason'] = 'cancelled';
				$months[$m]['only_stmt'][] = $l;
			}
		}
	}

	// 3. Dolibarr side
	$start = 0.0;
	foreach ($bank as $bid => $b) {
		if ($b['date'] < $from) {
			$start += $b['amount'];
		}
		if ($b['date'] < $from || $b['date'] > $to) {
			continue;
		}
		$m = substr($b['date'], 0, 7);
		$months[$m]['doli'] += $b['amount'];
		if (!isset($used[$bid])) {
			// Same amount on an entry that does have its statement line, a few days apart: probably booked twice
			$b['double'] = 0;
			foreach ($used as $otherId => $lineId) {
				if (abs($bank[$otherId]['amount'] - $b['amount']) < 0.005 && banksyncDaysBetween($bank[$otherId]['date'], $b['date']) <= 7) {
					$b['double'] = $otherId;
					break;
				}
			}
			$months[$m]['only_doli'][] = $b;
		}
	}

	// 4. Balances of the bank (when the files have them): last line of each month
	$perImport = array();
	foreach ($lines as $l) {
		if ($l['balance'] !== null) {
			$perImport[$l['import']][] = $l;
		}
	}
	$lastDate = array();
	$opening = null;
	foreach ($perImport as $list) {
		$list = BankSyncMatcher::orderLines($list);
		if ($opening === null && $list[0]['date'] == $from) {
			$opening = round($list[0]['balance'] - $list[0]['amount'], 2);
		}
		foreach ($list as $l) {
			$m = substr($l['date'], 0, 7);
			if (!isset($lastDate[$m]) || $l['date'] >= $lastDate[$m]) {
				$lastDate[$m] = $l['date'];
				$months[$m]['balance'] = $l['balance'];
			}
		}
	}
	$res['hasbalance'] = !empty($perImport);
	if ($opening !== null) {
		$res['startdiff'] = round($opening - $start, 2);
	}

	// 5. Totals, running balance, missing statement lines, first month that diverges
	$running = $start;
	$expected = $opening;
	foreach ($months as $m => $data) {
		$stmt = round($data['stmt'], 2);
		$doli = round($data['doli'], 2);
		$running += $doli;
		$months[$m]['stmt'] = $stmt;
		$months[$m]['doli'] = $doli;
		$months[$m]['diff'] = round($stmt - $doli, 2);
		$months[$m]['dolibalance'] = round($running, 2);
		$expected = ($expected === null) ? null : $expected + $stmt;
		if ($data['balance'] !== null) {
			if ($expected !== null && abs($data['balance'] - $expected) >= 0.005) {
				$months[$m]['missing'] = round($data['balance'] - $expected, 2);
			}
			$expected = $data['balance'];
		}
		$months[$m]['bad'] = (abs($months[$m]['diff']) >= 0.005 || $data['only_stmt'] || $data['only_doli'] || $data['other'] || abs($months[$m]['missing']) >= 0.005);
		if ($months[$m]['bad'] && $res['firstbad'] === '') {
			$res['firstbad'] = $m;
		}
	}
	return $res;
}

/**
 * Whole days between two dates.
 *
 * @param string $a YYYY-MM-DD
 * @param string $b YYYY-MM-DD
 * @return int
 */
function banksyncDaysBetween($a, $b)
{
	return (int) round(abs(strtotime($a.' 12:00:00') - strtotime($b.' 12:00:00')) / 86400);
}
