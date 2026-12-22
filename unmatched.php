<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/unmatched.php
 * \ingroup banksync
 * \brief   To link: statement lines that are not booked or ignored yet.
 *          Per statement (id = import id, the "To link" tab) or across all
 *          statements (opened without id from the menu). A line can be linked
 *          to an existing Dolibarr bank entry, confirmed on its suggestion,
 *          booked as an internal transfer or ignored.
 */

require_once __DIR__.'/../../main.inc.php';

require_once __DIR__.'/class/banksyncmatcher.class.php';
require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/lib/banksync.booking.lib.php';

$langs->loadLangs(array('banksync@banksync', 'banks', 'compta', 'bills', 'suppliers'));

if (!$user->rights->banksync->import->read) {
	accessforbidden();
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
$form = new Form($db);

$action = GETPOST('action', 'aZ09');
$id = GETPOST('id', 'int');
$lineId = GETPOST('lineid', 'int');
$q = trim((string) GETPOST('bsq', 'alphanohtml'));
$canWrite = $user->rights->banksync->import->write;

$error = 0;
$errors = array();

// --- helpers ---------------------------------------------------------------

/**
 * Fetch the bank account of the import a line belongs to.
 *
 * @param DoliDB $db      Database handler
 * @param object $line    Statement line (fk_import)
 * @return int
 */
function banksyncUnmatchedAccountId($db, $line)
{
	global $conf;
	$resql = $db->query("SELECT fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $line->fk_import)." AND entity = ".((int) $conf->entity));
	$obj = $resql ? $db->fetch_object($resql) : null;
	if ($resql) {
		$db->free($resql);
	}
	return $obj ? (int) $obj->fk_bank_account : 0;
}

/**
 * Refresh the counters of every import touched by a list of lines.
 *
 * @param DoliDB $db        Database handler
 * @param int[]  $importIds Import ids
 * @return void
 */
function banksyncUnmatchedRefreshCounters($db, $importIds)
{
	foreach (array_unique(array_filter(array_map('intval', (array) $importIds))) as $importId) {
		banksyncRefreshImportCounters($db, $importId);
	}
}

// --- actions ---------------------------------------------------------------

if ($action == 'linkbank' && $canWrite) {
	$bankId = GETPOST('bankid', 'int');
	$line = banksyncFetchLine($db, $lineId);
	if (!$line || $bankId <= 0) {
		setEventMessages($langs->trans("BankSyncErrorLineNotFound"), null, 'errors');
	} else {
		$accountId = banksyncUnmatchedAccountId($db, $line);
		$res = banksyncLinkBankEntry($db, $user, $langs, $line, $bankId, $accountId);
		if (!empty($res['ok'])) {
			banksyncUnmatchedRefreshCounters($db, array($line->fk_import));
			setEventMessages($langs->trans("BankSyncEntryLinked"), null, 'mesgs');
		} else {
			setEventMessages(null, array($res['error']), 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $id).'&lineid='.((int) $lineId).'&token='.newToken());
	exit;
}

if ($action == 'confirm' && $canWrite) {
	$line = banksyncFetchLine($db, $lineId);
	if (!$line) {
		setEventMessages($langs->trans("BankSyncErrorLineNotFound"), null, 'errors');
	} else {
		$res = banksyncConfirmLine($db, $user, $langs, $line);
		if (!empty($res['ok'])) {
			banksyncUnmatchedRefreshCounters($db, array($line->fk_import));
			setEventMessages($langs->trans("BankSyncMatchConfirmed"), null, 'mesgs');
		} else {
			setEventMessages(null, array($res['error']), 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $id).($lineId ? '&lineid='.((int) $lineId) : '').'&token='.newToken());
	exit;
}

if ($action == 'ignore' && $canWrite) {
	$line = banksyncFetchLine($db, $lineId);
	if (!$line) {
		setEventMessages($langs->trans("BankSyncErrorLineNotFound"), null, 'errors');
	} else {
		$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = NULL WHERE transfer_pair = ".((int) $line->rowid)." AND entity = ".((int) $conf->entity));
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = null, match_id = 0, match_label = '', match_score = 0, transfer_pair = NULL";
		$sql .= " WHERE rowid = ".((int) $line->rowid)." AND entity = ".((int) $conf->entity);
		if ($db->query($sql)) {
			banksyncUnmatchedRefreshCounters($db, array($line->fk_import));
			setEventMessages($langs->trans("BankSyncLineIgnored"), null, 'mesgs');
		} else {
			setEventMessages(null, array($db->lasterror()), 'errors');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $id).($lineId ? '&lineid='.((int) $lineId) : '').'&token='.newToken());
	exit;
}

// Mass ignore from the checkbox column.
if ($action == 'massignore' && $canWrite) {
	$toSelect = GETPOST('toselect', 'array:int');
	$done = 0;
	$touched = array();
	foreach ((array) $toSelect as $selId) {
		$selId = (int) $selId;
		if ($selId <= 0) {
			continue;
		}
		$line = banksyncFetchLine($db, $selId);
		if (!$line) {
			continue;
		}
		$db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET transfer_pair = NULL WHERE transfer_pair = ".$selId." AND entity = ".((int) $conf->entity));
		$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = null, match_id = 0, match_label = '', match_score = 0, transfer_pair = NULL";
		$sql .= " WHERE rowid = ".$selId." AND entity = ".((int) $conf->entity)." AND (fk_bank IS NULL OR fk_bank = 0) AND status <> 'ignored'";
		if ($db->query($sql)) {
			$done++;
			$touched[] = (int) $line->fk_import;
		}
	}
	if ($done > 0) {
		banksyncUnmatchedRefreshCounters($db, $touched);
		setEventMessages($langs->trans("BankSyncUnmatchedIgnored", $done), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("BankSyncUnmatchedNoneSelected"), null, 'warnings');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.((int) $id).'&token='.newToken());
	exit;
}

// --- view ------------------------------------------------------------------

$import = null;
if ($id > 0) {
	$sql = "SELECT rowid, ref, filename, fk_bank_account, nb_lines, nb_verified, nb_suggested, nb_discrepancy, nb_transfer, nb_ignored, status";
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity);
	$resql = $db->query($sql);
	$import = $resql ? $db->fetch_object($resql) : null;
	if ($resql) {
		$db->free($resql);
	}
	if (!$import) {
		setEventMessages($langs->trans("BankSyncErrorImportNotFound"), null, 'warnings');
		header('Location: '.dol_buildpath('/banksync/index.php', 1).'?token='.newToken());
		exit;
	}
}

$accounts = array();
$sql = "SELECT rowid, ref, label, number FROM ".MAIN_DB_PREFIX."bank_account WHERE entity IN (".getEntity('bank_account', 1).") ORDER BY label";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$accounts[$obj->rowid] = $obj->label.($obj->number != '' ? ' ('.$obj->number.')' : '');
	}
	$db->free($resql);
}

$title = $import ? $langs->trans("BankSyncUnmatchedThis") : $langs->trans("BankSyncUnmatchedAll");
$help = $import ? $langs->trans("BankSyncUnmatchedHelpThis", $import->ref != '' ? $import->ref : $import->filename) : $langs->trans("BankSyncUnmatchedHelp");

llxHeader('', $title.' - '.$langs->trans("BankSyncTabUnmatched"));

if ($lineId > 0) {
	// --- Line detail: bank file data vs Dolibarr, link to existing entries ---
	$line = banksyncFetchLine($db, $lineId);
	if (!$line) {
		print load_fiche_titre($langs->trans("BankSyncErrorLineNotFound"), '', '');
		llxFooter();
		exit;
	}
	if (!$import) {
		// Opened without the import id (e.g. from a link in a conflict message).
		$id = (int) $line->fk_import;
		$resql = $db->query("SELECT rowid, ref, filename, fk_bank_account FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity));
		$import = $resql ? $db->fetch_object($resql) : null;
		if ($resql) {
			$db->free($resql);
		}
	}
	$accountId = $import ? (int) $import->fk_bank_account : banksyncUnmatchedAccountId($db, $line);

	$backUrl = $_SERVER['PHP_SELF'].'?id='.((int) $id).'&token='.newToken();
	print load_fiche_titre($langs->trans("BankSyncLineDetail"), '<a class="butAction smallpaddingimp" href="'.$backUrl.'">'.$langs->trans("Back").'</a>', '');

	$head = array();
	$h = 0;
	if ($import) {
		$head[$h][0] = $_SERVER['PHP_SELF'].'?id='.((int) $id).'&token='.newToken();
		$head[$h][1] = $langs->trans("BankSyncTabUnmatched");
		$head[$h][2] = 'unmatched';
		$h++;
	}
	print dol_get_fiche_head($head, 'unmatched', $langs->trans("BankSyncLineDetail"), -1, 'bank');

	print '<table class="border centpercent tableforfield">';
	print '<tr><td class="titlefield">'.$langs->trans("Date").'</td><td>'.dol_print_date($db->jdate($line->date_op), 'day').'</td></tr>';
	$amountClass = $line->amount >= 0 ? 'amount-payment' : 'amount-debit';
	print '<tr><td>'.$langs->trans("Amount").'</td><td class="'.$amountClass.'">'.price($line->amount).'</td></tr>';
	print '<tr><td>'.$langs->trans("ThirdParty").'</td><td>'.dol_escape_htmltag($line->counterparty_name).'</td></tr>';
	print '<tr><td>'.$langs->trans("BankAccount").'</td><td>'.dol_escape_htmltag($line->counterparty_account).'</td></tr>';
	print '<tr><td>'.$langs->trans("Description").'</td><td>'.dol_escape_htmltag($line->description).'</td></tr>';
	if ($line->reference != '') {
		print '<tr><td>'.$langs->trans("Ref").'</td><td>'.dol_escape_htmltag($line->reference).'</td></tr>';
	}
	print '<tr><td>'.$langs->trans("Status").'</td><td>';
	if ((int) $line->fk_bank > 0) {
		print '<span class="badge badge-status4">'.$langs->trans("BankSyncCheckOk").'</span>';
	} elseif ($line->match_type != '') {
		print dol_escape_htmltag(banksyncTranslateLabel($line->match_label != '' ? $line->match_label : $line->match_type.' '.$line->match_id));
	} else {
		print '<span class="opacity70">'.$langs->trans("BankSyncNotBooked").'</span>';
	}
	print '</td></tr>';
	print '</table>';

	print '<div class="tabsAction">';
	if ($canWrite && (int) $line->fk_bank == 0) {
		if ($line->match_type != '') {
			print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'&lineid='.((int) $line->rowid).'&action=confirm&token='.newToken().'">'.$langs->trans("BankSyncConfirmOnly").'</a> ';
		}
		print '<a class="butActionDelete" href="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'&lineid='.((int) $line->rowid).'&action=ignore&token='.newToken().'">'.$langs->trans("BankSyncIgnore").'</a> ';
		print banksyncTransferChoice($line, $accounts, 'unmatched');
	}
	print '</div>';

	// Existing bank entries with the same amount + payment search, each with a Link button.
	banksyncPrintBankCandidates($line, $accountId, true);

	// Popup JS for the transfer choice select above.
	banksyncPopupScript();

	print dol_get_fiche_end();
	llxFooter();
	exit;
}

print load_fiche_titre($title, '', 'bank');
print '<span class="opacitymedium">'.$help.'</span><br><br>';

if ($import) {
	$head = banksyncDashboardPrepareHead($import);
	print dol_get_fiche_head($head, 'unmatched', $langs->trans("BankSyncStatement").' '.($import->ref != '' ? $import->ref : $import->filename), -1, 'bank');
}

// Collect the unbooked lines (per statement or across all statements).
$lines = array();
$sql = "SELECT l.rowid, l.fk_import, l.date_op, l.amount, l.description, l.reference, l.counterparty_name, l.counterparty_account, l.status, l.match_type, l.match_id, l.match_label, l.match_score, l.transfer_pair";
$sql .= ", i.ref as import_ref, i.filename as import_file";
$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l";
$sql .= " JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import";
$sql .= " WHERE l.entity = ".((int) $conf->entity)." AND (l.fk_bank IS NULL OR l.fk_bank = 0) AND l.status <> 'ignored'";
if ($import) {
	$sql .= " AND l.fk_import = ".((int) $import->rowid);
}
if ($q !== '') {
	$qLike = $db->escapeforlike($db->escape($q));
	$sql .= " AND (l.counterparty_name LIKE '%".$qLike."%' OR l.counterparty_account LIKE '%".$qLike."%' OR l.description LIKE '%".$qLike."%' OR l.reference LIKE '%".$qLike."%' OR i.ref LIKE '%".$qLike."%' OR i.filename LIKE '%".$qLike."%'";
	if (is_numeric($q)) {
		$sql .= " OR l.amount = ".price2num($q);
	}
	$sql .= ")";
}
$sql .= " ORDER BY l.date_op DESC, l.rowid DESC";
$sql .= $db->plimit(500, 0);
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$lines[] = $obj;
	}
	$db->free($resql);
}

if (empty($lines)) {
	print '<div class="opacitymedium">'.$langs->trans("BankSyncNoUnmatched").'</div>';
	if ($import) {
		print dol_get_fiche_end();
	}
	llxFooter();
	exit;
}

// Mass ignore form with a checkbox column.
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="unmatchedlist">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="massignore">';
print '<input type="hidden" name="id" value="'.((int) $id).'">';
print '<input type="hidden" name="page_y" value="">';

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre">';
print '<th class="liste_titre center">'.$form->showCheckAddButtons('checkforselect').'</th>';
print '<th class="liste_titre center">'.$langs->trans("Date").'</th>';
print '<th class="liste_titre right">'.$langs->trans("Amount").'</th>';
print '<th class="liste_titre">'.$langs->trans("ThirdParty").'</th>';
print '<th class="liste_titre">'.$langs->trans("Description").'</th>';
if (!$import) {
	print '<th class="liste_titre">'.$langs->trans("BankSyncStatement").'</th>';
}
print '<th class="liste_titre">'.$langs->trans("BankSyncSuggestion").'</th>';
print '<th class="liste_titre right">'.$langs->trans("Action").'</th>';
print '</tr>';

foreach ($lines as $line) {
	$amountClass = $line->amount >= 0 ? 'amount-payment' : 'amount-debit';
	print '<tr class="oddeven">';
	print '<td class="center"><input type="checkbox" class="flat checkforselect" name="toselect[]" value="'.$line->rowid.'"></td>';
	print '<td class="center nowraponall"><a href="'.$_SERVER['PHP_SELF'].'?id='.((int) $line->fk_import).'&lineid='.((int) $line->rowid).'&token='.newToken().'">'.dol_print_date($db->jdate($line->date_op), 'day').'</a></td>';
	print '<td class="right nowraponall '.$amountClass.'">'.price($line->amount).'</td>';
	print '<td>'.dol_escape_htmltag(dol_trunc($line->counterparty_name, 30));
	if ($line->counterparty_account != '') {
		print '<br><span class="opacity70 small">'.dol_escape_htmltag($line->counterparty_account).'</span>';
	}
	print '</td>';
	print '<td>'.dol_escape_htmltag(dol_trunc($line->description, 60));
	if ($line->reference != '') {
		print '<br><span class="opacity70 small">'.dol_escape_htmltag($line->reference).'</span>';
	}
	print '</td>';
	if (!$import) {
		print '<td><a href="'.dol_buildpath('/banksync/dashboard.php', 1).'?id='.((int) $line->fk_import).'&tab=suggested&token='.newToken().'">'.dol_escape_htmltag($line->import_ref != '' ? $line->import_ref : $line->import_file).'</a></td>';
	}
	print '<td>';
	if ($line->transfer_pair > 0) {
		print '<span class="badge badge-primary">'.$langs->trans("BankSyncTransferPair").'</span>';
	} elseif ($line->match_type != '') {
		print dol_escape_htmltag(banksyncTranslateLabel($line->match_label != '' ? $line->match_label : $line->match_type.' '.$line->match_id));
		if ((int) $line->match_score > 0) {
			print ' <span class="badge badge-info">'.round((float) $line->match_score).'%</span>';
		}
	} else {
		print '<span class="opacity70">'.$langs->trans("BankSyncStateOpen").'</span>';
	}
	print '</td>';
	print '<td class="right nowraponall">';
	if ($canWrite) {
		if ($line->match_type != '') {
			print '<a class="butAction smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.((int) $line->fk_import).'&lineid='.((int) $line->rowid).'&action=confirm&token='.newToken().'">'.$langs->trans("BankSyncConfirmOnly").'</a> ';
		}
		print '<a class="butActionDelete smallpaddingimp" href="'.$_SERVER['PHP_SELF'].'?id='.((int) $line->fk_import).'&lineid='.((int) $line->rowid).'&action=ignore&token='.newToken().'">'.$langs->trans("BankSyncIgnore").'</a>';
	}
	print '</td></tr>';
}
print '</table></div>';

if ($canWrite) {
	print '<div class="tabsAction"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("BankSyncIgnore")).'" name="massignorebutton"></div>';
}
print '</form>';

print '<script nonce="'.getNonce().'">
jQuery(document).ready(function () {
	jQuery("#checkforselectall, .checkforselectall").on("click", function () {
		jQuery("#unmatchedlist .checkforselect").prop("checked", jQuery(this).prop("checked"));
	});
	jQuery("#unmatchedlist .checkforselect").on("change", function () {
		jQuery("#unmatchedlist input[type=submit][name=massignorebutton]").prop("disabled", jQuery("#unmatchedlist .checkforselect:checked").length == 0);
	});
});
</script>';

if ($import) {
	print dol_get_fiche_end();
}

llxFooter();
