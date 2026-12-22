<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    banksync/lib/banksync.booking.lib.php
 * \ingroup banksync
 * \brief   Booking of statement lines into Dolibarr: invoice payments, internal transfers
 *          and the core bank reconciliation (statement number + reconciled flag).
 *
 * A statement line is booked at most once: banksync_line.fk_bank holds the Dolibarr bank line it
 * produced or was reconciled with. Every booking first claims the line with an UPDATE on
 * fk_bank = 0, inside the same transaction, so a double click or two users cannot book it twice.
 */

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

/**
 * Is the user allowed to book payments for this invoice type and to write bank lines?
 *
 * @param  User   $user        User
 * @param  string $invoiceType customer or supplier
 * @return bool
 */
function banksyncCanPay($user, $invoiceType)
{
	if (!$user->hasRight('banque', 'modifier')) {
		return false;
	}
	if ($invoiceType == 'customer') {
		return (bool) $user->hasRight('facture', 'paiement');
	}
	// Supplier payments: new rights model (supplier_invoice) or the old one (fournisseur facture)
	return (bool) ($user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer'));
}

/**
 * Invoice type (customer/supplier) of a stored match, or '' when the match is not an invoice.
 *
 * @param  string $matchType banksync_line.match_type
 * @return string
 */
function banksyncInvoiceTypeOfMatch($matchType)
{
	if ($matchType == 'invoice') {
		return 'customer';
	}
	if ($matchType == 'invoice_supplier') {
		return 'supplier';
	}
	return '';
}

/**
 * Statement reference of an import (used as Dolibarr num_releve), '' if none.
 *
 * @param  DoliDB $db       Database handler
 * @param  int    $importId Import id
 * @return string
 */
function banksyncStatementRef($db, $importId)
{
	$resql = $db->query("SELECT statement_ref FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $importId));
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? trim((string) $obj->statement_ref) : '';
}

/**
 * Claim a statement line for booking (inside the caller's transaction).
 *
 * @param  DoliDB $db     Database handler
 * @param  int    $lineId Line id
 * @return bool           False when the line was already booked
 */
function banksyncClaimLine($db, $lineId)
{
	global $conf;

	$resql = $db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET fk_bank = -1 WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND (fk_bank IS NULL OR fk_bank = 0)");
	return ($resql && $db->affected_rows($resql) == 1);
}

/**
 * Why a statement line cannot be booked or linked, with a link to the line that is in the way. HTML.
 *
 * @param DoliDB    $db     Database handler
 * @param Translate $langs  Langs
 * @param object    $line   Statement line (rowid, fk_import)
 * @param int       $bankId Dolibarr bank entry the line should be linked to, 0 if none
 * @return string
 */
function banksyncConflictText($db, $langs, $line, $bankId = 0)
{
	$url = dol_buildpath('/banksync/line.php', 1).'?lineid=';
	$resql = $db->query("SELECT fk_bank FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid = ".((int) $line->rowid));
	$o = $resql ? $db->fetch_object($resql) : null;
	if ($o && (int) $o->fk_bank != 0) {
		return $langs->trans("BankSyncConflictThisLine").' <a href="'.$url.((int) $line->rowid).'">'.$langs->trans("BankSyncConflictOpen").'</a>';
	}
	if ($bankId > 0) {
		$sql = "SELECT l.rowid, l.date_op, l.amount, l.counterparty_name, i.ref, i.statement_ref FROM ".MAIN_DB_PREFIX."banksync_line as l INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import";
		$sql .= " WHERE l.fk_bank = ".((int) $bankId)." AND l.rowid <> ".((int) $line->rowid);
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		if ($o) {
			$what = dol_print_date($db->jdate($o->date_op), 'day').', '.price($o->amount).', '.dol_escape_htmltag($o->counterparty_name);
			return $langs->trans("BankSyncConflictOtherLine", $what, dol_escape_htmltag($o->statement_ref != '' ? $o->statement_ref : $o->ref)).' <a href="'.$url.((int) $o->rowid).'">'.$langs->trans("BankSyncConflictOpen").'</a>';
		}
		$sql = "SELECT b.fk_account, ba.label, i.fk_bank_account FROM ".MAIN_DB_PREFIX."bank as b LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account, ".MAIN_DB_PREFIX."banksync_import as i";
		$sql .= " WHERE b.rowid = ".((int) $bankId)." AND i.rowid = ".((int) $line->fk_import);
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		if (!$o) {
			return $langs->trans("BankSyncConflictDeleted");
		}
		if ((int) $o->fk_account != (int) $o->fk_bank_account) {
			return $langs->trans("BankSyncConflictOtherAccount", dol_escape_htmltag($o->label)).' <a href="'.DOL_URL_ROOT.'/compta/bank/line.php?rowid='.((int) $bankId).'">'.$langs->trans("BankSyncConflictOpen").'</a>';
		}
	}
	return $langs->trans("BankSyncErrorLineAlreadyBooked");
}

/**
 * Put a booked line back to "to link". Nothing is deleted in Dolibarr: the bank entry stays, and when it was
 * reconciled with this statement that is undone, so it can be linked again.
 *
 * @param DoliDB    $db    Database handler
 * @param User      $user  User
 * @param Translate $langs Langs
 * @param object    $line  Statement line (rowid, fk_import, fk_bank)
 * @return string          Error message, '' when done
 */
function banksyncUnlinkLine($db, $user, $langs, $line)
{
	global $conf;

	$db->begin();
	$bankId = (int) $line->fk_bank;
	if ($bankId > 0) {
		$resql = $db->query("SELECT rappro, num_releve FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".$bankId);
		$b = $resql ? $db->fetch_object($resql) : null;
		if ($b && !empty($b->rappro) && (string) $b->num_releve === banksyncStatementRef($db, $line->fk_import)) {
			if (!$user->hasRight('banque', 'consolidate')) {
				$db->rollback();
				return $langs->trans("BankSyncUnlinkNoRight");
			}
			// Core has no method to undo a reconciliation; its bank entry card does the same update
			if (!$db->query("UPDATE ".MAIN_DB_PREFIX."bank SET rappro = 0, num_releve = NULL WHERE rowid = ".$bankId)) {
				$error = $db->lasterror();
				$db->rollback();
				return $error;
			}
		}
	}
	$ok = $db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = NULL WHERE transfer_pair = ".((int) $line->rowid)." AND entity = ".((int) $conf->entity));
	$ok = $ok && $db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET ".banksyncResetSql()." WHERE rowid = ".((int) $line->rowid)." AND entity = ".((int) $conf->entity));
	if (!$ok) {
		$error = $db->lasterror();
		$db->rollback();
		return $error;
	}
	$db->commit();
	return '';
}

/**
 * SET part that puts a statement line back to "to link".
 *
 * @return string
 */
function banksyncResetSql()
{
	return "status = 'discrepancy', fk_bank = 0, match_type = NULL, match_id = 0, match_label = '', match_score = 0, fk_account_transfer = NULL, transfer_pair = NULL";
}

/**
 * Lines whose Dolibarr bank entry was deleted go back to "to link"; otherwise they would stay "booked" forever.
 *
 * @param DoliDB $db       Database handler
 * @param int    $importId Import id
 * @return int             Number of lines
 */
function banksyncReleaseDeleted($db, $importId)
{
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET ".banksyncResetSql();
	$sql .= " WHERE fk_import = ".((int) $importId)." AND fk_bank > 0 AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."bank as b WHERE b.rowid = ".MAIN_DB_PREFIX."banksync_line.fk_bank)";
	$resql = $db->query($sql);
	$nb = $resql ? (int) $db->affected_rows($resql) : 0;
	if ($nb > 0) {
		banksyncRefreshImportCounters($db, $importId);
	}
	return $nb;
}

/**
 * Mark a Dolibarr bank line reconciled with the statement reference (core reconciliation).
 * Skipped (returns 0) without statement reference or without the reconcile right.
 *
 * @param  DoliDB $db        Database handler
 * @param  User   $user      User
 * @param  int    $bankLineId Dolibarr bank line (llx_bank.rowid)
 * @param  string $statement Statement reference (num_releve)
 * @param  string $error     Error message (out)
 * @return int               1 reconciled, 0 skipped, -1 error
 */
function banksyncReconcileBankLine($db, $user, $bankLineId, $statement, &$error)
{
	global $langs;

	if ($statement === '' || $bankLineId <= 0 || !$user->hasRight('banque', 'consolidate')) {
		return 0;
	}
	// Check the core statement rule first: update_conciliation() would leave its transaction open on this error.
	$regex = getDolGlobalString('BANK_STATEMENT_REGEX_RULE');
	if ($regex !== '' && !preg_match('/'.$regex.'/', $statement)) {
		$error = $langs->trans("ErrorBankStatementNameMustFollowRegex", $regex);
		return -1;
	}
	$bankline = new AccountLine($db);
	if ($bankline->fetch($bankLineId) <= 0) {
		$error = $langs->trans("BankSyncErrorBankLineNotFound");
		return -1;
	}
	if (!empty($bankline->rappro)) {
		return 1;
	}
	$bankline->num_releve = $statement;
	if ($bankline->update_conciliation($user, 0, 1) < 0) {
		$error = $bankline->error ? $bankline->error : implode(', ', $bankline->errors);
		return -1;
	}
	return 1;
}

/**
 * Store the booked bank line on the statement line, mark it verified and reconcile it.
 *
 * @param  DoliDB $db         Database handler
 * @param  User   $user       User
 * @param  object $line       Statement line (rowid, fk_import)
 * @param  int    $bankLineId Dolibarr bank line
 * @param  array  $match      match_type, match_id, match_label
 * @param  string $error      Error (out)
 * @return int                Reconcile result (1, 0) or -1 on error
 */
function banksyncFinishLine($db, $user, $line, $bankLineId, $match, &$error)
{
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified', fk_bank = ".((int) $bankLineId);
	if (!empty($match)) {
		$sql .= ", match_type = '".$db->escape($match['match_type'])."', match_id = ".((int) $match['match_id']).", match_label = '".$db->escape($match['match_label'])."'";
	}
	$sql .= " WHERE rowid = ".((int) $line->rowid);
	if (!$db->query($sql)) {
		$error = $db->lasterror();
		return -1;
	}
	return banksyncReconcileBankLine($db, $user, $bankLineId, banksyncStatementRef($db, $line->fk_import), $error);
}

/**
 * Create the payment of one invoice (customer or supplier, credit notes included) from a statement line,
 * put it on the statement's bank account, close the invoice when nothing is left to pay and reconcile.
 *
 * Refused when the line was already booked, when the money goes the wrong way for this invoice
 * or when the line amount is more than what is left to pay.
 *
 * @param DoliDB    $db          Database handler
 * @param User      $user        User
 * @param Translate $langs       Langs
 * @param string    $invoiceType customer or supplier
 * @param int       $invoiceId   Invoice id
 * @param object    $line        Statement line (rowid, fk_import, date_op, amount, description, counterparty_name)
 * @param int       $accountId   Bank account of the statement
 * @param string    $paymentMode Payment mode code (c_paiement.code)
 * @return array ok, paymentRef, invoiceRef, paid, amount, reconciled, error
 */
function banksyncCreatePayment($db, $user, $langs, $invoiceType, $invoiceId, $line, $accountId, $paymentMode)
{
	$result = array('ok' => false, 'paymentRef' => '', 'invoiceRef' => '', 'paid' => false, 'amount' => 0.0, 'reconciled' => 0, 'error' => '');

	if ($invoiceType != 'customer' && $invoiceType != 'supplier') {
		$result['error'] = $langs->trans("BankSyncErrorNoInvoiceSelected");
		return $result;
	}
	if (!banksyncCanPay($user, $invoiceType)) {
		$result['error'] = $langs->trans("BankSyncErrorNoPaymentRight");
		return $result;
	}
	$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
	if ($paymentModeId <= 0) {
		$result['error'] = $langs->trans("BankSyncErrorPaymentModeNotFound", $paymentMode);
		return $result;
	}

	if ($invoiceType == 'customer') {
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$invoice = new Facture($db);
		$paiement = new Paiement($db);
		$bankMode = 'payment';
	} else {
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		$invoice = new FactureFournisseur($db);
		$paiement = new PaiementFourn($db);
		$bankMode = 'payment_supplier';
	}
	if ($invoice->fetch($invoiceId) <= 0 || $invoice->status != $invoice::STATUS_VALIDATED || !empty($invoice->paye)) {
		$result['error'] = $langs->trans("BankSyncErrorInvoiceNotOpen");
		return $result;
	}

	// Amount in the invoice's terms: positive pays an invoice, negative refunds a credit note.
	// Customer: money in = paid; supplier: money out = paid.
	$lineAmount = (float) price2num($line->amount, 'MT');
	$payAmount = ($invoiceType == 'customer' ? $lineAmount : -$lineAmount);
	$remain = (float) price2num($invoice->getRemainToPay(), 'MT');
	if ($payAmount == 0.0 || $remain == 0.0 || ($payAmount > 0) != ($remain > 0)) {
		$result['error'] = $langs->trans("BankSyncErrorWrongDirection", $invoice->ref);
		return $result;
	}
	if (abs($payAmount) > abs($remain) + 0.005) {
		$result['error'] = $langs->trans("BankSyncErrorMoreThanRemain", price(abs($lineAmount)), $invoice->ref, price(abs($remain)));
		return $result;
	}

	$db->begin();

	if (!banksyncClaimLine($db, $line->rowid)) {
		$db->rollback();
		$result['error'] = banksyncConflictText($db, $langs, $line);
		return $result;
	}

	$paiement->datepaye = $db->jdate($line->date_op);
	$paiement->amounts = array($invoice->id => $payAmount);
	// Empty: amounts are in the main currency, core converts them for an invoice in another currency
	$paiement->multicurrency_amounts = array();
	$paiement->num_payment = '';
	$paiement->paiementcode = $paymentMode;
	$paiement->paiementid = $paymentModeId;
	$paiement->note_private = '[BankSync] '.dol_trunc($line->counterparty_name.' '.$line->description, 80);
	$paiement->note = $paiement->note_private;

	// 1 = let core close the invoice when nothing is left (credit notes and deposits included)
	$paymentId = $paiement->create($user, 1);
	if ($paymentId < 0) {
		$db->rollback();
		$result['error'] = $langs->trans("BankSyncErrorPaymentFailed").': '.$paiement->error;
		return $result;
	}
	$bankLineId = $paiement->addPaymentToBank($user, $bankMode, '(BankSync) '.$invoice->ref, $accountId, '', '');
	if ($bankLineId <= 0) {
		$db->rollback();
		$result['error'] = $langs->trans("BankSyncErrorBankLinkFailed").': '.$paiement->error;
		return $result;
	}

	$error = '';
	$match = array('match_type' => ($invoiceType == 'customer' ? 'invoice' : 'invoice_supplier'), 'match_id' => $invoice->id, 'match_label' => $invoiceType.'_'.$invoice->ref);
	$rec = banksyncFinishLine($db, $user, $line, $bankLineId, $match, $error);
	if ($rec < 0) {
		$db->rollback();
		$result['error'] = $error;
		return $result;
	}

	$db->commit();

	$invoice->fetch($invoice->id);
	$result['ok'] = true;
	$result['paymentRef'] = !empty($paiement->ref) ? $paiement->ref : (string) $paymentId;
	$result['invoiceRef'] = $invoice->ref;
	$result['paid'] = !empty($invoice->paye);
	$result['amount'] = abs($lineAmount);
	$result['reconciled'] = $rec;
	return $result;
}

/**
 * Recompute the status counters of an import from its lines.
 *
 * @param DoliDB $db       Database handler
 * @param int    $importId Import id
 * @return void
 */
function banksyncRefreshImportCounters($db, $importId)
{
	$counts = array('verified' => 0, 'suggested' => 0, 'discrepancy' => 0, 'transfer' => 0, 'ignored' => 0);
	$resCount = $db->query("SELECT status, COUNT(*) as nb FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $importId)." GROUP BY status");
	if ($resCount) {
		while ($o = $db->fetch_object($resCount)) {
			if (isset($counts[$o->status])) {
				$counts[$o->status] = (int) $o->nb;
			}
		}
		$db->free($resCount);
	}
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_import SET nb_verified = ".((int) $counts['verified']).", nb_suggested = ".((int) $counts['suggested']).", nb_discrepancy = ".((int) $counts['discrepancy']).", nb_transfer = ".((int) $counts['transfer']).", nb_ignored = ".((int) $counts['ignored']);
	$sql .= " WHERE rowid = ".((int) $importId);
	$db->query($sql);
}

/**
 * Largest difference accepted between a payment and the invoices it pays (VAT rounded differently), setup BANKSYNC_PAY_TOLERANCE.
 *
 * @return float
 */
function banksyncPayTolerance()
{
	$t = getDolGlobalString('BANKSYNC_PAY_TOLERANCE', '0.05');
	return max(0.0, (float) price2num($t));
}

/**
 * Core reasons to close a partly paid invoice ("Classify paid" on the invoice card), as code => lang key.
 *
 * @param string $invoiceType customer or supplier
 * @return array<string,string>
 */
function banksyncCloseCodes($invoiceType)
{
	if ($invoiceType == 'supplier') {
		return array('discount_vat' => 'BankSyncClose_discount_vat', 'badsupplier' => 'BankSyncClose_badsupplier', 'other' => 'BankSyncClose_other');
	}
	return array('discount_vat' => 'BankSyncClose_discount_vat', 'badcustomer' => 'BankSyncClose_badcustomer', 'bankcharge' => 'BankSyncClose_bankcharge', 'withholdingtax' => 'BankSyncClose_withholdingtax', 'other' => 'BankSyncClose_other');
}

/**
 * Pay several invoices of one thirdparty with one statement line (one payment, one bank line).
 * Credit notes among them are settled in full first, then the invoices oldest first; the last one may stay partly open.
 * Refused when the invoices are not all customer or all supplier documents of the same thirdparty, when the money
 * goes the wrong way, or when the line amount is more than what the selected documents have left (no overpayment).
 *
 * @param DoliDB    $db          Database handler
 * @param User      $user        User
 * @param Translate $langs       Langs
 * @param string    $invoiceType customer or supplier
 * @param int[]     $invoiceIds  Invoice ids
 * @param object    $line        Statement line (banksyncFetchLine)
 * @param int       $accountId   Bank account of the statement
 * @param string    $paymentMode Payment mode code (c_paiement.code)
 * @param string    $closeCode   Close what stays open on a partly paid invoice, with this core reason (banksyncCloseCodes); '' = leave it open
 * @param string    $closeNote   Note stored with that reason
 * @param bool      $toCredit    Payment higher than the invoices: keep the rest as available credit of the thirdparty
 *                               (core "Convert excess received/paid into available credit" on the last invoice)
 * @return array ok, paymentRef, refs (paid refs), skipped (refs not needed), paid (closed refs), closed (closed with a reason), difference, credit, amount, reconciled, error
 */
function banksyncCreatePaymentMulti($db, $user, $langs, $invoiceType, $invoiceIds, $line, $accountId, $paymentMode, $closeCode = '', $closeNote = '', $toCredit = false)
{
	$result = array('ok' => false, 'paymentRef' => '', 'refs' => array(), 'skipped' => array(), 'paid' => array(), 'closed' => array(), 'difference' => 0.0, 'credit' => 0.0, 'amount' => 0.0, 'reconciled' => 0, 'error' => '');
	if ($closeCode !== '' && !array_key_exists($closeCode, banksyncCloseCodes($invoiceType))) {
		$result['error'] = $langs->trans("BankSyncErrorCloseCode");
		return $result;
	}

	$invoiceIds = array_values(array_unique(array_filter(array_map('intval', (array) $invoiceIds))));
	if (empty($invoiceIds) || ($invoiceType != 'customer' && $invoiceType != 'supplier')) {
		$result['error'] = $langs->trans("BankSyncErrorNoInvoiceSelected");
		return $result;
	}
	if (!banksyncCanPay($user, $invoiceType)) {
		$result['error'] = $langs->trans("BankSyncErrorNoPaymentRight");
		return $result;
	}
	$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
	if ($paymentModeId <= 0) {
		$result['error'] = $langs->trans("BankSyncErrorPaymentModeNotFound", $paymentMode);
		return $result;
	}
	if ($invoiceType == 'customer') {
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$paiement = new Paiement($db);
		$bankMode = 'payment';
	} else {
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		$paiement = new PaiementFourn($db);
		$bankMode = 'payment_supplier';
	}

	// Load and check every document
	$docs = array();
	$socid = 0;
	foreach ($invoiceIds as $id) {
		$inv = ($invoiceType == 'customer') ? new Facture($db) : new FactureFournisseur($db);
		if ($inv->fetch($id) <= 0 || $inv->status != $inv::STATUS_VALIDATED || !empty($inv->paye)) {
			$result['error'] = $langs->trans("BankSyncErrorInvoiceNotOpen").($inv->ref ? ' ('.$inv->ref.')' : '');
			return $result;
		}
		if ($socid && (int) $inv->socid != $socid) {
			$result['error'] = $langs->trans("BankSyncErrorMultiThirdparty");
			return $result;
		}
		$socid = (int) $inv->socid;
		$remain = (float) price2num($inv->getRemainToPay(), 'MT');
		if (abs($remain) < 0.005) {
			continue;
		}
		$docs[] = array('inv' => $inv, 'remain' => $remain, 'date' => (int) $inv->date);
	}

	// Amount in the invoices' terms (customer: money in = paid; supplier: money out = paid)
	$lineAmount = (float) price2num($line->amount, 'MT');
	$payAmount = ($invoiceType == 'customer' ? $lineAmount : -$lineAmount);
	if ($payAmount == 0.0 || empty($docs)) {
		$result['error'] = $langs->trans("BankSyncErrorNoInvoiceSelected");
		return $result;
	}
	$sign = ($payAmount > 0) ? 1 : -1;
	$avail = abs($payAmount);
	$amounts = array();
	// Documents the other way (credit notes when paying invoices) are settled in full and add to what can be spread
	foreach ($docs as $doc) {
		if (($doc['remain'] > 0 ? 1 : -1) != $sign) {
			$amounts[$doc['inv']->id] = $doc['remain'];
			$avail += abs($doc['remain']);
		}
	}
	// Then the documents in the payment's direction, oldest first
	$same = array_values(array_filter($docs, function ($doc) use ($sign) {
		return ($doc['remain'] > 0 ? 1 : -1) == $sign;
	}));
	usort($same, function ($a, $b) {
		return ($a['date'] == $b['date']) ? ($a['inv']->id - $b['inv']->id) : ($a['date'] - $b['date']);
	});
	if (empty($same)) {
		$result['error'] = $langs->trans("BankSyncErrorWrongDirection", $docs[0]['inv']->ref);
		return $result;
	}
	$lastId = 0;
	foreach ($same as $doc) {
		$part = (float) price2num(min(abs($doc['remain']), $avail), 'MT');
		if ($part < 0.005) {
			$result['skipped'][] = $doc['inv']->ref;
			continue;
		}
		$amounts[$doc['inv']->id] = $sign * $part;
		$lastId = $doc['inv']->id;
		$avail = (float) price2num($avail - $part, 'MT');
	}
	// A few cents more than the invoices (VAT rounded differently): goes onto the last invoice, which is then closed as paid
	if ($avail > 0.005 && $lastId && $avail <= banksyncPayTolerance() + 0.0001) {
		$amounts[$lastId] = (float) price2num($amounts[$lastId] + $sign * $avail, 'MT');
		$result['difference'] = $avail;
		$avail = 0.0;
	}
	// More than that: on request the rest becomes available credit (only from a standard invoice, as core allows)
	$creditId = 0;
	if ($avail > 0.005 && $lastId && $toCredit) {
		foreach ($same as $doc) {
			if ($doc['inv']->id == $lastId && (int) $doc['inv']->type === 0) {
				$amounts[$lastId] = (float) price2num($amounts[$lastId] + $sign * $avail, 'MT');
				$result['credit'] = $avail;
				$creditId = $lastId;
				$avail = 0.0;
			}
		}
	}
	if ($avail > 0.005) {
		$total = 0.0;
		foreach ($docs as $doc) {
			$total += $doc['remain'];
		}
		$result['error'] = $langs->trans("BankSyncErrorMultiMoreThanRemain", price(abs($lineAmount)), price(abs($total))).($toCredit ? ' '.$langs->trans("BankSyncErrorCreditStandardOnly") : '');
		return $result;
	}

	$db->begin();
	if (!banksyncClaimLine($db, $line->rowid)) {
		$db->rollback();
		$result['error'] = banksyncConflictText($db, $langs, $line);
		return $result;
	}
	$refs = array();
	foreach ($docs as $doc) {
		if (isset($amounts[$doc['inv']->id])) {
			$refs[] = $doc['inv']->ref;
		}
	}
	$paiement->datepaye = $db->jdate($line->date_op);
	$paiement->amounts = $amounts;
	$paiement->multicurrency_amounts = array();
	$paiement->num_payment = '';
	$paiement->paiementcode = $paymentMode;
	$paiement->paiementid = $paymentModeId;
	$paiement->note_private = '[BankSync] '.dol_trunc($line->counterparty_name.' '.$line->description, 80);
	$paiement->note = $paiement->note_private;
	$paymentId = $paiement->create($user, 1);
	if ($paymentId < 0) {
		$db->rollback();
		$result['error'] = $langs->trans("BankSyncErrorPaymentFailed").': '.$paiement->error;
		return $result;
	}
	$bankLineId = $paiement->addPaymentToBank($user, $bankMode, '(BankSync) '.dol_trunc(implode(', ', $refs), 200), $accountId, '', '');
	if ($bankLineId <= 0) {
		$db->rollback();
		$result['error'] = $langs->trans("BankSyncErrorBankLinkFailed").': '.$paiement->error;
		return $result;
	}
	// Close what the payment did not settle: overpaid by a few cents = paid; still open = core reason chosen by the user
	foreach ($docs as $doc) {
		if (!isset($amounts[$doc['inv']->id])) {
			continue;
		}
		$inv = $doc['inv'];
		$inv->fetch($inv->id);
		if (!empty($inv->paye)) {
			continue;
		}
		$left = (float) price2num($inv->getRemainToPay(), 'MT');
		$over = (abs($left) < 0.005 || ($left > 0) != ($doc['remain'] > 0));
		if (!$over && $closeCode === '') {
			continue;
		}
		if ($inv->id == $creditId && abs($left) >= 0.005) {
			// Same as the invoice card: one discount without VAT for the excess, linked to this invoice
			require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
			$discount = new DiscountAbsolute($db);
			$discount->socid = $inv->socid;
			$discount->fk_soc = $inv->socid;
			if ($invoiceType == 'supplier') {
				$discount->discount_type = 1;
				$discount->description = '(EXCESS PAID)';
				$discount->fk_invoice_supplier_source = $inv->id;
			} else {
				$discount->discount_type = 0;
				$discount->description = '(EXCESS RECEIVED)';
				$discount->fk_facture_source = $inv->id;
			}
			$discount->amount_ttc = $discount->amount_ht = abs($left);
			$discount->amount_tva = 0;
			$discount->tva_tx = 0;
			$discount->vat_src_code = '';
			$discount->multicurrency_amount_ttc = $discount->multicurrency_amount_ht = abs($left);
			$discount->multicurrency_amount_tva = 0;
			if ($discount->create($user) < 0) {
				$db->rollback();
				$result['error'] = $inv->ref.': '.$discount->error;
				return $result;
			}
		}
		$res = $over ? $inv->setPaid($user) : $inv->setPaid($user, $closeCode, $closeNote);
		if ($res < 0) {
			$db->rollback();
			$result['error'] = $inv->ref.': '.$inv->error;
			return $result;
		}
		if (!$over) {
			$result['closed'][] = $inv->ref;
		}
	}

	$error = '';
	$first = $same[0]['inv'];
	$match = array('match_type' => ($invoiceType == 'customer' ? 'invoice' : 'invoice_supplier'), 'match_id' => $first->id, 'match_label' => dol_trunc($invoiceType.'_'.implode(',', $refs), 250, 'right', 'UTF-8', 1));
	$rec = banksyncFinishLine($db, $user, $line, $bankLineId, $match, $error);
	if ($rec < 0) {
		$db->rollback();
		$result['error'] = $error;
		return $result;
	}
	$db->commit();

	foreach ($docs as $doc) {
		if (isset($amounts[$doc['inv']->id])) {
			$doc['inv']->fetch($doc['inv']->id);
			if (!empty($doc['inv']->paye)) {
				$result['paid'][] = $doc['inv']->ref;
			}
		}
	}
	$result['ok'] = true;
	$result['paymentRef'] = !empty($paiement->ref) ? $paiement->ref : (string) $paymentId;
	$result['refs'] = $refs;
	$result['amount'] = abs($lineAmount);
	$result['reconciled'] = $rec;
	return $result;
}

/**
 * Record an internal transfer between the statement account and another own bank account, the way
 * core does it (one bank line on each account, linked to each other), and reconcile the statement side.
 *
 * @param DoliDB    $db              Database handler
 * @param User      $user            User
 * @param Translate $langs           Langs
 * @param object    $line            Statement line (rowid, fk_import, date_op, amount, description, counterparty_name)
 * @param int       $accountId       Statement bank account
 * @param int       $otherAccountId  Other own bank account
 * @return array ok, error, reconciled
 */
function banksyncCreateTransfer($db, $user, $langs, $line, $accountId, $otherAccountId)
{
	$result = array('ok' => false, 'error' => '', 'reconciled' => 0);

	if (!$user->hasRight('banque', 'transfer')) {
		$result['error'] = $langs->trans("BankSyncErrorNoTransferRight");
		return $result;
	}
	$account = new Account($db);
	$other = new Account($db);
	if ($account->fetch($accountId) <= 0 || $other->fetch($otherAccountId) <= 0 || $account->id == $other->id) {
		$result['error'] = $langs->trans("BankSyncErrorTransferAccount");
		return $result;
	}
	if ($account->currency_code != $other->currency_code) {
		$result['error'] = $langs->trans("BankSyncErrorTransferCurrency");
		return $result;
	}
	$amount = (float) price2num($line->amount, 'MT');
	if ($amount == 0.0) {
		$result['error'] = $langs->trans("BankSyncErrorTransferAccount");
		return $result;
	}

	// Already booked from the statement of the other account: link that entry instead of booking the transfer twice
	$existing = banksyncFindTransferEntry($db, $line, (int) $account->id, (int) $other->id);
	if ($existing > 0) {
		$result = banksyncLinkBankEntry($db, $user, $langs, $line, $existing, (int) $account->id);
		if ($result['ok']) {
			$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET match_type = 'transfer', match_id = ".((int) $other->id).", match_label = '".$db->escape('account_'.$other->ref)."' WHERE rowid = ".((int) $line->rowid));
			$result['existing'] = true;
		}
		return $result;
	}

	$db->begin();

	if (!banksyncClaimLine($db, $line->rowid)) {
		$db->rollback();
		$result['error'] = banksyncConflictText($db, $langs, $line);
		return $result;
	}

	$date = $db->jdate($line->date_op);
	$type = ($account->type == Account::TYPE_CASH || $other->type == Account::TYPE_CASH) ? 'LIQ' : 'VIR';
	$label = $langs->transnoentities("BankSyncTransferLabel", $amount < 0 ? $account->label : $other->label, $amount < 0 ? $other->label : $account->label);
	if (trim((string) $line->description) !== '') {
		$label = dol_trunc($label.' - '.$line->description, 250, 'right', 'UTF-8', 1);
	}

	// Statement side: the line amount as it is; other account: the opposite.
	$idHere = $account->addline($date, $type, $label, $amount, '', 0, $user);
	$idThere = ($idHere > 0) ? $other->addline($date, $type, $label, -$amount, '', 0, $user) : -1;
	$ok = ($idHere > 0 && $idThere > 0);
	if ($ok) {
		$ok = ($account->add_url_line($idHere, $idThere, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') > 0)
			&& ($other->add_url_line($idThere, $idHere, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') > 0);
	}
	if (!$ok) {
		$db->rollback();
		$result['error'] = $langs->trans("BankSyncErrorTransferFailed").': '.($account->error ? $account->error : $other->error);
		return $result;
	}

	$error = '';
	$rec = banksyncFinishLine($db, $user, $line, $idHere, array('match_type' => 'transfer', 'match_id' => $other->id, 'match_label' => 'account_'.$other->ref), $error);
	if ($rec < 0) {
		$db->rollback();
		$result['error'] = $error;
		return $result;
	}

	$db->commit();
	$result['ok'] = true;
	$result['reconciled'] = $rec;
	return $result;
}

/**
 * Entry of an internal transfer with $otherAccountId that is already on the statement account: same amount, at most
 * 10 days apart, not reconciled and not linked to another statement line. The closest date wins.
 *
 * @param DoliDB $db             Database handler
 * @param object $line           Statement line (rowid, date_op, amount)
 * @param int    $accountId      Statement bank account
 * @param int    $otherAccountId Other own bank account
 * @return int                   llx_bank.rowid, 0 if none
 */
function banksyncFindTransferEntry($db, $line, $accountId, $otherAccountId)
{
	$sql = "SELECT b.rowid, b.dateo FROM ".MAIN_DB_PREFIX."bank as b";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_url as u ON u.fk_bank = b.rowid AND u.type = 'banktransfert'";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank as o ON o.rowid = u.url_id AND o.fk_account = ".((int) $otherAccountId);
	$sql .= " WHERE b.fk_account = ".((int) $accountId)." AND (b.rappro = 0 OR b.rappro IS NULL) AND ABS(b.amount - ".((float) $line->amount).") < 0.005";
	$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as l WHERE l.fk_bank = b.rowid)";
	$best = 0;
	$bestDays = 11;
	$date = strtotime(substr((string) $line->date_op, 0, 10).' 12:00:00');
	$resql = $db->query($sql);
	while ($resql && ($b = $db->fetch_object($resql))) {
		$days = (int) round(abs(strtotime(substr((string) $b->dateo, 0, 10).' 12:00:00') - $date) / 86400);
		if ($days < $bestDays) {
			$best = (int) $b->rowid;
			$bestDays = $days;
		}
	}
	return $best;
}

/**
 * Suggestion text of a line: why it is seen as an internal transfer, else the stored label.
 *
 * @param string $label match_label
 * @return string       Not escaped
 */
function banksyncSuggestionText($label)
{
	global $langs;
	$reasons = array('transfer_iban' => 'BankSyncTransferWhyIban', 'transfer_learned' => 'BankSyncTransferWhyLearned', 'transfer_mirror' => 'BankSyncTransferWhyMirror', 'transfer_name' => 'BankSyncTransferWhyName');
	return isset($reasons[$label]) ? $langs->transnoentities($reasons[$label]) : (string) $label;
}

/**
 * Button that books the suggested internal transfer of a line ("Internal transfer to Savings"), '' without suggestion.
 *
 * @param object $line     Statement line (rowid, fk_import, amount, match_type, match_id, match_label, fk_bank, fk_account_transfer)
 * @param array  $accounts Open own accounts, id => label
 * @param string $from     Page to return to: '' = Transfers tab, 'unmatched'
 * @return string
 */
function banksyncTransferButton($line, $accounts, $from = '')
{
	global $langs, $user;
	$to = (int) $line->fk_account_transfer;
	if ((int) $line->fk_bank != 0 || $line->match_type != 'transfer' || (int) $line->match_id > 0 || !isset($accounts[$to])) {
		return '';
	}
	$url = dol_buildpath('/banksync/dashboard.php', 1).'?id='.((int) $line->fk_import).'&tab=transfer&action=booktransfer&lineid='.((int) $line->rowid).'&accountto='.$to.($from !== '' ? '&from='.$from : '').'&token='.newToken();
	$text = $langs->transnoentities($line->amount < 0 ? "BankSyncInternalTransferTo" : "BankSyncInternalTransferFrom", dol_trunc($accounts[$to], 30));
	if (!$user->hasRight('banque', 'transfer')) {
		return '<span class="butActionRefused smallpaddingimp classfortooltip" title="'.dol_escape_htmltag($langs->trans("BankSyncErrorNoTransferRight")).'">'.dol_escape_htmltag($text).'</span>';
	}
	return '<a class="butAction smallpaddingimp banksynctransfer" href="'.$url.'" title="'.dol_escape_htmltag(banksyncSuggestionText((string) $line->match_label)).'" '.banksyncTransferPopupData($line, $accounts[$to]).'>'.dol_escape_htmltag($text).'</a>';
}

/**
 * What the confirmation popup of a transfer shows: both accounts, amount, date and counterparty.
 *
 * @param object $line  Statement line (fk_import, date_op, amount, counterparty_name, description)
 * @param string $other Label of the other account, '' = chosen in the list
 * @return string       HTML attributes
 */
function banksyncTransferPopupData($line, $other)
{
	global $db, $conf;
	static $labels = array();

	$importId = (int) $line->fk_import;
	if (!isset($labels[$importId])) {
		$resql = $db->query("SELECT ba.label, ba.number FROM ".MAIN_DB_PREFIX."banksync_import as i INNER JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = i.fk_bank_account WHERE i.rowid = ".$importId);
		$o = $resql ? $db->fetch_object($resql) : null;
		$labels[$importId] = $o ? trim($o->label.($o->number != '' ? ' ('.$o->number.')' : '')) : '';
	}
	$party = trim((string) $line->counterparty_name) !== '' ? $line->counterparty_name : dol_trunc((string) $line->description, 80);
	$data = array(
		'out' => $line->amount < 0 ? '1' : '0',
		'account' => $labels[$importId],
		'other' => $other,
		'amount' => price(abs((float) $line->amount), 0, '', 1, -1, 2, $conf->currency),
		'date' => dol_print_date($db->jdate($line->date_op), 'day'),
		'party' => $party,
	);
	$out = array();
	foreach ($data as $key => $value) {
		// price() gives HTML entities (&nbsp;, &euro;): the popup shows plain text
		$out[] = 'data-'.$key.'="'.dol_escape_htmltag(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8')).'"';
	}
	return implode(' ', $out);
}

/**
 * List of own accounts to book a line as internal transfer when no account is suggested: choosing one books it.
 *
 * @param object $line     Statement line (rowid, fk_import, amount, fk_bank)
 * @param array  $accounts Open own accounts other than the statement account, id => label
 * @param string $from     Page to return to: '' = Transfers tab, 'discrepancy' tab, 'unmatched'
 * @param string $label    Text of the empty choice, '' = "Internal transfer to/from ..."
 * @return string
 */
function banksyncTransferChoice($line, $accounts, $from = '', $label = '')
{
	global $langs, $user, $form;
	if ((int) $line->fk_bank != 0 || empty($accounts) || !$user->hasRight('banque', 'transfer')) {
		return '';
	}
	$url = dol_buildpath('/banksync/dashboard.php', 1).'?id='.((int) $line->fk_import).'&tab='.($from == 'discrepancy' ? 'discrepancy' : 'transfer').'&action=booktransfer&lineid='.((int) $line->rowid).($from == 'unmatched' ? '&from=unmatched' : '').'&token='.newToken();
	if ($label === '') {
		$label = $langs->trans($line->amount < 0 ? "BankSyncInternalTransferTo" : "BankSyncInternalTransferFrom", '...');
	}
	// The popup (banksyncPopupScript) asks to confirm and then books
	$data = 'data-url="'.dol_escape_htmltag($url).'" '.banksyncTransferPopupData($line, '');
	return $form->selectarray('accountto_'.((int) $line->rowid), $accounts, '', '-- '.$label.' --', 0, 0, $data, 0, 0, 0, '', 'maxwidth200 banksynctransferchoice', 0);
}

/**
 * Existing Dolibarr bank entries a statement line can be linked to by hand: on the statement's account, not reconciled,
 * not used by another statement line, amount equal (within the payment tolerance) and date within $days days.
 * Each entry carries what is behind it (payment refs, thirdparty) so the user can recognise it.
 *
 * @param DoliDB $db        Database handler
 * @param object $line      Statement line (rowid, date_op, amount)
 * @param int    $accountId Bank account of the statement
 * @param int    $days      Date window in days
 * @return object[] rowid, dateo, amount, label, days, what
 */
function banksyncBankCandidates($db, $line, $accountId, $days = 60)
{
	$list = array();
	if ($accountId <= 0) {
		return $list;
	}
	$amount = (float) price2num($line->amount, 'MT');
	$tol = max(0.005, banksyncPayTolerance() + 0.0001);
	$date = $db->jdate($line->date_op);
	$sql = "SELECT b.rowid, b.dateo, b.amount, b.label FROM ".MAIN_DB_PREFIX."bank as b";
	$sql .= " WHERE b.fk_account = ".((int) $accountId)." AND (b.rappro = 0 OR b.rappro IS NULL)";
	$sql .= " AND b.amount BETWEEN ".($amount - $tol)." AND ".($amount + $tol);
	$sql .= " AND b.dateo BETWEEN '".$db->idate($date - $days * 86400)."' AND '".$db->idate($date + $days * 86400)."'";
	$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as o WHERE o.fk_bank = b.rowid AND o.rowid <> ".((int) $line->rowid).")";
	$sql .= " ORDER BY b.dateo, b.rowid";	// portable SQL; closest date first is sorted below
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$o->days = (int) round(abs($db->jdate($o->dateo) - $date) / 86400);
		$o->what = array();
		$list[$o->rowid] = $o;
	}
	if (empty($list)) {
		return array();
	}
	uasort($list, function ($x, $y) {
		return $x->days <=> $y->days;
	});
	$list = array_slice($list, 0, 20, true);
	// What is behind each entry: payment refs with their invoices, thirdparty
	$resql = $db->query("SELECT fk_bank, url_id, type, label FROM ".MAIN_DB_PREFIX."bank_url WHERE fk_bank IN (".implode(',', array_map('intval', array_keys($list))).")");
	while ($resql && ($u = $db->fetch_object($resql))) {
		$what = '';
		if ($u->type == 'payment' || $u->type == 'payment_supplier') {
			$customer = ($u->type == 'payment');
			$sql = "SELECT p.ref, GROUP_CONCAT(DISTINCT f.ref SEPARATOR ', ') as refs FROM ".MAIN_DB_PREFIX.($customer ? "paiement" : "paiementfourn")." as p";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX.($customer ? "paiement_facture as pf ON pf.fk_paiement = p.rowid" : "paiementfourn_facturefourn as pf ON pf.fk_paiementfourn = p.rowid");
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX.($customer ? "facture as f ON f.rowid = pf.fk_facture" : "facture_fourn as f ON f.rowid = pf.fk_facturefourn");
			$sql .= " WHERE p.rowid = ".((int) $u->url_id)." GROUP BY p.rowid";
			$r2 = $db->query($sql);
			$p = $r2 ? $db->fetch_object($r2) : null;
			if ($p) {
				$url = $customer ? DOL_URL_ROOT.'/compta/paiement/card.php?id='.((int) $u->url_id) : DOL_URL_ROOT.'/fourn/paiement/card.php?id='.((int) $u->url_id);
				$what = '<a href="'.$url.'" target="_blank">'.dol_escape_htmltag($p->ref).'</a>'.($p->refs != '' ? ' ('.dol_escape_htmltag($p->refs).')' : '');
			}
		} elseif ($u->type == 'company') {
			$what = '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.((int) $u->url_id).'" target="_blank">'.dol_escape_htmltag($u->label).'</a>';
		}
		if ($what !== '') {
			$list[$u->fk_bank]->what[] = $what;
		}
	}
	return array_values($list);
}

/**
 * Cancel statement lines out against each other (e.g. +100 in and -100 refunded): nothing is booked in Dolibarr,
 * the lines get status 'ignored' with match_type 'cancel' and match_label "cancel:<ids>" so the group can be shown
 * and undone. All lines must be unbooked, not ignored, on the same bank account, and add up to zero.
 *
 * @param DoliDB    $db      Database handler
 * @param Translate $langs   Langs
 * @param int[]     $lineIds Statement line ids (at least 2)
 * @return array ok, error, imports (import ids to refresh)
 */
function banksyncCancelOut($db, $langs, $lineIds)
{
	global $conf;
	$result = array('ok' => false, 'error' => '', 'imports' => array());
	$lineIds = array_values(array_unique(array_filter(array_map('intval', (array) $lineIds))));
	if (count($lineIds) < 2) {
		$result['error'] = $langs->trans("BankSyncCancelNeedTwo");
		return $result;
	}
	$sql = "SELECT l.rowid, l.amount, l.fk_bank, l.status, l.fk_import, i.fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_line as l INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import";
	$sql .= " WHERE l.entity = ".((int) $conf->entity)." AND l.rowid IN (".implode(',', $lineIds).")";
	$resql = $db->query($sql);
	$sum = 0.0;
	$accounts = array();
	$n = 0;
	while ($resql && ($o = $db->fetch_object($resql))) {
		if (!empty($o->fk_bank) || $o->status == 'ignored') {
			$result['error'] = $langs->trans("BankSyncCancelNotOpen");
			return $result;
		}
		$sum += (float) $o->amount;
		$accounts[(int) $o->fk_bank_account] = 1;
		$result['imports'][(int) $o->fk_import] = 1;
		$n++;
	}
	if ($n != count($lineIds)) {
		$result['error'] = $langs->trans("BankSyncErrorLineNotFound");
		return $result;
	}
	if (count($accounts) != 1) {
		$result['error'] = $langs->trans("BankSyncCancelOtherAccount");
		return $result;
	}
	if (abs($sum) >= 0.005) {
		$result['error'] = $langs->trans("BankSyncCancelNotZero", price($sum));
		return $result;
	}
	$label = 'cancel:'.implode(',', $lineIds);
	$db->begin();
	foreach ($lineIds as $id) {
		$other = ($id == $lineIds[0]) ? $lineIds[1] : $lineIds[0];
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = 'cancel', match_id = ".((int) $other).", match_label = '".$db->escape($label)."', match_score = 0, transfer_pair = NULL";
		$sql .= " WHERE rowid = ".((int) $id)." AND (fk_bank IS NULL OR fk_bank = 0) AND status <> 'ignored'";
		$resql = $db->query($sql);
		if (!$resql || $db->affected_rows($resql) != 1) {
			$db->rollback();
			$result['error'] = $langs->trans("BankSyncCancelNotOpen");
			return $result;
		}
	}
	$db->commit();
	$result['imports'] = array_keys($result['imports']);
	$result['ok'] = true;
	return $result;
}

/**
 * Undo a cancel-out group: all lines of the group of $lineId go back to "to link".
 *
 * @param DoliDB $db     Database handler
 * @param int    $lineId One line of the group
 * @return int[] Import ids to refresh (empty when the line is not cancelled out)
 */
function banksyncUndoCancel($db, $lineId)
{
	global $conf;
	$resql = $db->query("SELECT match_label FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND match_type = 'cancel'");
	$o = $resql ? $db->fetch_object($resql) : null;
	if (!$o || strpos((string) $o->match_label, 'cancel:') !== 0) {
		return array();
	}
	$ids = array_filter(array_map('intval', explode(',', substr($o->match_label, 7))));
	if (empty($ids)) {
		return array();
	}
	$imports = array();
	$resql = $db->query("SELECT DISTINCT fk_import FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid IN (".implode(',', $ids).")");
	while ($resql && ($i = $db->fetch_object($resql))) {
		$imports[] = (int) $i->fk_import;
	}
	$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'discrepancy', match_type = NULL, match_id = 0, match_label = '', match_score = 0 WHERE rowid IN (".implode(',', $ids).") AND entity = ".((int) $conf->entity)." AND match_type = 'cancel'");
	return $imports;
}

/**
 * Why a Dolibarr bank entry cannot be linked to a statement line; empty string when it can.
 * Checks: it exists, same bank account as the statement, not reconciled, not used by another statement line,
 * amount equal within the payment tolerance. The date is not checked: the user chose the entry.
 *
 * @param DoliDB    $db        Database handler
 * @param Translate $langs     Langs
 * @param object    $line      Statement line (rowid, amount)
 * @param int       $accountId Bank account of the statement
 * @param int       $bankId    llx_bank.rowid (0 = payment without bank entry)
 * @return string
 */
function banksyncBankEntryReason($db, $langs, $line, $accountId, $bankId)
{
	if ((int) $bankId <= 0) {
		return $langs->trans("BankSyncReasonNoBankEntry");
	}
	$resql = $db->query("SELECT b.rowid, b.fk_account, b.rappro, b.num_releve, b.amount, ba.label as account FROM ".MAIN_DB_PREFIX."bank as b LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account WHERE b.rowid = ".((int) $bankId));
	$b = $resql ? $db->fetch_object($resql) : null;
	if (!$b) {
		return $langs->trans("BankSyncReasonNoBankEntry");
	}
	if ((int) $b->fk_account !== (int) $accountId) {
		return $langs->trans("BankSyncReasonOtherAccount", $b->account);
	}
	$resql = $db->query("SELECT o.rowid, i.ref, i.statement_ref FROM ".MAIN_DB_PREFIX."banksync_line as o INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = o.fk_import WHERE o.fk_bank = ".((int) $bankId)." AND o.rowid <> ".((int) $line->rowid));
	$o = $resql ? $db->fetch_object($resql) : null;
	if ($o) {
		return $langs->trans("BankSyncReasonUsed", $o->statement_ref != '' ? $o->statement_ref : $o->ref);
	}
	if (!empty($b->rappro)) {
		return $langs->trans("BankSyncReasonReconciled", $b->num_releve);
	}
	if (abs((float) $b->amount - (float) $line->amount) > banksyncPayTolerance() + 0.005) {
		return $langs->trans("BankSyncReasonAmount", price($b->amount), price($line->amount));
	}
	return '';
}

/**
 * Search Dolibarr customer and supplier payments by payment ref, cheque/transfer number, invoice ref,
 * thirdparty or amount, with for each the bank entry and why it can or cannot be linked to the line.
 *
 * @param DoliDB    $db        Database handler
 * @param Translate $langs     Langs
 * @param object    $line      Statement line
 * @param int       $accountId Bank account of the statement
 * @param string    $q         Search text
 * @return object[] type, pid, pref, url, date, amount, refs, nom, bankid, account, reason
 */
function banksyncSearchPayments($db, $langs, $line, $accountId, $q)
{
	$out = array();
	$q = trim((string) $q);
	if ($q === '') {
		return $out;
	}
	$num = price2num(str_replace(array('€', ' '), '', $q));
	$isAmount = preg_match('/^-?[0-9]+([.,][0-9]{1,2})?$/', str_replace(array('€', ' '), '', $q)) && $num !== '';
	foreach (array('payment', 'payment_supplier') as $type) {
		$c = ($type == 'payment');
		$sql = "SELECT p.rowid as pid, p.ref as pref, p.datep, p.amount, p.fk_bank, ba.label as account,";
		$sql .= " GROUP_CONCAT(DISTINCT f.ref SEPARATOR ', ') as refs, GROUP_CONCAT(DISTINCT s.nom SEPARATOR ', ') as nom";
		$sql .= " FROM ".MAIN_DB_PREFIX.($c ? "paiement" : "paiementfourn")." as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank as b ON b.rowid = p.fk_bank";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX.($c ? "paiement_facture as pf ON pf.fk_paiement = p.rowid" : "paiementfourn_facturefourn as pf ON pf.fk_paiementfourn = p.rowid");
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX.($c ? "facture as f ON f.rowid = pf.fk_facture" : "facture_fourn as f ON f.rowid = pf.fk_facturefourn");
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE p.entity IN (".getEntity($c ? 'payment' : 'payment_supplier', 1).")";
		if ($isAmount) {
			$sql .= " AND ABS(ABS(p.amount) - ".abs((float) $num).") < 0.01";
		} else {
			$e = $db->escape($db->escapeforlike($q));
			$sql .= " AND (p.ref LIKE '%".$e."%' OR p.num_paiement LIKE '%".$e."%' OR f.ref LIKE '%".$e."%' OR s.nom LIKE '%".$e."%' OR b.label LIKE '%".$e."%')";
		}
		$sql .= " GROUP BY p.rowid, p.ref, p.datep, p.amount, p.fk_bank, ba.label ORDER BY p.datep DESC";
		$sql .= $db->plimit(15);
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$o->type = $type;
			$o->amount = $c ? (float) $o->amount : -(float) $o->amount;
			$o->url = ($c ? DOL_URL_ROOT.'/compta/paiement/card.php?id=' : DOL_URL_ROOT.'/fourn/paiement/card.php?id=').((int) $o->pid);
			$o->bankid = (int) $o->fk_bank;
			$o->reason = banksyncBankEntryReason($db, $langs, $line, $accountId, $o->bankid);
			$out[] = $o;
		}
	}
	return $out;
}

/**
 * Link a statement line by hand to an existing Dolibarr bank entry (no new payment) and reconcile it,
 * the same as confirming a suggested match. The entry must be one banksyncBankCandidates() offers.
 *
 * @param DoliDB    $db     Database handler
 * @param User      $user   User
 * @param Translate $langs  Langs
 * @param object    $line   Statement line (banksyncFetchLine)
 * @param int       $bankId Dolibarr bank entry (llx_bank.rowid)
 * @param int       $accountId Bank account of the statement
 * @return array ok, error, reconciled
 */
function banksyncLinkBankEntry($db, $user, $langs, $line, $bankId, $accountId)
{
	$result = array('ok' => false, 'error' => '', 'reconciled' => 0);
	$reason = banksyncBankEntryReason($db, $langs, $line, $accountId, $bankId);
	if ($reason !== '') {
		$result['error'] = $langs->trans("BankSyncErrorBankEntryNotAllowed").' '.$reason;
		return $result;
	}
	$db->begin();
	if (!banksyncClaimLine($db, $line->rowid)) {
		$db->rollback();
		$result['error'] = banksyncConflictText($db, $langs, $line);
		return $result;
	}
	$error = '';
	$rec = banksyncFinishLine($db, $user, $line, (int) $bankId, array('match_type' => 'bank', 'match_id' => (int) $bankId, 'match_label' => 'bank_'.((int) $bankId)), $error);
	if ($rec < 0) {
		$db->rollback();
		$result['error'] = $error;
		return $result;
	}
	$db->commit();
	$result['ok'] = true;
	$result['reconciled'] = $rec;
	return $result;
}

/**
 * Link button (POST to unmatched.php) for a bank entry.
 *
 * @param object $line   Statement line
 * @param int    $bankId llx_bank.rowid
 * @return string
 */
function banksyncLinkButton($line, $bankId)
{
	global $langs;
	$out = '<form method="POST" action="'.dol_buildpath('/banksync/unmatched.php', 1).'" class="inline-block">';
	$out .= '<input type="hidden" name="token" value="'.newToken().'">';
	$out .= '<input type="hidden" name="action" value="linkbank">';
	$out .= '<input type="hidden" name="id" value="'.((int) $line->fk_import).'">';
	$out .= '<input type="hidden" name="lineid" value="'.((int) $line->rowid).'">';
	$out .= '<input type="hidden" name="bankid" value="'.((int) $bankId).'">';
	$out .= '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans("BankSyncLinkEntry")).'" title="'.dol_escape_htmltag($langs->trans("BankSyncLinkEntryHelp")).'">';
	$out .= '</form>';
	return $out;
}

/**
 * Search box "Find an existing payment" and its results, each with Link or the reason it cannot be linked.
 * The form posts back to the current page (keeps id, action, lineid).
 *
 * @param object $line      Statement line
 * @param int    $accountId Bank account of the statement
 * @return void
 */
function banksyncPrintPaymentSearch($line, $accountId)
{
	global $db, $langs, $user;
	$q = GETPOST('bsq', 'alphanohtml');
	print load_fiche_titre($langs->trans("BankSyncFindPayment"), '', '');
	print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'#bsfind" id="bsfind" class="paddingbottom">';
	foreach (array('id', 'lineid', 'action') as $k) {
		if (GETPOST($k, 'aZ09') !== '') {
			print '<input type="hidden" name="'.$k.'" value="'.dol_escape_htmltag(GETPOST($k, 'aZ09')).'">';
		}
	}
	print '<input type="text" class="flat minwidth300" name="bsq" value="'.dol_escape_htmltag($q).'" placeholder="'.dol_escape_htmltag($langs->trans("BankSyncFindPaymentPlaceholder")).'"> ';
	print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans("Search")).'">';
	print '</form>';
	if ($q === '') {
		return;
	}
	$res = banksyncSearchPayments($db, $langs, $line, $accountId, $q);
	if (empty($res)) {
		print '<div class="opacitymedium paddingbottom">'.$langs->trans("BankSyncFindPaymentNone").'</div>';
		return;
	}
	$canWrite = $user->hasRight('banksync', 'import', 'write');
	print '<div class="div-table-responsive-no-min"><table class="tagtable nobottomiftotal liste">';
	print '<tr class="liste_titre"><th class="liste_titre">'.$langs->trans("Payment").'</th><th class="liste_titre center">'.$langs->trans("Date").'</th><th class="liste_titre">'.$langs->trans("BankSyncBehindEntry").'</th><th class="liste_titre">'.$langs->trans("BankAccount").'</th><th class="liste_titre right">'.$langs->trans("Amount").'</th><th class="liste_titre"></th></tr>';
	foreach ($res as $r) {
		print '<tr class="oddeven">';
		print '<td><a href="'.$r->url.'" target="_blank">'.dol_escape_htmltag($r->pref).'</a></td>';
		print '<td class="center nowraponall">'.dol_print_date($db->jdate($r->datep), 'day').'</td>';
		print '<td>'.dol_escape_htmltag($r->nom).($r->refs != '' ? '<br><span class="opacitymedium small">'.dol_escape_htmltag($r->refs).'</span>' : '').'</td>';
		print '<td>'.dol_escape_htmltag($r->account).'</td>';
		print '<td class="right nowraponall">'.price($r->amount).'</td>';
		print '<td class="right">'.($r->reason === '' ? ($canWrite ? banksyncLinkButton($line, $r->bankid) : '') : '<span class="badge badge-warning classfortooltip" title="'.dol_escape_htmltag($r->reason).'">'.dol_escape_htmltag($r->reason).'</span>').'</td>';
		print '</tr>';
	}
	print '</table></div><br>';
}

/**
 * Print the existing bank entries a line can be linked to, with a Link button each (POST to unmatched.php).
 * Prints nothing when there are none.
 *
 * @param object $line      Statement line (rowid, fk_import, date_op, amount)
 * @param int    $accountId Bank account of the statement
 * @param bool   $warn      Show the warning that linking an invoice would pay it twice
 * @return int Number of entries shown
 */
function banksyncPrintBankCandidates($line, $accountId, $warn)
{
	global $db, $langs, $user;
	$cands = banksyncBankCandidates($db, $line, $accountId);
	$canWrite = $user->hasRight('banksync', 'import', 'write');
	banksyncPrintPaymentSearch($line, $accountId);
	if (empty($cands)) {
		return 0;
	}
	if ($warn) {
		print '<div class="warning">'.$langs->trans("BankSyncExistingEntriesWarning", count($cands)).'</div>';
	}
	print load_fiche_titre($langs->trans("BankSyncExistingEntries"), '', '');
	print '<div class="div-table-responsive-no-min"><table class="tagtable nobottomiftotal liste">';
	print '<tr class="liste_titre"><th class="liste_titre center">'.$langs->trans("Date").'</th><th class="liste_titre">'.$langs->trans("Description").'</th><th class="liste_titre">'.$langs->trans("BankSyncBehindEntry").'</th><th class="liste_titre right">'.$langs->trans("Amount").'</th><th class="liste_titre"></th></tr>';
	foreach ($cands as $c) {
		$label = (string) $c->label;
		if (preg_match('/^(([^)]+))$/', $label, $m)) {
			$label = $langs->trans($m[1]);
		}
		$same = abs((float) $c->amount - (float) $line->amount) < 0.005;
		print '<tr class="oddeven">';
		print '<td class="center nowraponall">'.dol_print_date($db->jdate($c->dateo), 'day').($c->days > 0 ? '<br><span class="opacitymedium small">'.$langs->trans("BankSyncDaysApart", $c->days).'</span>' : '').'</td>';
		print '<td><a href="'.DOL_URL_ROOT.'/compta/bank/line.php?rowid='.((int) $c->rowid).'" target="_blank">'.dol_escape_htmltag($label).'</a></td>';
		print '<td>'.implode('<br>', $c->what).'</td>';
		print '<td class="right nowraponall"><span class="'.($same ? 'amount' : 'badge badge-warning').'">'.price($c->amount).'</span></td>';
		print '<td class="right">';
		if ($canWrite) {
			print banksyncLinkButton($line, $c->rowid);
		}
		print '</td>';
		print '</tr>';
	}
	print '</table></div><br>';
	return count($cands);
}

/**
 * Confirm a line whose match is an existing Dolibarr bank movement or a payment already on the bank:
 * store that bank line on the statement line and reconcile it. Other lines are only marked verified.
 *
 * @param DoliDB    $db    Database handler
 * @param User      $user  User
 * @param Translate $langs Langs
 * @param object    $line  Statement line (rowid, fk_import, match_type, match_id, fk_bank)
 * @return array ok, error, reconciled
 */
function banksyncConfirmLine($db, $user, $langs, $line)
{
	$result = array('ok' => false, 'error' => '', 'reconciled' => 0);

	$bankLineId = 0;
	if ($line->match_type == 'bank') {
		$bankLineId = (int) $line->match_id;
	} elseif ($line->match_type == 'payment' || $line->match_type == 'payment_supplier') {
		$table = ($line->match_type == 'payment' ? 'paiement' : 'paiementfourn');
		$resql = $db->query("SELECT fk_bank FROM ".MAIN_DB_PREFIX.$table." WHERE rowid = ".((int) $line->match_id));
		$obj = $resql ? $db->fetch_object($resql) : null;
		$bankLineId = $obj ? (int) $obj->fk_bank : 0;
	}

	$db->begin();
	if ($bankLineId > 0) {
		// The bank movement must belong to the statement account and not be used by another line.
		$sql = "SELECT b.rowid FROM ".MAIN_DB_PREFIX."bank as b INNER JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.fk_bank_account = b.fk_account";
		$sql .= " WHERE b.rowid = ".((int) $bankLineId)." AND i.rowid = ".((int) $line->fk_import);
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as o WHERE o.fk_bank = b.rowid AND o.rowid <> ".((int) $line->rowid).")";
		$resql = $db->query($sql);
		if (!$resql || !$db->num_rows($resql) || !banksyncClaimLine($db, $line->rowid)) {
			$db->rollback();
			$result['error'] = banksyncConflictText($db, $langs, $line, $bankLineId);
			return $result;
		}
		$error = '';
		$rec = banksyncFinishLine($db, $user, $line, $bankLineId, array(), $error);
		if ($rec < 0) {
			$db->rollback();
			$result['error'] = $error;
			return $result;
		}
		$result['reconciled'] = $rec;
	} else {
		$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified' WHERE rowid = ".((int) $line->rowid));
	}
	$db->commit();
	$result['ok'] = true;
	return $result;
}

/**
 * Payment mode code to use for payments created by BankSync (setup, falls back to VIR).
 *
 * @param  DoliDB $db Database handler
 * @return string
 */
function banksyncPaymentMode($db)
{
	$code = trim(getDolGlobalString('BANKSYNC_PAYMENT_MODE', 'VIR'));
	if ($code === '' || (int) dol_getIdFromCode($db, $code, 'c_paiement', 'code', 'id', 1) <= 0) {
		$code = 'VIR';
	}
	return $code;
}

/**
 * Load one statement line of the current entity.
 *
 * @param  DoliDB $db     Database handler
 * @param  int    $lineId Line id
 * @return object|null
 */
function banksyncFetchLine($db, $lineId)
{
	global $conf;

	$resql = $db->query("SELECT rowid, fk_import, date_op, amount, description, counterparty_name, counterparty_account, status, match_type, match_id, match_label, fk_bank, fk_account_transfer FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity));
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? $obj : null;
}
