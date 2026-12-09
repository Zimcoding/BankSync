<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/index.php
 * \ingroup banksync
 * \brief   List of bank statement imports.
 */

require_once __DIR__.'/../../main.inc.php';

require_once __DIR__.'/lib/banksync.lib.php';

$langs->loadLangs(array('banksync@banksync', 'banks@bank'));

if (!$user->rights->banksync->import->read) {
	accessforbidden();
}

llxHeader('', $langs->trans("MenuBankSyncImports"), '', '', 0, 0, '', '', '', 'mod-banksync page-banksync-index');

print load_fiche_titre($langs->trans("MenuBankSyncImports"), '', 'banksync@banksync');

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Ref").'</th>';
print '<th>'.$langs->trans("Date").'</th>';
print '<th>'.$langs->trans("BankSyncFile").'</th>';
print '<th class="right">'.$langs->trans("BankSyncNbLines").'</th>';
print '<th class="right">'.$langs->trans("BankSyncTabVerified").'</th>';
print '<th class="right">'.$langs->trans("BankSyncTabSuggested").'</th>';
print '<th class="right">'.$langs->trans("BankSyncTabDiscrepancy").'</th>';
print '<th class="right">'.$langs->trans("BankSyncTabTransfer").'</th>';
print '<th>'.$langs->trans("Status").'</th>';
print '</tr>';

$sql = "SELECT i.rowid, i.ref, i.filename, i.nb_lines, i.nb_verified, i.nb_suggested, i.nb_discrepancy, i.nb_transfer, i.status, i.date_import";
$sql .= " FROM ".MAIN_DB_PREFIX."banksync_import as i";
$sql .= " WHERE i.entity = ".((int) $conf->entity);
$sql .= " ORDER BY i.rowid DESC";
$sql .= " LIMIT 500";

$resql = $db->query($sql);
$found = false;
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$found = true;
		print '<tr class="oddeven">';
		print '<td><a href="'.dol_buildpath('/custom/banksync/dashboard.php', 1).'?id='.$obj->rowid.'">'.dol_escape_htmltag($obj->ref).'</a></td>';
		print '<td>'.dol_print_date($db->jdate($obj->date_import), 'dayhour').'</td>';
		print '<td>'.dol_escape_htmltag($obj->filename).'</td>';
		print '<td class="right">'.$obj->nb_lines.'</td>';
		print '<td class="right">'.$obj->nb_verified.'</td>';
		print '<td class="right">'.$obj->nb_suggested.'</td>';
		print '<td class="right">'.$obj->nb_discrepancy.'</td>';
		print '<td class="right">'.$obj->nb_transfer.'</td>';
		print '<td>'.dol_escape_htmltag($obj->status).'</td>';
		print '</tr>';
	}
	$db->free($resql);
}
if (!$found) {
	print '<tr class="oddeven"><td colspan="9" class="opacity70">'.$langs->trans("BankSyncNoImports").'</td></tr>';
}
print '</table>';
print '</div>';

if ($user->rights->banksync->import->write) {
	print '<div class="tabsAction"><a class="butAction" href="'.dol_buildpath('/custom/banksync/import.php', 1).'?token='.newToken().'">'.$langs->trans("BankSyncNewImport").'</a></div>';
}

llxFooter();
