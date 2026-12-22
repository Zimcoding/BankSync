<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/dashboard.php
 * \ingroup banksync
 * \brief   Sync Dashboard: verify suggested matches, resolve discrepancies,
 *          review transfers and orphan payments.
 */

require_once __DIR__.'/../../main.inc.php';

require_once __DIR__.'/class/banksyncmatcher.class.php';
require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/lib/banksync.booking.lib.php';

$langs->loadLangs(array('banksync@banksync', 'banks', 'compta', 'bills', 'suppliers'));

if (!$user->rights->banksync->import->read) {
	accessforbidden();
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php'; // dol_set_user_param for the column chooser
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
$form = new Form($db);

$action = GETPOST('action', 'alpha');
$id = GETPOST('id', 'int');
$tab = GETPOST('tab', 'alpha') ? GETPOST('tab', 'alpha') : 'suggested';
if (!in_array($tab, array('verified', 'suggested', 'discrepancy', 'transfer', 'invoices', 'orphans'))) {
	$tab = 'suggested';
}

$error = 0;
$errors = array();

$sql = "SELECT rowid, ref, filename, fk_bank_account, nb_lines, nb_verified, nb_suggested, nb_discrepancy, nb_transfer, nb_ignored, status";
$sql .= " FROM ".MAIN_DB_PREFIX."banksync_import";
$sql .= " WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity);
$resql = $db->query($sql);
$import = $resql ? $db->fetch_object($resql) : null;
if ($import) {
	// Recompute the status counters so the tab badges always match the actual
	// lines (they can get stale after verify/ignore actions).
	banksyncRefreshImportCounters($db, $import->rowid);
	$resql = $db->query($sql);
	$import = $resql ? $db->fetch_object($resql) : null;
}
if (!$import) {
	// Opened without an import id (e.g. from the left menu) or with an unknown id:
	// send the user to the imports list instead of an error page.
	setEventMessages($langs->trans("BankSyncErrorImportNotFound"), null, 'warnings');
	header('Location: ./index.php?token='.newToken());
	exit;
}

$accounts = array();
$accountDisplay = array();
$sql = "SELECT rowid, ref, label, number FROM ".MAIN_DB_PREFIX."bank_account";
$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") ORDER BY label";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$accounts[$obj->rowid] = $obj->label;
		// Display label with the account number (IBAN) so "Bank" alone stays readable.
		$accountDisplay[$obj->rowid] = trim($obj->label.($obj->number != '' ? ' ('.$obj->number.')' : ''));
	}
	$db->free($resql);
}

// Number of open invoices (customer + supplier), used for the tab badge.
$nbOpenInvoices = 0;
$sql = "SELECT (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."facture WHERE entity = ".((int) $conf->entity)." AND fk_statut = 1 AND paye = 0)";
$sql .= " + (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."facture_fourn WHERE entity = ".((int) $conf->entity)." AND fk_statut = 1 AND paye = 0) as nb";
$resql = $db->query($sql);
if ($resql) {
	$obj = $db->fetch_object($resql);
	$nbOpenInvoices = $obj ? (int) $obj->nb : 0;
	$db->free($resql);
}

$openInvoices = array();
$sql = "SELECT f.rowid, f.ref, f.total_ttc, s.nom as socname, 'customer' as itype";
$sql .= " FROM ".MAIN_DB_PREFIX."facture as f LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
$sql .= " WHERE f.entity = ".((int) $conf->entity)." AND f.fk_statut = 1 AND f.paye = 0";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$openInvoices[] = $obj;
	}
	$db->free($resql);
}

/*
 * Actions
 */

if ($action == 'updatepayment' && $user->rights->banksync->import->write) {
		$lineId = GETPOST('lineid', 'int');
		$invoiceId = GETPOST('invoiceid', 'int');
		$invtype = GETPOST('invtype', 'alpha');
		if ($invtype == 'customer' || $invtype == 'supplier') {
			$invoiceType = $invtype;
		} else {
			// Type not posted (e.g. discrepancy select): detect in which table the invoice lives.
			$resT = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $invoiceId));
			$invoiceType = ($resT && $db->num_rows($resT) > 0) ? 'customer' : 'supplier';
			if ($resT) {
				$db->free($resT);
			}
		}
		$accountId = GETPOST('accountid', 'int');

		if (empty($invoiceId)) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorNoInvoiceSelected");
		}
		if (empty($accountId)) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorNoAccountSelected");
		}

		// Resolve the payment mode (code of llx_c_paiement, e.g. VIR). Without it
		// Account::addline() aborts with 'OperNotDefined' and fk_paiement stays 0.
		$paymentMode = trim((string) getDolGlobalString('BANKSYNC_PAYMENT_MODE', 'VIR'));
		if ($paymentMode == '') {
			$paymentMode = 'VIR';
		}
		$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
		if ($paymentModeId <= 0 && $paymentMode != 'VIR') {
			// Fall back to the default bank transfer code if the configured code is unknown.
			$paymentMode = 'VIR';
			$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
		}
		if ($paymentModeId <= 0) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorPaymentModeNotFound", $paymentMode);
		}

		if (!$error) {
			$resLine = $db->query("SELECT rowid, date_op, amount, description, counterparty_name FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity));
			$line = $resLine ? $db->fetch_object($resLine) : null;
			if ($resLine) {
				$db->free($resLine);
			}
			if (!$line) {
				$error++;
				$errors[] = $langs->trans("BankSyncErrorLineNotFound");
			} else {
				$res = banksyncCreatePayment($db, $user, $langs, $invoiceType, $invoiceId, $line, $accountId, $paymentMode);
				if (!empty($res['ok'])) {
					banksyncRefreshImportCounters($db, $import->rowid);
					$accountLabel = isset($accountDisplay[$accountId]) ? $accountDisplay[$accountId] : (isset($accounts[$accountId]) ? $accounts[$accountId] : (string) $accountId);
					$msg = $langs->trans("BankSyncPaymentCreated", $res['paymentRef'], $res['invoiceRef'], price($res['amount'], 0, '', 1, -1, -1, $conf->currency), $accountLabel);
					if (!empty($res['paid'])) {
						$msg .= ' '.$langs->trans("BankSyncInvoiceMarkedPaid", $res['invoiceRef']);
					}
					setEventMessages($msg, null, 'mesgs');
				} else {
					$error++;
					$errors[] = $res['error'];
				}
			}
		}

		if ($error && !empty($errors)) {
			setEventMessages(null, $errors, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab='.$tab.'&token='.newToken());
		exit;
	}

	// Mass action on the Open invoices list: pay every selected invoice from its
	// unique matching bank line. Invoices without exactly one candidate are skipped.
	if ($tab == 'invoices' && $user->rights->banksync->import->write && GETPOST('massaction', 'alpha') == 'linkpayment') {
		$toSelect = GETPOST('toselect', 'array:int');
		$accountId = (int) $import->fk_bank_account;

		$paymentMode = trim((string) getDolGlobalString('BANKSYNC_PAYMENT_MODE', 'VIR'));
		if ($paymentMode == '') {
			$paymentMode = 'VIR';
		}
		$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
		if ($paymentModeId <= 0 && $paymentMode != 'VIR') {
			$paymentMode = 'VIR';
			$paymentModeId = (int) dol_getIdFromCode($db, $paymentMode, 'c_paiement', 'code', 'id', 1);
		}

		$done = 0;
		$skipped = 0;
		$failed = 0;
		if (!empty($toSelect) && $accountId > 0 && $paymentModeId > 0) {
			foreach ($toSelect as $invSel) {
				$invSel = (int) $invSel;
				if ($invSel <= 0) {
					continue;
				}
				// Open customer/supplier invoice with its remaining amount.
				$remCustomer = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture as pf WHERE pf.fk_facture = f.rowid), 0))";
				$remSupplier = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf WHERE pf.fk_facturefourn = f.rowid), 0))";
				$sqlInv = "SELECT f.rowid as id, f.ref, ".$remCustomer." as remaining, 'customer' as itype FROM ".MAIN_DB_PREFIX."facture as f";
				$sqlInv .= " WHERE f.rowid = ".((int) $invSel)." AND f.entity = ".((int) $conf->entity)." AND f.fk_statut = 1 AND f.paye = 0";
				$sqlInv .= " UNION ALL";
				$sqlInv .= " SELECT f.rowid as id, f.ref, ".$remSupplier." as remaining, 'supplier' as itype FROM ".MAIN_DB_PREFIX."facture_fourn as f";
				$sqlInv .= " WHERE f.rowid = ".((int) $invSel)." AND f.entity = ".((int) $conf->entity)." AND f.fk_statut = 1 AND f.paye = 0";
				$resInv = $db->query($sqlInv);
				$invObj = $resInv ? $db->fetch_object($resInv) : null;
				if ($resInv) {
					$db->free($resInv);
				}
				if (!$invObj || abs((float) $invObj->remaining) <= 0.005) {
					continue;
				}

				// Bank lines of this import with exactly the remaining amount,
				// not already matched to another invoice.
				$sqlCand = "SELECT rowid, date_op, amount, description, counterparty_name FROM ".MAIN_DB_PREFIX."banksync_line";
				$sqlCand .= " WHERE fk_import = ".((int) $import->rowid)." AND entity = ".((int) $conf->entity)." AND status <> 'ignored'";
				$sqlCand .= " AND ABS(ABS(amount) - ".sprintf('%.5F', abs((float) $invObj->remaining)).") < 0.01";
				$sqlCand .= " AND NOT (match_type = 'invoice' AND match_id > 0 AND match_id <> ".((int) $invSel).")";
				$sqlCand .= " ORDER BY date_op ASC";
				$resCand = $db->query($sqlCand);
				$cands = array();
				while ($resCand && ($o = $db->fetch_object($resCand))) {
					$cands[] = $o;
				}
				if ($resCand) {
					$db->free($resCand);
				}
				if (count($cands) != 1) {
					$skipped++;
					continue;
				}
				$resPay = banksyncCreatePayment($db, $user, $langs, $invObj->itype, $invObj->id, $cands[0], $accountId, $paymentMode);
				if (!empty($resPay['ok'])) {
					$done++;
				} else {
					$failed++;
					$errors[] = $invObj->ref.': '.$resPay['error'];
				}
			}
		}
		banksyncRefreshImportCounters($db, $import->rowid);
		if ($done > 0) {
			setEventMessages($langs->trans("BankSyncMassPaid", $done), null, 'mesgs');
		}
		if ($skipped > 0) {
			setEventMessages($langs->trans("BankSyncMassSkipped", $skipped), null, 'warnings');
		}
		if ($failed > 0) {
			setEventMessages(null, $errors, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab=invoices&token='.newToken());
		exit;
	}

if ($action == 'ignore' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	// Ignore the line and clear any transfer pairing with its partner line.
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = null, match_id = 0, match_label = '', match_score = 0, transfer_pair = NULL WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity);
	$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = NULL WHERE transfer_pair = ".((int) $lineId)." AND entity = ".((int) $conf->entity));
	if ($db->query($sql)) {
		banksyncRefreshImportCounters($db, $import->rowid);
		setEventMessages($langs->trans("BankSyncLineIgnored"), null, 'mesgs');
	} else {
		setEventMessages(null, array($db->lasterror()), 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab='.$tab.'&token='.newToken());
	exit;
}

if ($action == 'linktransfer' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	$docSel = GETPOST('docsel', 'alpha');

	if ($docSel == '' || preg_match('/^(customer|supplier)_(\d+)$/', $docSel, $m) !== 1) {
		// Clear the link.
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET match_type = 'transfer', match_id = 0, match_label = '', match_score = 0";
		$sql .= " WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND status = 'transfer'";
		if ($db->query($sql)) {
			setEventMessages($langs->trans("BankSyncTransferLinkCleared"), null, 'mesgs');
		} else {
			setEventMessages(null, array($db->lasterror()), 'errors');
		}
	} else {
		$docType = $m[1];
		$docId = (int) $m[2];
		$table = $docType == 'customer' ? 'facture' : 'facture_fourn';
		$resRef = $db->query("SELECT ref FROM ".MAIN_DB_PREFIX.$table." WHERE rowid = ".((int) $docId));
		$ref = ($resRef && ($objRef = $db->fetch_object($resRef))) ? $objRef->ref : '';
		if ($resRef) {
			$db->free($resRef);
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET match_type = 'invoice', match_id = ".((int) $docId).", match_label = '".$db->escape($docType.'_'.($ref != '' ? $ref : $docId))."', match_score = 100";
		$sql .= " WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND status = 'transfer'";
		if ($db->query($sql)) {
			setEventMessages($langs->trans("BankSyncInvoiceLinked", $ref != '' ? $ref : $docId), null, 'mesgs');
		} else {
			setEventMessages(null, array($db->lasterror()), 'errors');
		}
	}
	banksyncRefreshImportCounters($db, $import->rowid);
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab=transfer&token='.newToken());
	exit;
}

if ($tab == 'transfer' && $user->rights->banksync->import->write && in_array(GETPOST('massaction', 'alpha'), array('verify', 'ignore'))) {
	// Mass actions from the checkboxes of the standard transfer list.
	$massAction = GETPOST('massaction', 'alpha');
	$toSelect = GETPOST('toselect', 'array:int');
	$done = 0;
	if (!empty($toSelect)) {
		foreach ($toSelect as $selId) {
			$selId = (int) $selId;
			if ($selId <= 0) {
				continue;
			}
			if ($massAction == 'ignore') {
				$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = NULL WHERE transfer_pair = ".$selId." AND entity = ".((int) $conf->entity));
				$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = null, match_id = 0, match_label = '', match_score = 0, transfer_pair = NULL WHERE rowid = ".$selId." AND entity = ".((int) $conf->entity)." AND status = 'transfer'");
			} else {
				$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified' WHERE rowid = ".$selId." AND entity = ".((int) $conf->entity)." AND status = 'transfer'");
			}
			$done++;
		}
	}
	if ($done > 0) {
		banksyncRefreshImportCounters($db, $import->rowid);
		setEventMessages($langs->trans("BankSyncMassDone", $done), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("BankSyncNoLinesSelected"), null, 'warnings');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab=transfer&token='.newToken());
	exit;
}

if ($action == 'confirmsuggested' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified' WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND status = 'suggested'";
	if ($db->query($sql)) {
		banksyncRefreshImportCounters($db, $import->rowid);
		if ($tab == 'transfer') {
			setEventMessages($langs->trans("BankSyncTransferVerified"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans("BankSyncMatchConfirmed"), null, 'mesgs');
		}
	} else {
		setEventMessages(null, array($db->lasterror()), 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab='.$tab.'&token='.newToken());
	exit;
}

// Book an internal transfer for a statement line (button from the transfer
// tab and the To link page; from=unmatched sends the user back there).
if ($action == 'booktransfer' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	$accountTo = GETPOST('accountto', 'int');
	$from = GETPOST('from', 'alpha');
	$line = banksyncFetchLine($db, $lineId);
	if (!$line) {
		setEventMessages($langs->trans("BankSyncErrorLineNotFound"), null, 'errors');
	} else {
		$resTransfer = banksyncCreateTransfer($db, $user, $langs, $line, (int) $import->fk_bank_account, $accountTo);
		if (!empty($resTransfer['ok'])) {
			banksyncRefreshImportCounters($db, $import->rowid);
			if (!empty($resTransfer['existing'])) {
				setEventMessages($langs->trans("BankSyncEntryLinked"), null, 'mesgs');
			} else {
				$toLabel = isset($accountDisplay[$accountTo]) ? $accountDisplay[$accountTo] : (isset($accounts[$accountTo]) ? $accounts[$accountTo] : (string) $accountTo);
				setEventMessages($langs->trans("BankSyncTransferBooked", price(abs((float) $line->amount), 0, '', 1, -1, -1, $conf->currency), $toLabel), null, 'mesgs');
			}
		} else {
			setEventMessages(null, array($resTransfer['error']), 'errors');
		}
	}
	if ($from == 'unmatched') {
		header('Location: '.dol_buildpath('/banksync/unmatched.php', 1).'?id='.((int) $id).($lineId ? '&lineid='.((int) $lineId) : '').'&token='.newToken());
	} else {
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $id).'&tab=transfer&token='.newToken());
	}
	exit;
}

if ($action == 'reanalyze' && $user->rights->banksync->import->write) {
	$matcher = new BankSyncMatcher($db, $conf->entity);
	$matcher->run($import->rowid);
	setEventMessages($langs->trans("BankSyncReanalyzed"), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&token='.newToken());
	exit;
}

if ($action == 'deleteimport' && $user->rights->banksync->import->delete) {
	$db->begin();
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $import->rowid));
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $import->rowid));
	$db->commit();
	setEventMessages($langs->trans("BankSyncImportDeleted"), null, 'mesgs');
	header('Location: ./index.php?token='.newToken());
	exit;
}

/*
 * View
 */

llxHeader('', $langs->trans("BankSyncDashboardTitle").' '.$import->ref, '', '', 0, 0, '', '', '', 'mod-banksync page-banksync-dashboard');

$head = banksyncDashboardPrepareHead($import, $nbOpenInvoices);
print dol_get_fiche_head($head, $tab, $langs->trans("BankSyncDashboardTitle").' '.$import->ref, -1, 'banksync@banksync');

print '<table class="border centpercent">';
print '<tr><td class="titlefield">'.$langs->trans("BankSyncFile").'</td><td>'.dol_escape_htmltag($import->filename).'</td></tr>';
print '<tr><td>'.$langs->trans("BankSyncBankAccount").'</td><td>'.(isset($accounts[$import->fk_bank_account]) ? dol_escape_htmltag($accounts[$import->fk_bank_account]) : $langs->trans("BankSyncNotSet")).'</td></tr>';
print '<tr><td>'.$langs->trans("BankSyncNbLines").'</td><td>'.$import->nb_lines.'</td></tr>';
print '</table>';
print dol_get_fiche_end();

// Explain what the dashboard actions do so the buttons are not a black box.
print '<div class="wordbreak info">'.img_picto('', 'info').' '.$langs->trans("BankSyncDashboardHelp").'</div>';

if ($error && !empty($errors)) {
	setEventMessages(null, $errors, 'errors');
}

print '<div class="tabsAction">';
if ($user->rights->banksync->import->write) {
	print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reanalyze&token='.newToken().'">'.$langs->trans("BankSyncReanalyze").'</a>';
}
if ($user->rights->banksync->import->delete) {
	print '<a class="butActionDelete" href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=deleteimport&token='.newToken().'" onclick="return confirm(\''.$langs->transnoentities("BankSyncConfirmDeleteImport").'\');">'.$langs->trans("BankSyncDeleteImport").'</a>';
}
print '</div>';

$lineFields = "l.rowid, l.date_op, l.amount, l.description, l.reference, l.counterparty_name, l.counterparty_account, l.movement_type, l.match_type, l.match_id, l.match_label, l.match_score, l.transfer_pair";

function banksyncRenderLine($db, $langs, $conf, $line, $openInvoices, $import, $mode, $docInfo = array(), $accountLabel = '')
{
	$amountClass = $line->amount >= 0 ? 'amount-payment' : 'amount-debit';
	$invoiceOptions = array();
	foreach ($openInvoices as $inv) {
		$invoiceOptions[] = '<option value="'.$inv->rowid.'" data-type="'.$inv->itype.'">'.dol_escape_htmltag($inv->itype == 'customer' ? 'C' : 'S').' '.$inv->ref.' - '.dol_escape_htmltag($inv->socname).' - '.price($inv->total_ttc).'</option>';
	}

	print '<tr class="oddeven">';
	print '<td>'.dol_print_date($line->date_op, 'day').'</td>';
	print '<td class="right '.$amountClass.'">'.price($line->amount).'</td>';
	print '<td>'.dol_escape_htmltag(dol_trunc($line->counterparty_name, 30)).'<br><span class="opacity70">'.dol_escape_htmltag(dol_trunc($line->description, 60)).'</span></td>';

	print '<td>';
	if (!empty($line->match_type) && $line->match_type != 'transfer') {
		$docKey = $line->match_type.'_'.$line->match_id;
		$doc = isset($docInfo[$docKey]) ? $docInfo[$docKey] : null;
		if ($doc) {
			// Rich document info: source badge, ref, thirdparty and note.
			print '<span class="badge badge-info" title="'.dol_escape_htmltag($langs->trans("BankSyncDolibarrSide")).'">'.dol_escape_htmltag($doc['typelabel']).'</span> ';
			print '<a href="'.$doc['url'].'" target="_blank">'.dol_escape_htmltag($doc['ref']).'</a>';
			if ($doc['name'] != '') {
				print '<br>'.dol_escape_htmltag(dol_trunc($doc['name'], 40));
			}
			// The invoice number(s) behind the matched payment or bank movement:
			// this is the receipt the money actually belongs to.
			if (!empty($doc['invrefs'])) {
				print '<br><span class="small"><span class="opacity70">'.$langs->trans("BankSyncInvoiceRefs").':</span> ';
				if (!empty($doc['invlinks'])) {
					$parts = array();
					$seen = array();
					foreach ($doc['invlinks'] as $l) {
						if (!isset($seen[$l['label']])) {
							$seen[$l['label']] = true;
							$parts[] = '<a href="'.dol_escape_htmltag($l['url']).'" target="_blank">'.dol_escape_htmltag($l['label']).'</a>';
						}
					}
					print implode(', ', $parts);
				} else {
					print dol_escape_htmltag($doc['invrefs']);
				}
				print '</span>';
			}
		} else {
			// Fallback: link on the stored match label (translated if it is a core key).
			$url = '';
			if ($line->match_type == 'invoice') {
				$url = dol_buildpath('/compta/facture/card.php', 1).'?id='.$line->match_id;
			} elseif ($line->match_type == 'bank') {
				$url = dol_buildpath('/compta/bank/line.php', 1).'?rowid='.$line->match_id;
			} elseif ($line->match_type == 'payment') {
				$url = dol_buildpath('/compta/paiement/card.php', 1).'?id='.$line->match_id;
			} elseif ($line->match_type == 'payment_supplier') {
				$url = dol_buildpath('/fourn/paiement/card.php', 1).'?id='.$line->match_id;
			}
			$label = banksyncTranslateLabel($line->match_label != '' ? $line->match_label : $line->match_type.' '.$line->match_id);
			print ($url ? '<a href="'.$url.'" target="_blank">'.dol_escape_htmltag($label).'</a>' : dol_escape_htmltag($label));
		}
		print ' <span class="badge badge-info">'.round($line->match_score).'%</span>';
	} elseif ($line->transfer_pair > 0) {
		print '<span class="badge badge-primary">'.$langs->trans("BankSyncTransferPair").'</span>';
	}
	// Quick verification overview under the match, showing EXCLUSIVELY the
	// matched Dolibarr document: the third party of the invoice/payment or the
	// account of a matched bank movement, the document amount and the document
	// note. No CSV fallback: the bank data stays on the left (Tegenpartij
	// column), the Dolibarr data on the right, so both sides can be compared.
	$docKey = (!empty($line->match_type) && $line->match_type != 'transfer') ? $line->match_type.'_'.$line->match_id : '';
	$quickDoc = ($docKey != '' && isset($docInfo[$docKey])) ? $docInfo[$docKey] : null;
	if ($quickDoc && trim((string) $quickDoc['name']) != '') {
		$dir = banksyncTransferDirection($line, $accountLabel, $quickDoc);
		print '<br><span class="small"><span class="opacity70">'.$langs->trans("BankSyncFrom").':</span> '.dol_escape_htmltag(dol_trunc($dir['from'], 40));
		print ' <span class="opacity70">&rarr;</span> ';
		print '<span class="opacity70">'.$langs->trans("BankSyncTo").':</span> '.dol_escape_htmltag(dol_trunc($dir['to'], 40));
		print '</span>';
		print '<br><span class="small"><b>'.price(abs((float) $quickDoc['amount'])).'</b>';
		if (trim((string) $quickDoc['note']) != '') {
			print ' <span class="opacity70">'.dol_escape_htmltag(dol_trunc(banksyncTranslateLabel((string) $quickDoc['note']), 70)).'</span>';
		}
		print '</span>';
	}
	print '</td>';

	print '<td class="right">';
	if ($mode == 'suggested' || $mode == 'verified') {
		if ($line->match_type == 'invoice') {
			// Verified invoice matches have no payment in Dolibarr yet either:
			// one click creates the payment, links it to the invoice and marks
			// the invoice paid when the remaining amount is covered.
			$invType = $line->amount < 0 ? 'supplier' : 'customer';
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="updatepayment">';
			print '<input type="hidden" name="id" value="'.$import->rowid.'">';
			print '<input type="hidden" name="tab" value="'.$mode.'">';
			print '<input type="hidden" name="lineid" value="'.$line->rowid.'">';
			print '<input type="hidden" name="invoiceid" value="'.$line->match_id.'">';
			print '<input type="hidden" name="invtype" value="'.$invType.'">';
			print '<input type="hidden" name="accountid" value="'.$import->fk_bank_account.'">';
			print '<input type="submit" class="button" value="'.$langs->trans("BankSyncUpdatePayment").'" title="'.dol_escape_htmltag($langs->trans("BankSyncUpdatePaymentHelp")).'">';
			print '</form> ';
		}
		if ($mode == 'suggested') {
			print '<a class="butAction smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=suggested&action=confirmsuggested&lineid='.$line->rowid.'&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans("BankSyncConfirmOnlyHelp")).'">'.$langs->trans("BankSyncConfirmOnly").'</a> ';
			print '<a class="butActionDelete smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=suggested&action=ignore&lineid='.$line->rowid.'&token='.newToken().'">'.$langs->trans("BankSyncIgnore").'</a>';
		}
	} elseif ($mode == 'discrepancy') {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="updatepayment">';
		print '<input type="hidden" name="id" value="'.$import->rowid.'">';
		print '<input type="hidden" name="tab" value="discrepancy">';
		print '<input type="hidden" name="lineid" value="'.$line->rowid.'">';
		print '<input type="hidden" name="accountid" value="'.$import->fk_bank_account.'">';
		print '<select name="invoiceid" class="flat maxwidth200">';
		print '<option value="">-- '.$langs->trans("BankSyncSelectInvoice").' --</option>';
		print implode('', $invoiceOptions);
		print '</select> ';
		print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("BankSyncUpdatePayment").'" title="'.dol_escape_htmltag($langs->trans("BankSyncUpdatePaymentHelp")).'">';
		print '</form> ';
		print '<a class="butActionDelete smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=discrepancy&action=ignore&lineid='.$line->rowid.'&token='.newToken().'">'.$langs->trans("BankSyncIgnoreFee").'</a>';
	} elseif ($mode == 'transfer') {
		if ($line->transfer_pair > 0) {
			print '<a class="butAction smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=transfer&action=confirmsuggested&lineid='.$line->rowid.'&token='.newToken().'">'.$langs->trans("BankSyncVerifyTransfer").'</a>';
		} else {
			print '<span class="opacity70">'.$langs->trans("BankSyncTransferUnpaired").'</span> ';
			print '<a class="butActionDelete smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=transfer&action=ignore&lineid='.$line->rowid.'&token='.newToken().'">'.$langs->trans("BankSyncIgnore").'</a>';
		}
	}
	print '</td></tr>';
}

$tabsDef = array(
	'verified' => array('sql' => "l.status = 'verified'", 'mode' => 'verified'),
	'suggested' => array('sql' => "l.status = 'suggested'", 'mode' => 'suggested'),
	'discrepancy' => array('sql' => "l.status = 'discrepancy'", 'mode' => 'discrepancy'),
);

/**
 * Translate core bank line labels like "(CustomerInvoicePayment)" into the
 * current language, so a payment source is readable instead of a raw key.
 *
 * @param string $label Raw label
 * @return string
 */
function banksyncTranslateLabel($label)
{
	global $langs;

	$label = (string) $label;
	if (preg_match('/^\(([^)]+)\)$/', $label, $m)) {
		$translated = $langs->trans($m[1]);
		if ($translated != '' && $translated != $m[1]) {
			return $translated;
		}
		return $m[1];
	}
	return $label;
}





/**
 * Print the JS that submits the list form when a column-chooser checkbox
 * changes. Dolibarr 22.0.3 only updates the hidden selectedfields input but
 * never submits, so the list would only extend after the next manual search.
 * The change event fires after the component's own click handler has updated
 * the hidden input, so the POST carries the new column list.
 *
 * @return void
 */
/**
 * Print the JS that makes the records-per-page selector navigate by GET,
 * the same mechanism as the pagination links. The core selector submits the
 * surrounding form instead, which does not work on this page, so the core
 * change handler is removed first to avoid a double action.
 *
 * @param string $baseUrl Page URL with every parameter except limit/page (JS-escaped)
 * @param int    $page    Current page number
 * @return void
 */
/**
 * Return the "From" and "To" labels of a bank line: money either goes out of
 * the import bank account to the counterparty, or comes in from the
 * counterparty into the import bank account. When the line is matched to a
 * Dolibarr document, the document side (third party of the invoice/payment or
 * the account of a matched bank movement) is used instead of the raw CSV data.
 *
 * @param object  $line         Bank line
 * @param string  $accountLabel Label of the import bank account
 * @param array   $doc          Matched document info (banksyncLoadDocInfo), optional
 * @return array from, to
 */
function banksyncTransferDirection($line, $accountLabel, $doc = null)
{
	$counterparty = '';
	if (is_array($doc) && trim((string) $doc['name']) != '') {
		// The side of the matched Dolibarr document (bank mutation or ticket).
		$counterparty = trim((string) $doc['name']);
	}
	if ($counterparty == '') {
		// No matched document (or it has no third party): fall back to the CSV data.
		$counterparty = trim((string) $line->counterparty_name);
		if (trim((string) $line->counterparty_account) != '') {
			$counterparty .= ($counterparty != '' ? ' ' : '').'('.trim((string) $line->counterparty_account).')';
		}
	}
	if ($counterparty == '') {
		$counterparty = '?';
	}
	if ((float) $line->amount < 0) {
		return array('from' => $accountLabel, 'to' => $counterparty);
	}
	return array('from' => $counterparty, 'to' => $accountLabel);
}

/**
 * Sort transfer lines so paired Out/In lines sit next to each other,
 * unpaired lines last. Within a pair the Out line (negative) comes first.
 *
 * @param object $a Line A
 * @param object $b Line B
 * @return int
 */
function banksyncTransferSort($a, $b)
{
	$ga = $a->transfer_pair > 0 ? min((int) $a->rowid, (int) $a->transfer_pair) : 10000000 + (int) $a->rowid;
	$gb = $b->transfer_pair > 0 ? min((int) $b->rowid, (int) $b->transfer_pair) : 10000000 + (int) $b->rowid;
	if ($ga == $gb) {
		if ($a->amount == $b->amount) {
			return ((int) $a->rowid < (int) $b->rowid) ? -1 : 1;
		}
		return ($a->amount < $b->amount) ? -1 : 1;
	}
	return ($ga < $gb) ? -1 : 1;
}

/**
 * Return significant name tokens (>= 3 chars) in lower case.
 *
 * @param string $text Text
 * @return string[]
 */
function banksyncNameTokens($text)
{
	$tokens = preg_split('/[^a-z0-9]+/', strtolower((string) $text), -1, PREG_SPLIT_NO_EMPTY);
	$out = array();
	if (is_array($tokens)) {
		foreach ($tokens as $t) {
			if (strlen($t) >= 3) {
				$out[] = $t;
			}
		}
	}
	return $out;
}

/**
 * True when both texts share at least one significant token.
 *
 * @param string $textA Text A
 * @param string $textB Text B
 * @return bool
 */
function banksyncHasCommonToken($textA, $textB)
{
	return count(array_intersect(banksyncNameTokens($textA), banksyncNameTokens($textB))) > 0;
}

/**
 * Escape text and bold the tokens that also occur in the other text, so
 * similarities between bank statement and Dolibarr document are visible.
 *
 * @param string $text      Text to render
 * @param string $otherText Text to compare with
 * @return string HTML
 */
function banksyncHighlightCommon($text, $otherText)
{
	$other = array_flip(banksyncNameTokens($otherText));
	$parts = preg_split('/([A-Za-z0-9]{3,})/', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE);
	if (!is_array($parts)) {
		return dol_escape_htmltag((string) $text);
	}
	$res = '';
	foreach ($parts as $i => $part) {
		if ($i % 2 == 1) {
			$res .= isset($other[strtolower($part)]) ? '<b>'.dol_escape_htmltag($part).'</b>' : dol_escape_htmltag($part);
		} else {
			$res .= dol_escape_htmltag($part);
		}
	}
	return $res;
}

/**
 * Load the Dolibarr documents linked to transfer lines for the comparison list.
 *
 * @param DoliDB $db    Database handler
 * @param array  $lines Transfer lines
 * @return array key "type_id" => array(ref, name, amount, date, note, url, typelabel)
 */
function banksyncLoadDocInfo($db, $lines)
{
	global $langs;

	$docInfo = array();
	$ids = array('invoice' => array(), 'payment' => array(), 'payment_supplier' => array(), 'bank' => array());
	foreach ($lines as $l) {
		$type = (string) $l->match_type;
		$id = (int) $l->match_id;
		if ($id <= 0 || !isset($ids[$type])) {
			continue;
		}
		$ids[$type][] = $id;
	}

	if (!empty($ids['invoice'])) {
		$in = implode(',', array_map('intval', array_unique($ids['invoice'])));

		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.datef, f.note_private, s.nom";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.rowid IN (".$in.")";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$docInfo['invoice_'.$obj->rowid] = array(
					'typelabel' => $langs->trans("BankSyncDocInvoice"),
					'ref' => (string) $obj->ref,
					'name' => (string) $obj->nom,
					'amount' => (float) $obj->total_ttc,
					'date' => $db->jdate($obj->datef),
					'note' => (string) $obj->note_private,
					'url' => dol_buildpath('/compta/facture/card.php', 1).'?id='.$obj->rowid,
				'account' => '',
				'invrefs' => (string) $obj->ref,
				'invlinks' => array(array('url' => dol_buildpath('/compta/facture/card.php', 1).'?id='.$obj->rowid, 'label' => (string) $obj->ref)),
				'links' => array(),
			);
			}
			$db->free($resql);
		}

		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.datef, f.note_private, s.nom";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.rowid IN (".$in.")";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$docInfo['invoice_'.$obj->rowid] = array(
					'typelabel' => $langs->trans("BankSyncDocInvoice"),
					'ref' => (string) $obj->ref,
					'name' => (string) $obj->nom,
					'amount' => (float) $obj->total_ttc,
					'date' => $db->jdate($obj->datef),
					'note' => (string) $obj->note_private,
					'url' => dol_buildpath('/fourn/facture/card.php', 1).'?id='.$obj->rowid,
				'account' => '',
				'invrefs' => (string) $obj->ref,
				'invlinks' => array(array('url' => dol_buildpath('/fourn/facture/card.php', 1).'?id='.$obj->rowid, 'label' => (string) $obj->ref)),
				'links' => array(),
			);
			}
			$db->free($resql);
		}
	}

	if (!empty($ids['payment'])) {
		$sql = "SELECT p.rowid, p.ref, p.amount, p.datep, p.note, GROUP_CONCAT(DISTINCT s.nom) as socnames, GROUP_CONCAT(DISTINCT f.ref) as invrefs";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."paiement_facture as pf ON pf.fk_paiement = p.rowid";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE p.rowid IN (".implode(',', array_map('intval', array_unique($ids['payment']))).")";
		$sql .= " GROUP BY p.rowid";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$note = (string) $obj->note;
				if ($obj->invrefs != '') {
					$note = trim($note.' ('.$obj->invrefs.')');
				}
				$docInfo['payment_'.$obj->rowid] = array(
					'typelabel' => $langs->trans("BankSyncDocPayment"),
					'ref' => (string) $obj->ref,
					'name' => (string) $obj->socnames,
					'amount' => (float) $obj->amount,
					'date' => $db->jdate($obj->datep),
					'note' => $note,
					'url' => dol_buildpath('/compta/paiement/card.php', 1).'?id='.$obj->rowid,
					'account' => '',
					'invrefs' => (string) $obj->invrefs,
					'invlinks' => array(),
					'links' => array(),
				);
			}
			$db->free($resql);
		}
		// Invoice links: ref per paid invoice, clickable in the Match column.
		$sql = "SELECT pf.fk_paiement, f.rowid as fid, f.ref";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
		$sql .= " JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture";
		$sql .= " WHERE pf.fk_paiement IN (".implode(',', array_map('intval', array_unique($ids['payment']))).")";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				if (isset($docInfo['payment_'.$obj->fk_paiement])) {
					$docInfo['payment_'.$obj->fk_paiement]['invlinks'][] = array(
						'url' => dol_buildpath('/compta/facture/card.php', 1).'?id='.$obj->fid,
						'label' => (string) $obj->ref,
					);
				}
			}
			$db->free($resql);
		}
	}

	if (!empty($ids['payment_supplier'])) {
		$sql = "SELECT p.rowid, p.ref, p.amount, p.datep, p.note, GROUP_CONCAT(DISTINCT s.nom) as socnames, GROUP_CONCAT(DISTINCT f.ref) as invrefs";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiementfourn as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf ON pf.fk_paiementfourn = p.rowid";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = pf.fk_facturefourn";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE p.rowid IN (".implode(',', array_map('intval', array_unique($ids['payment_supplier']))).")";
		$sql .= " GROUP BY p.rowid";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$note = (string) $obj->note;
				if ($obj->invrefs != '') {
					$note = trim($note.' ('.$obj->invrefs.')');
				}
				$docInfo['payment_supplier_'.$obj->rowid] = array(
					'typelabel' => $langs->trans("BankSyncDocPayment"),
					'ref' => (string) $obj->ref,
					'name' => (string) $obj->socnames,
					'amount' => (float) $obj->amount,
					'date' => $db->jdate($obj->datep),
					'note' => $note,
					'url' => dol_buildpath('/fourn/paiement/card.php', 1).'?id='.$obj->rowid,
					'account' => '',
					'invrefs' => (string) $obj->invrefs,
					'invlinks' => array(),
					'links' => array(),
				);
			}
			$db->free($resql);
		}
		// Supplier invoice links: ref per paid invoice, clickable in the Match column.
		$sql = "SELECT pf.fk_paiementfourn, f.rowid as fid, f.ref";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf";
		$sql .= " JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = pf.fk_facturefourn";
		$sql .= " WHERE pf.fk_paiementfourn IN (".implode(',', array_map('intval', array_unique($ids['payment_supplier']))).")";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				if (isset($docInfo['payment_supplier_'.$obj->fk_paiementfourn])) {
					$docInfo['payment_supplier_'.$obj->fk_paiementfourn]['invlinks'][] = array(
						'url' => dol_buildpath('/fourn/facture/card.php', 1).'?id='.$obj->fid,
						'label' => (string) $obj->ref,
					);
				}
			}
			$db->free($resql);
		}
	}

	if (!empty($ids['bank'])) {
		$bankIds = implode(',', array_map('intval', array_unique($ids['bank'])));
		$sql = "SELECT b.rowid, b.label, b.amount, b.dateo, ba.label as accountname";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank as b";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account";
		$sql .= " WHERE b.rowid IN (".$bankIds.")";
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$docInfo['bank_'.$obj->rowid] = array(
					'typelabel' => $langs->trans("BankSyncDocBank"),
					'ref' => '#'.$obj->rowid,
					'name' => (string) $obj->accountname,
					'amount' => (float) $obj->amount,
					'date' => $db->jdate($obj->dateo),
					'note' => (string) $obj->label,
					'url' => dol_buildpath('/compta/bank/line.php', 1).'?rowid='.$obj->rowid,
					'account' => (string) $obj->accountname,
					'links' => array(),
				);
			}
			$db->free($resql);
		}
		// The links stored on the bank line (payment, thirdparty, ...) show the real source.
		$sql = "SELECT bu.fk_bank, bu.url_id, bu.url, bu.label, bu.type";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank_url as bu";
		$sql .= " WHERE bu.fk_bank IN (".$bankIds.")";
		$payMap = array(); // payment id => bank line id
		$paySupMap = array();
		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$docInfo['bank_'.$obj->fk_bank]['links'][] = array(
					'url' => (string) $obj->url,
					'label' => banksyncTranslateLabel($obj->label),
					'type' => (string) $obj->type,
				);
				if ((int) $obj->url_id > 0) {
					if ($obj->type == 'payment_supplier') {
						$paySupMap[(int) $obj->url_id] = (int) $obj->fk_bank;
					} elseif ($obj->type == 'payment') {
						$payMap[(int) $obj->url_id] = (int) $obj->fk_bank;
					}
				}
			}
			$db->free($resql);
		}
		// Behind every payment link there are the invoice number(s) and the
		// third party: show them in the Match column, not just "#rowid".
		if (!empty($payMap)) {
			$sql = "SELECT p.rowid as pid, f.rowid as fid, f.ref, s.nom";
			$sql .= " FROM ".MAIN_DB_PREFIX."paiement as p";
			$sql .= " JOIN ".MAIN_DB_PREFIX."paiement_facture as pf ON pf.fk_paiement = p.rowid";
			$sql .= " JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " WHERE p.rowid IN (".implode(',', array_map('intval', array_keys($payMap))).")";
			$resql = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$key = 'bank_'.(isset($payMap[$obj->pid]) ? $payMap[$obj->pid] : 0);
					if (!isset($docInfo[$key])) {
						continue;
					}
					$docInfo[$key]['invrefs'] = trim((isset($docInfo[$key]['invrefs']) && $docInfo[$key]['invrefs'] != '' ? $docInfo[$key]['invrefs'].', ' : '').(string) $obj->ref);
					$docInfo[$key]['invlinks'][] = array(
						'url' => dol_buildpath('/compta/facture/card.php', 1).'?id='.((int) $obj->fid),
						'label' => (string) $obj->ref,
					);
					if ((string) $obj->nom != '' && (!isset($docInfo[$key]['name']) || $docInfo[$key]['name'] == '' || $docInfo[$key]['name'] == $docInfo[$key]['account'])) {
						$docInfo[$key]['name'] = (string) $obj->nom;
					}
				}
				$db->free($resql);
			}
		}
		if (!empty($paySupMap)) {
			$sql = "SELECT p.rowid as pid, f.rowid as fid, f.ref, s.nom";
			$sql .= " FROM ".MAIN_DB_PREFIX."paiementfourn as p";
			$sql .= " JOIN ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf ON pf.fk_paiementfourn = p.rowid";
			$sql .= " JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = pf.fk_facturefourn";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " WHERE p.rowid IN (".implode(',', array_map('intval', array_keys($paySupMap))).")";
			$resql = $db->query($sql);
			if ($resql) {
				while ($obj = $db->fetch_object($resql)) {
					$key = 'bank_'.(isset($paySupMap[$obj->pid]) ? $paySupMap[$obj->pid] : 0);
					if (!isset($docInfo[$key])) {
						continue;
					}
					$docInfo[$key]['invrefs'] = trim((isset($docInfo[$key]['invrefs']) && $docInfo[$key]['invrefs'] != '' ? $docInfo[$key]['invrefs'].', ' : '').(string) $obj->ref);
					$docInfo[$key]['invlinks'][] = array(
						'url' => dol_buildpath('/fourn/facture/card.php', 1).'?id='.((int) $obj->fid),
						'label' => (string) $obj->ref,
					);
					if ((string) $obj->nom != '' && (!isset($docInfo[$key]['name']) || $docInfo[$key]['name'] == '' || $docInfo[$key]['name'] == $docInfo[$key]['account'])) {
						$docInfo[$key]['name'] = (string) $obj->nom;
					}
				}
				$db->free($resql);
			}
		}
		// Initialize the new keys on bank docs without a payment link too.
		foreach ($docInfo as $key => $d) {
			if (strpos($key, 'bank_') === 0) {
				if (!isset($docInfo[$key]['invrefs'])) $docInfo[$key]['invrefs'] = '';
				if (!isset($docInfo[$key]['invlinks'])) $docInfo[$key]['invlinks'] = array();
			}
		}
	}

	return $docInfo;
}

$def = isset($tabsDef[$tab]) ? $tabsDef[$tab] : null;
if ($def !== null) {
	$tabLines = array();
	$sql = "SELECT ".$lineFields;
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l";
	$sql .= " WHERE l.fk_import = ".((int) $import->rowid)." AND l.entity = ".((int) $conf->entity)." AND ".$def['sql'];
	$sql .= " ORDER BY l.date_op DESC, l.rowid DESC";
	$sql .= " LIMIT 1000";

	$resql = $db->query($sql);
	if ($resql) {
		while ($line = $db->fetch_object($resql)) {
			$tabLines[] = $line;
		}
		$db->free($resql);
	}
	$docInfo = banksyncLoadDocInfo($db, $tabLines);
	$accountLabel = isset($accountDisplay[$import->fk_bank_account]) ? $accountDisplay[$import->fk_bank_account] : (isset($accounts[$import->fk_bank_account]) ? $accounts[$import->fk_bank_account] : '');

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Date").'</th>';
	print '<th class="right">'.$langs->trans("Amount").'</th>';
	print '<th>'.$langs->trans("BankSyncCounterparty").'</th>';
	print '<th>'.$langs->trans("BankSyncMatch").'</th>';
	print '<th class="right">'.$langs->trans("BankSyncActions").'</th>';
	print '</tr>';

	if (empty($tabLines)) {
		print '<tr class="oddeven"><td colspan="5" class="opacity70">'.$langs->trans("BankSyncNoLines").'</td></tr>';
	} else {
		foreach ($tabLines as $line) {
			banksyncRenderLine($db, $langs, $conf, $line, $openInvoices, $import, $def['mode'], $docInfo, $accountLabel);
		}
	}
	print '</table></div>';
}


if ($tab == 'transfer') {
	// Transfer review as a standard Dolibarr list: filters, sorting, column
	// chooser, pagination and mass actions, with the linked Dolibarr document
	// (amount, thirdparty, note, bank links) next to every bank line.
	$arrayfields = array(
		'l.date_op' => array('label' => 'Date', 'checked' => 1),
		'l.fromto' => array('label' => 'BankSyncFromTo', 'checked' => 1),
		'l.counterparty_name' => array('label' => 'BankSyncCounterparty', 'checked' => 1),
		'l.amount' => array('label' => 'Amount', 'checked' => 1),
		'l.reference' => array('label' => 'Ref', 'checked' => 1),
		'd.doc' => array('label' => 'BankSyncDocLinked', 'checked' => 1),
		'd.docamount' => array('label' => 'BankSyncDocAmount', 'checked' => 1),
		'd.docnote' => array('label' => 'BankSyncNote', 'checked' => 1),
		'd.compare' => array('label' => 'BankSyncCompare', 'checked' => 1),
	);
	$sortableFields = array('l.date_op', 'l.counterparty_name', 'l.amount', 'l.reference');

	$varpage = $_SERVER['PHP_SELF'];
	if (GETPOST('formfilteraction', 'alpha') == 'listafterchangingselectedfields') {
		$tabparam = array();
		$tabparam['MAIN_SELECTEDFIELDS_'.$varpage] = GETPOST('selectedfields', 'alpha');
		dol_set_user_param($db, $conf, $user, $tabparam);
	}

	$limit = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : (empty($conf->liste_limit) ? 25 : $conf->liste_limit);
	$sortfield = GETPOST('sortfield', 'aZ09comma');
	$sortorder = GETPOST('sortorder', 'aZ09comma');
	if (!in_array($sortfield, $sortableFields)) {
		// Default sort keeps the Out/In lines of a transfer pair adjacent.
		$sortfield = 'l.pairgroup';
		$sortorder = 'ASC';
	}
	$page = GETPOSTISSET('pageplusone') ? (GETPOST('pageplusone', 'int') - 1) : GETPOST('page', 'int');
	if ($page < 0) {
		$page = 0;
	}
	$offset = $limit * $page;

	$searchSall = trim(GETPOST('search_sall', 'alpha'));
	$searchAmount = trim(GETPOST('search_amount', 'alpha'));
	$searchState = GETPOST('search_state', 'alpha');
	$param = '&id='.$id.'&tab='.$tab;
	if ($searchSall != '') {
		$param .= '&search_sall='.urlencode($searchSall);
	}
	if ($searchAmount != '') {
		$param .= '&search_amount='.urlencode($searchAmount);
	}
	if ($searchState != '') {
		$param .= '&search_state='.urlencode($searchState);
	}

	// Keeps the paired Out/In lines of a transfer adjacent, unpaired lines last.
	$pairGroupSql = "CASE WHEN l.transfer_pair > 0 AND l.transfer_pair < l.rowid THEN l.transfer_pair WHEN l.transfer_pair > 0 THEN l.rowid ELSE 10000000 + l.rowid END";

	// The state filter "verified" shows the verified transfers of the bank account.
	$sqlWhere = "l.fk_import = ".((int) $import->rowid)." AND l.entity = ".((int) $conf->entity)." AND l.status = ".($searchState == 'verified' ? "'verified'" : "'transfer'");
	if ($searchState == 'verified') {
		$sqlWhere .= " AND (l.match_type = 'transfer' OR (l.transfer_pair IS NOT NULL AND l.transfer_pair > 0))";
	}
	if ($searchSall != '') {
		$like = "'%".$db->escape($searchSall)."%'";
		$sqlWhere .= " AND (l.counterparty_name LIKE ".$like." OR l.description LIKE ".$like." OR l.reference LIKE ".$like." OR l.counterparty_account LIKE ".$like." OR l.match_label LIKE ".$like.")";
	}
	if ($searchAmount != '') {
		$searchAmountSql = (float) str_replace(',', '.', preg_replace('/[^0-9,\.]/', '', $searchAmount));
		$sqlWhere .= " AND ABS(l.amount) >= ".($searchAmountSql - 0.005)." AND ABS(l.amount) <= ".($searchAmountSql + 0.005);
	}
	if ($searchState == 'paired') {
		$sqlWhere .= " AND l.transfer_pair > 0";
	} elseif ($searchState == 'unpaired') {
		$sqlWhere .= " AND (l.transfer_pair IS NULL OR l.transfer_pair = 0)";
	} elseif ($searchState == 'linked') {
		$sqlWhere .= " AND l.match_id > 0";
	} elseif ($searchState == 'unlinked') {
		$sqlWhere .= " AND (l.match_id IS NULL OR l.match_id = 0)";
	}

	// Total number of records for the pagination bar.
	$sqlCount = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."banksync_line as l WHERE ".$sqlWhere;
	$nbtotalofrecords = 0;
	$resCount = $db->query($sqlCount);
	if ($resCount) {
		$objCount = $db->fetch_object($resCount);
		$nbtotalofrecords = $objCount ? (int) $objCount->nb : 0;
		$db->free($resCount);
	}

	$sql = "SELECT ".$pairGroupSql." as pairgroup, ".$lineFields;
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l";
	$sql .= " WHERE ".$sqlWhere;
	$sql .= " ORDER BY ".$sortfield.' '.$sortorder.", l.rowid ASC";
	$sql .= $db->plimit($limit + 1, $offset);
	$resql = $db->query($sql);
	$transferLines = array();
	if ($resql) {
		while ($line = $db->fetch_object($resql)) {
			$transferLines[] = $line;
		}
		$db->free($resql);
	}
	$num = count($transferLines);
	// Only show $limit rows; the possible extra row was fetched to detect a next page.
	$transferLines = array_slice($transferLines, 0, $limit);

	$docInfo = banksyncLoadDocInfo($db, $transferLines);
	$accountLabel = isset($accountDisplay[$import->fk_bank_account]) ? $accountDisplay[$import->fk_bank_account] : (isset($accounts[$import->fk_bank_account]) ? $accounts[$import->fk_bank_account] : '');

	// Options for manually linking an invoice to a transfer, rendered as a
	// searchable combobox so it stays practical with hundreds of invoices.
	$invoiceSelArray = array();
	foreach ($openInvoices as $inv) {
		$invoiceSelArray[($inv->itype == 'customer' ? 'customer_' : 'supplier_').$inv->rowid] = ($inv->itype == 'customer' ? 'C ' : 'S ').$inv->ref.' - '.$inv->socname.' - '.price($inv->total_ttc);
	}

	$dateTolerance = (int) getDolGlobalString('BANKSYNC_DATE_TOLERANCE', 3);

	$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $varpage);
	banksyncColumnChooserAutoSubmit();
	$massactionbutton = $form->selectMassAction('', array('verify' => $langs->trans("BankSyncMassVerify"), 'ignore' => $langs->trans("BankSyncMassIgnore")), 1);

	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="transferlistform">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="formfilteraction" value="listafterchangingselectedfields">';
	print '<input type="hidden" name="action" value="massaction">';
	print '<input type="hidden" name="id" value="'.$id.'">';
	print '<input type="hidden" name="tab" value="transfer">';
	print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
	print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';
	print '<input type="hidden" name="page" value="'.$page.'">';

	print_barre_liste($langs->trans("BankSyncTransferList"), $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, $massactionbutton, $num, $nbtotalofrecords, 'bank', 0, '', '', $limit);
	banksyncLimitSelectorNav(dol_escape_js($_SERVER['PHP_SELF'].'?'.$param.'&sortfield='.urlencode($sortfield).'&sortorder='.urlencode($sortorder)), $page);

	print '<div class="div-table-responsive">';
	print '<table class="tagtable nobottomiftotal liste">';

	print '<tr class="liste_titre">';
	print '<td class="checkforselect"></td>';
	if (!empty($arrayfields['l.date_op']['checked'])) {
		print_liste_field_titre($arrayfields['l.date_op']['label'], $_SERVER['PHP_SELF'], 'l.date_op', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['l.fromto']['checked'])) {
		print_liste_field_titre($arrayfields['l.fromto']['label'], $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['l.counterparty_name']['checked'])) {
		print_liste_field_titre($arrayfields['l.counterparty_name']['label'], $_SERVER['PHP_SELF'], 'l.counterparty_name', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['l.amount']['checked'])) {
		print_liste_field_titre($arrayfields['l.amount']['label'], $_SERVER['PHP_SELF'], 'l.amount', '', $param, 'class="right"', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['l.reference']['checked'])) {
		print_liste_field_titre($arrayfields['l.reference']['label'], $_SERVER['PHP_SELF'], 'l.reference', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['d.doc']['checked'])) {
		print_liste_field_titre($arrayfields['d.doc']['label'], $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['d.docamount']['checked'])) {
		print_liste_field_titre($arrayfields['d.docamount']['label'], $_SERVER['PHP_SELF'], '', '', $param, 'class="right"', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['d.docnote']['checked'])) {
		print_liste_field_titre($arrayfields['d.docnote']['label'], $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
	}
	if (!empty($arrayfields['d.compare']['checked'])) {
		print_liste_field_titre($arrayfields['d.compare']['label'], $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
	}
	print '<th class="liste_titre right actioncolumn">'.$selectedfields.'</th>';
	print '</tr>';

	// Filter row
	print '<tr class="liste_titre_filter">';
	print '<td class="liste_titre"></td>';
	if (!empty($arrayfields['l.date_op']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['l.fromto']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['l.counterparty_name']['checked'])) {
		print '<td class="liste_titre"><input type="text" class="flat maxwidth100" name="search_sall" value="'.dol_escape_htmltag($searchSall).'" title="'.dol_escape_htmltag($langs->trans("Search")).'"></td>';
	}
	if (!empty($arrayfields['l.amount']['checked'])) {
		print '<td class="liste_titre right"><input type="text" class="flat maxwidth75" name="search_amount" value="'.dol_escape_htmltag($searchAmount).'" title="'.dol_escape_htmltag($langs->trans("Amount")).'"></td>';
	}
	if (!empty($arrayfields['l.reference']['checked'])) {
		print '<td class="liste_titre">';
		print '<select class="flat" name="search_state">';
		print '<option value=""></option>';
		print '<option value="paired"'.($searchState == 'paired' ? ' selected' : '').'>'.$langs->trans("BankSyncTransferPair").'</option>';
		print '<option value="unpaired"'.($searchState == 'unpaired' ? ' selected' : '').'>'.$langs->trans("BankSyncUnpaired").'</option>';
		print '<option value="linked"'.($searchState == 'linked' ? ' selected' : '').'>'.$langs->trans("BankSyncLinked").'</option>';
		print '<option value="unlinked"'.($searchState == 'unlinked' ? ' selected' : '').'>'.$langs->trans("BankSyncUnlinked").'</option>';
		print '<option value="verified"'.($searchState == 'verified' ? ' selected' : '').'>'.$langs->trans("BankSyncVerifiedTransfers").'</option>';
		print '</select>';
		print '</td>';
	}
	if (!empty($arrayfields['d.doc']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['d.docamount']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['d.docnote']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['d.compare']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	print '<td class="liste_titre right actioncolumn">';
	$form->showFilterButtons();
	print '</td>';
	print '</tr>';
	$form->showCheckAddButtons('checkforselect', 1);

	if (empty($transferLines)) {
		print '<tr class="oddeven"><td colspan="11" class="opacity70">'.$langs->trans("BankSyncNoLines").'</td></tr>';
	} else {
		foreach ($transferLines as $line) {
			$docKey = (string) $line->match_type.'_'.$line->match_id;
			$doc = ($line->match_type && $line->match_type != 'transfer' && isset($docInfo[$docKey])) ? $docInfo[$docKey] : null;
			$docName = $doc ? $doc['name'] : '';

			print '<tr class="oddeven">';

			print '<td class="checkforselect"><input type="checkbox" class="flat checkforselect" name="toselect[]" value="'.$line->rowid.'"></td>';

			// Date + direction of the transfer
			if (!empty($arrayfields['l.date_op']['checked'])) {
				print '<td class="nowraponall">'.dol_print_date($line->date_op, 'day').'<br>';
				if ($line->transfer_pair > 0) {
					print '<span class="badge badge-primary" title="'.dol_escape_htmltag($langs->trans("BankSyncTransferPair")).'">'.($line->amount < 0 ? $langs->trans("BankSyncTransferOut") : $langs->trans("BankSyncTransferIn")).'</span>';
				} else {
					print '<span class="badge badge-warning" title="'.dol_escape_htmltag($langs->trans("BankSyncTransferUnpaired")).'">'.$langs->trans("BankSyncUnpaired").'</span>';
				}
				if ($line->status == 'verified') {
					print ' <span class="badge badge-success" title="'.dol_escape_htmltag($langs->trans("BankSyncVerifiedMark")).'">&#10003;</span>';
				}
				print '</td>';
			}

			// From -> To summary of the transfer: direction, amount and note
			if (!empty($arrayfields['l.fromto']['checked'])) {
				$dir = banksyncTransferDirection($line, $accountLabel, $doc);
				$transferNote = $doc ? banksyncTranslateLabel($doc['note']) : (string) $line->description;
				print '<td class="small">';
				print '<b>'.price(abs((float) $line->amount)).'</b><br>';
				print '<span class="opacity70">'.$langs->trans("BankSyncFrom").':</span> '.dol_escape_htmltag(dol_trunc($dir['from'], 40)).'<br>';
				print '<span class="opacity70">'.$langs->trans("BankSyncTo").':</span> '.dol_escape_htmltag(dol_trunc($dir['to'], 40));
				if (trim($transferNote) != '') {
					print '<br><span class="opacity70">'.dol_escape_htmltag(dol_trunc($transferNote, 80)).'</span>';
				}
				print '</td>';
			}

			// Bank statement side: counterparty + communication, shared tokens bolded
			if (!empty($arrayfields['l.counterparty_name']['checked'])) {
				print '<td>'.banksyncHighlightCommon($line->counterparty_name, $docName);
				print '<br><span class="opacity70">'.dol_escape_htmltag(dol_trunc($line->description, 120)).'</span></td>';
			}

			// Bank statement amount
			if (!empty($arrayfields['l.amount']['checked'])) {
				print '<td class="right '.($line->amount >= 0 ? 'amount-payment' : 'amount-debit').'">'.price($line->amount).'</td>';
			}

			// Bank statement reference / counterparty account
			if (!empty($arrayfields['l.reference']['checked'])) {
				print '<td>'.dol_escape_htmltag($line->reference);
				if ($line->counterparty_account != '') {
					print '<br><span class="opacity70">'.dol_escape_htmltag($line->counterparty_account).'</span>';
				}
				print '</td>';
			}

			// Dolibarr document: source badge + ref + thirdparty (or link form)
			if (!empty($arrayfields['d.doc']['checked'])) {
				if ($doc) {
					print '<td><span class="badge badge-info" title="'.dol_escape_htmltag($langs->trans("BankSyncDolibarrSide")).'">'.dol_escape_htmltag($doc['typelabel']).'</span> ';
					print '<a href="'.$doc['url'].'" target="_blank">'.dol_escape_htmltag($doc['ref']).'</a>';
					if ($docName != '') {
						print '<br>'.banksyncHighlightCommon($docName, $line->counterparty_name);
					}
					print '</td>';
				} else {
					print '<td><span class="opacity70">'.$langs->trans("BankSyncUnlinked").'</span>';
					if ($user->rights->banksync->import->write && !empty($openInvoices)) {
						// GET-based link form (nested POST forms are not allowed
						// inside the mass-action form of the list). Select2 makes
						// the list searchable by ref, name or amount.
						$selUrl = $_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=transfer&action=linktransfer&lineid='.$line->rowid.'&token='.newToken();
						print '<br>';
						print $form->selectarray('docsel_'.$line->rowid, $invoiceSelArray, '', '-- '.$langs->trans("BankSyncSelectInvoice").' --', 0, 0, 'onchange="var v=this.value; if (v && v != \'-1\') { window.location.href=\''.dol_escape_js($selUrl).'&docsel=\'+v; }"', 0, 0, 0, '', 'maxwidth300', 1);
					}
					print '</td>';
				}
			}

			// Dolibarr document amount
			if (!empty($arrayfields['d.docamount']['checked'])) {
				if ($doc) {
					print '<td class="right '.($doc['amount'] >= 0 ? 'amount-payment' : 'amount-debit').'">'.price($doc['amount']).'</td>';
				} else {
					print '<td></td>';
				}
			}

			// Dolibarr document note + bank account + real source links
			if (!empty($arrayfields['d.docnote']['checked'])) {
				if ($doc) {
					print '<td class="small">';
					$docNote = banksyncTranslateLabel($doc['note']);
					if ($docNote != '') {
						print '<span class="opacity70">'.dol_escape_htmltag(dol_trunc($docNote, 90)).'</span>';
					}
					if (!empty($doc['account'])) {
						print ($docNote != '' ? '<br>' : '').'<span class="opacity70">'.img_picto('', 'bank', 'class="pictofixedwidth"').dol_escape_htmltag($doc['account']).'</span>';
					}
					if (!empty($doc['links'])) {
						foreach ($doc['links'] as $lnk) {
							$lnkUrl = (strpos($lnk['url'], 'http') === 0 || strpos($lnk['url'], '/') === 0) ? $lnk['url'] : DOL_URL_ROOT.'/'.$lnk['url'];
							print '<br><a href="'.$lnkUrl.'" target="_blank">'.dol_escape_htmltag(dol_trunc($lnk['label'], 50)).'</a>';
						}
					}
					print '</td>';
				} else {
					print '<td></td>';
				}
			}

			// Comparison badges
			if (!empty($arrayfields['d.compare']['checked'])) {
				print '<td>';
				if ($line->transfer_pair > 0) {
					print '<span class="badge badge-primary" title="'.dol_escape_htmltag($langs->trans("BankSyncTransferPair")).'">'.dol_escape_htmltag($langs->trans("BankSyncTransferPair")).'</span> ';
				}
				if ($doc) {
					$diff = abs(abs((float) $line->amount) - abs((float) $doc['amount']));
					if ($diff < 0.01) {
						print '<span class="badge badge-success" title="'.dol_escape_htmltag($langs->trans("BankSyncAmountsMatch")).'">'.dol_escape_htmltag($langs->trans("BankSyncAmountsMatch")).'</span> ';
					} else {
						print '<span class="badge badge-warning" title="'.dol_escape_htmltag($langs->trans("BankSyncAmountDiff", price($diff))).'">'.dol_escape_htmltag($langs->trans("BankSyncAmountDiff", price($diff))).'</span> ';
					}
					$days = abs(strtotime($line->date_op) - (int) $doc['date']) / 86400;
					$dayBadge = ($days <= $dateTolerance) ? 'badge-success' : 'badge-warning';
					print '<span class="badge '.$dayBadge.'">&plusmn;'.round($days).'d</span> ';
					if (banksyncHasCommonToken($line->counterparty_name, $docName)) {
						print '<span class="badge badge-success">'.dol_escape_htmltag($langs->trans("BankSyncNameSimilar")).'</span> ';
					}
					if ($line->match_score > 0) {
						print '<span class="badge badge-info">'.round($line->match_score).'%</span>';
					}
				}
				print '</td>';
			}

			// Actions
			print '<td class="right actioncolumn">';
			if ($user->rights->banksync->import->write) {
				print '<a class="butAction smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=transfer&action=confirmsuggested&lineid='.$line->rowid.'&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans("BankSyncTransferVerifyHelp")).'">'.$langs->trans("BankSyncVerifyTransfer").'</a> ';
				print '<a class="butActionDelete smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=transfer&action=ignore&lineid='.$line->rowid.'&token='.newToken().'">'.$langs->trans("BankSyncIgnore").'</a>';
			}
			print '</td></tr>';
		}
	}
	print '</table></div>';
	print '</form>';
}

if ($tab == 'invoices') {
	// All open invoices with the bank lines of this import that could pay them.
	$arrayfields = array(
		't.ref' => array('label' => 'Ref', 'checked' => 1),
		't.nom' => array('label' => 'ThirdParty', 'checked' => 1),
		't.itype' => array('label' => 'Type', 'checked' => 1),
		't.datef' => array('label' => 'Date', 'checked' => 1),
		't.total_ttc' => array('label' => 'Amount', 'checked' => 1),
		't.remaining' => array('label' => 'BankSyncRemaining', 'checked' => 1),
		't.candidates' => array('label' => 'BankSyncPossiblePayments', 'checked' => 1),
	);
	$sortableFields = array('t.ref', 't.nom', 't.itype', 't.datef', 't.total_ttc', 't.remaining', 't.id');

	$varpage = $_SERVER['PHP_SELF'];
	if (GETPOST('formfilteraction', 'alpha') == 'listafterchangingselectedfields') {
		$tabparam = array();
		$tabparam['MAIN_SELECTEDFIELDS_'.$varpage] = GETPOST('selectedfields', 'alpha');
		dol_set_user_param($db, $conf, $user, $tabparam);
	}

	$limit = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : (empty($conf->liste_limit) ? 25 : $conf->liste_limit);
	$sortfield = GETPOST('sortfield', 'aZ09comma');
	$sortorder = GETPOST('sortorder', 'aZ09comma');
	if (!in_array($sortfield, $sortableFields)) {
		$sortfield = 't.datef';
		$sortorder = 'DESC';
	}
	$page = GETPOSTISSET('pageplusone') ? (GETPOST('pageplusone', 'int') - 1) : GETPOST('page', 'int');
	if ($page < 0) {
		$page = 0;
	}
	$offset = $limit * $page;

	$searchSall = trim(GETPOST('search_sall', 'alpha'));
	$searchType = GETPOST('search_type', 'alpha');
	$searchCand = GETPOST('search_cand', 'alpha');
	$searchAmount = trim(GETPOST('search_amount', 'alpha'));
	$param = '&id='.$id.'&tab='.$tab;
	if ($searchSall != '') {
		$param .= '&search_sall='.urlencode($searchSall);
	}
	if ($searchType != '') {
		$param .= '&search_type='.urlencode($searchType);
	}
	if ($searchCand != '') {
		$param .= '&search_cand='.urlencode($searchCand);
	}
	if ($searchAmount != '') {
		$param .= '&search_amount='.urlencode($searchAmount);
	}

	// Remaining amount per invoice, computed in SQL over both invoice types.
	$remCustomer = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture as pf WHERE pf.fk_facture = f.rowid), 0))";
	$remSupplier = "(f.total_ttc - COALESCE((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf WHERE pf.fk_facturefourn = f.rowid), 0))";
	$unionSql = "SELECT f.rowid as id, f.ref, f.total_ttc, f.datef, s.nom, 'customer' as itype, ".$remCustomer." as remaining";
	$unionSql .= " FROM ".MAIN_DB_PREFIX."facture as f LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
	$unionSql .= " WHERE f.entity = ".((int) $conf->entity)." AND f.fk_statut = 1 AND f.paye = 0";
	$unionSql .= " UNION ALL";
	$unionSql .= " SELECT f.rowid as id, f.ref, f.total_ttc, f.datef, s.nom, 'supplier' as itype, ".$remSupplier." as remaining";
	$unionSql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
	$unionSql .= " WHERE f.entity = ".((int) $conf->entity)." AND f.fk_statut = 1 AND f.paye = 0";

	$whereT = "1";
	if ($searchSall != '') {
		$like = "'%".$db->escape($searchSall)."%'";
		$whereT .= " AND (t.ref LIKE ".$like." OR t.nom LIKE ".$like.")";
	}
	if ($searchType == 'customer' || $searchType == 'supplier') {
		$whereT .= " AND t.itype = '".$db->escape($searchType)."'";
	}
	if ($searchAmount != '') {
		$searchAmountSql = (float) str_replace(',', '.', preg_replace('/[^0-9,\.]/', '', $searchAmount));
		$whereT .= " AND ABS(t.remaining) >= ".($searchAmountSql - 0.005)." AND ABS(t.remaining) <= ".($searchAmountSql + 0.005);
	}
	if ($searchCand == 'with' || $searchCand == 'without') {
		$candExists = "EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as l2 WHERE l2.fk_import = ".((int) $import->rowid)." AND l2.entity = ".((int) $conf->entity)." AND l2.status <> 'ignored' AND NOT (l2.match_type = 'invoice' AND l2.match_id > 0 AND l2.match_id <> t.id) AND ABS(ABS(l2.amount) - ABS(t.remaining)) < 0.01)";
		$whereT .= ($searchCand == 'with' ? " AND " : " AND NOT ").$candExists;
	}

	$sqlCount = "SELECT COUNT(*) as nb FROM (".$unionSql.") as t WHERE ".$whereT;
	$nbtotalofrecords = 0;
	$resCount = $db->query($sqlCount);
	if ($resCount) {
		$objCount = $db->fetch_object($resCount);
		$nbtotalofrecords = $objCount ? (int) $objCount->nb : 0;
		$db->free($resCount);
	}

	$sql = "SELECT * FROM (".$unionSql.") as t WHERE ".$whereT;
	$sql .= " ORDER BY ".$sortfield.' '.$sortorder.", t.id ASC";
	$sql .= $db->plimit($limit + 1, $offset);
	$resql = $db->query($sql);
	$invoiceRows = array();
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$invoiceRows[] = $obj;
		}
		$db->free($resql);
	}
	$num = count($invoiceRows);
	// Only show $limit rows; the possible extra row was fetched to detect a next page.
	$invoiceRows = array_slice($invoiceRows, 0, $limit);

	// All non-ignored bank lines of this import, used to find candidates.
	$allLines = array();
	$sqlL = "SELECT ".$lineFields;
	$sqlL .= " FROM ".MAIN_DB_PREFIX."banksync_line as l";
	$sqlL .= " WHERE l.fk_import = ".((int) $import->rowid)." AND l.entity = ".((int) $conf->entity)." AND l.status != 'ignored'";
	$sqlL .= " ORDER BY l.date_op DESC";
	$resL = $db->query($sqlL);
	if ($resL) {
		while ($obj = $db->fetch_object($resL)) {
			$allLines[] = $obj;
		}
		$db->free($resL);
	}

	$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $varpage);
	banksyncColumnChooserAutoSubmit();
	$massactionbutton = $form->selectMassAction('', array('linkpayment' => $langs->trans("BankSyncLinkPayment")), 1);

	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="invoicesform">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="formfilteraction" value="listafterchangingselectedfields">';
	print '<input type="hidden" name="id" value="'.$id.'">';
	print '<input type="hidden" name="tab" value="invoices">';
	print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
	print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';
	print '<input type="hidden" name="page" value="'.$page.'">';

	print_barre_liste($langs->trans("BankSyncTabInvoices"), $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, $massactionbutton, $num, $nbtotalofrecords, 'bill', 0, '', '', $limit);
	banksyncLimitSelectorNav(dol_escape_js($_SERVER['PHP_SELF'].'?'.$param.'&sortfield='.urlencode($sortfield).'&sortorder='.urlencode($sortorder)), $page);

	print '<div class="div-table-responsive">';
	print '<table class="tagtable nobottomiftotal liste">';

	print '<tr class="liste_titre">';
	print '<td class="checkforselect"></td>';
	foreach (array('t.ref', 't.nom', 't.itype', 't.datef', 't.total_ttc', 't.remaining') as $fkey) {
		if (!empty($arrayfields[$fkey]['checked'])) {
			$moreattrib = in_array($fkey, array('t.total_ttc', 't.remaining')) ? 'class="right"' : '';
			print_liste_field_titre($arrayfields[$fkey]['label'], $_SERVER['PHP_SELF'], $fkey, '', $param, $moreattrib, $sortfield, $sortorder);
		}
	}
	if (!empty($arrayfields['t.candidates']['checked'])) {
		print_liste_field_titre($arrayfields['t.candidates']['label'], $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
	}
	print '<th class="liste_titre right actioncolumn">'.$selectedfields.'</th>';
	print '</tr>';

	// Filter row
	print '<tr class="liste_titre_filter">';
	print '<td class="liste_titre"></td>';
	if (!empty($arrayfields['t.ref']['checked'])) {
		print '<td class="liste_titre"><input type="text" class="flat maxwidth75" name="search_sall" value="'.dol_escape_htmltag($searchSall).'" title="'.dol_escape_htmltag($langs->trans("Search")).'"></td>';
	}
	if (!empty($arrayfields['t.nom']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['t.itype']['checked'])) {
		print '<td class="liste_titre">';
		print '<select class="flat" name="search_type">';
		print '<option value=""></option>';
		print '<option value="customer"'.($searchType == 'customer' ? ' selected' : '').'>'.$langs->trans("Customer").'</option>';
		print '<option value="supplier"'.($searchType == 'supplier' ? ' selected' : '').'>'.$langs->trans("Supplier").'</option>';
		print '</select>';
		print '</td>';
	}
	if (!empty($arrayfields['t.datef']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['t.total_ttc']['checked'])) {
		print '<td class="liste_titre right"><input type="text" class="flat maxwidth75" name="search_amount" value="'.dol_escape_htmltag($searchAmount).'" title="'.dol_escape_htmltag($langs->trans("Amount")).'"></td>';
	}
	if (!empty($arrayfields['t.remaining']['checked'])) {
		print '<td class="liste_titre"></td>';
	}
	if (!empty($arrayfields['t.candidates']['checked'])) {
		print '<td class="liste_titre">';
		print '<select class="flat" name="search_cand">';
		print '<option value=""></option>';
		print '<option value="with"'.($searchCand == 'with' ? ' selected' : '').'>'.$langs->trans("BankSyncWithPayment").'</option>';
		print '<option value="without"'.($searchCand == 'without' ? ' selected' : '').'>'.$langs->trans("BankSyncWithoutPayment").'</option>';
		print '</select>';
		print '</td>';
	}
	print '<td class="liste_titre right actioncolumn">';
	$form->showFilterButtons();
	print '</td>';
	print '</tr>';
	$form->showCheckAddButtons('checkforselect', 1);

	if (empty($invoiceRows)) {
		print '<tr class="oddeven"><td colspan="9" class="opacity70">'.$langs->trans("BankSyncNoOpenInvoices").'</td></tr>';
	} else {
		foreach ($invoiceRows as $inv) {
			// Bank lines usable for this invoice: not already matched to
			// another invoice. Candidates: same absolute amount as remaining.
			$usable = array();
			$candidates = array();
			foreach ($allLines as $l) {
				if ($l->match_type == 'invoice' && (int) $l->match_id > 0 && (int) $l->match_id != (int) $inv->id) {
					continue;
				}
				$usable[] = $l;
				if (abs(abs((float) $l->amount) - abs((float) $inv->remaining)) < 0.01) {
					$candidates[] = $l;
				}
			}

			print '<tr class="oddeven">';
			print '<td class="checkforselect"><input type="checkbox" class="flat checkforselect" name="toselect[]" value="'.$inv->id.'"></td>';
			if (!empty($arrayfields['t.ref']['checked'])) {
				$cardUrl = dol_buildpath($inv->itype == 'customer' ? '/compta/facture/card.php' : '/fourn/facture/card.php', 1).'?id='.$inv->id;
				$typeBadge = $inv->itype == 'customer' ? '<span class="badge badge-success" title="'.dol_escape_htmltag($langs->trans("Customer")).'">C</span>' : '<span class="badge badge-warning" title="'.dol_escape_htmltag($langs->trans("Supplier")).'">S</span>';
				print '<td class="nowraponall">'.$typeBadge.' <a href="'.$cardUrl.'" target="_blank">'.dol_escape_htmltag($inv->ref).'</a></td>';
			}
			if (!empty($arrayfields['t.nom']['checked'])) {
				print '<td>'.dol_escape_htmltag($inv->nom).'</td>';
			}
			if (!empty($arrayfields['t.itype']['checked'])) {
				print '<td>'.($inv->itype == 'customer' ? $langs->trans("Customer") : $langs->trans("Supplier")).'</td>';
			}
			if (!empty($arrayfields['t.datef']['checked'])) {
				print '<td class="nowraponall">'.dol_print_date($inv->datef, 'day').'</td>';
			}
			if (!empty($arrayfields['t.total_ttc']['checked'])) {
				print '<td class="right">'.price($inv->total_ttc).'</td>';
			}
			if (!empty($arrayfields['t.remaining']['checked'])) {
				print '<td class="right"><b>'.price($inv->remaining).'</b></td>';
			}
			if (!empty($arrayfields['t.candidates']['checked'])) {
				print '<td>';
				if (!empty($candidates) && $user->rights->banksync->import->write) {
					foreach ($candidates as $cand) {
						$linkUrl = $_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=invoices&action=updatepayment&lineid='.$cand->rowid.'&invoiceid='.$inv->id.'&invtype='.$inv->itype.'&accountid='.$import->fk_bank_account.'&token='.newToken();
						print '<span class="badge badge-success">'.dol_print_date($cand->date_op, 'day').'</span> <b>'.price($cand->amount).'</b> '.dol_escape_htmltag(dol_trunc($cand->counterparty_name, 30));
						print ' <a class="butAction smallpaddingimp" href="'.$linkUrl.'" title="'.dol_escape_htmltag($langs->trans("BankSyncUpdatePaymentHelp")).'">'.$langs->trans("BankSyncLinkPayment").'</a>';
						print '<br>';
					}
				} elseif ($user->rights->banksync->import->write && !empty($usable)) {
					print '<span class="opacity70">'.$langs->trans("BankSyncNoCandidates").'</span><br>';
					$selUrl = $_SERVER['PHP_SELF'].'?id='.$import->rowid.'&tab=invoices&action=updatepayment&invoiceid='.$inv->id.'&invtype='.$inv->itype.'&accountid='.$import->fk_bank_account.'&token='.newToken();
					$lineSelArray = array();
					foreach ($usable as $u) {
						$lineSelArray[$u->rowid] = dol_print_date($u->date_op, 'day').' - '.price($u->amount).' - '.dol_trunc($u->counterparty_name, 25);
					}
					print $form->selectarray('lineid_'.$inv->id, $lineSelArray, '', '-- '.$langs->trans("BankSyncSelectLine").' --', 0, 0, 'onchange="var v=this.value; if (v && v != \'-1\') { window.location.href=\''.dol_escape_js($selUrl).'&lineid=\'+v; }"', 0, 0, 0, '', 'maxwidth300', 1);
				} elseif (empty($candidates)) {
					print '<span class="opacity70">'.$langs->trans("BankSyncNoCandidates").'</span>';
				}
				print '</td>';
			}
			print '<td></td>';
			print '</tr>';
		}
	}
	print '</table></div>';
	print '</form>';
}

if ($tab == 'orphans') {
	$matcher = new BankSyncMatcher($db, $conf->entity);
	$orphans = $matcher->getOrphanPayments($import->rowid);

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Date").'</th><th class="right">'.$langs->trans("Amount").'</th><th>'.$langs->trans("Payment").'</th><th>'.$langs->trans("BankSyncOrphanReason").'</th>';
	print '</tr>';

	if (empty($orphans)) {
		print '<tr class="oddeven"><td colspan="4" class="opacity70">'.$langs->trans("BankSyncNoOrphans").'</td></tr>';
	} else {
		foreach ($orphans as $orphan) {
			print '<tr class="oddeven">';
			print '<td>'.dol_print_date($orphan['date'], 'day').'</td>';
			print '<td class="right">'.price($orphan['amount']).'</td>';
			print '<td><a href="'.dol_buildpath($orphan['url'], 1).'" target="_blank">payment '.$orphan['id'].'</a>'.($orphan['num'] != '' ? ' ('.dol_escape_htmltag($orphan['num']).')' : '').'</td>';
			print '<td class="opacity70">'.$langs->trans("BankSyncOrphanExplanation").'</td>';
			print '</tr>';
		}
	}
	print '</table></div>';
}

llxFooter();
