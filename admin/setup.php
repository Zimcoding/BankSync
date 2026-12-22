<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/admin/setup.php
 * \ingroup banksync
 * \brief   BankSync configuration: Transfer Library keywords, tolerances, default account.
 */

// Load Dolibarr environment (works in htdocs/custom/banksync and in htdocs/banksync)
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
if (!$res && file_exists(__DIR__."/../../main.inc.php")) {
	$res = @include __DIR__."/../../main.inc.php";
}
if (!$res && file_exists(__DIR__."/../../../main.inc.php")) {
	$res = @include __DIR__."/../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/../lib/banksync.lib.php';
require_once __DIR__.'/../lib/banksync.booking.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

$langs->loadLangs(array('banksync@banksync', 'banks', 'admin'));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'alpha');

$form = new Form($db);

if ($action == 'save' && $user->admin) {
	$keywords = GETPOST('BANKSYNC_TRANSFER_KEYWORDS', 'alpha');
	$tolerance = GETPOST('BANKSYNC_DATE_TOLERANCE', 'int');
	$payTolerance = price2num(GETPOST('BANKSYNC_PAY_TOLERANCE', 'alphanohtml'));
	dolibarr_set_const($db, 'BANKSYNC_PAY_TOLERANCE', ($payTolerance !== '' && (float) $payTolerance >= 0 ? (string) $payTolerance : '0.05'), 'chaine', 0, '', $conf->entity);
	$defaultAccount = GETPOST('BANKSYNC_DEFAULT_ACCOUNT', 'int');
	$paymentMode = strtoupper(trim(GETPOST('BANKSYNC_PAYMENT_MODE', 'alpha')));
	$codaSenders = strtolower(trim(GETPOST('BANKSYNC_CODA_SENDERS', 'alphanohtml')));
	dolibarr_set_const($db, 'BANKSYNC_CODA_SENDERS', $codaSenders, 'chaine', 0, '', $conf->entity);

	dolibarr_set_const($db, 'BANKSYNC_TRANSFER_KEYWORDS', $keywords, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'BANKSYNC_DATE_TOLERANCE', ($tolerance > 0 ? $tolerance : 3), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'BANKSYNC_DEFAULT_ACCOUNT', $defaultAccount, 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'BANKSYNC_PAYMENT_MODE', ($paymentMode != '' ? $paymentMode : 'VIR'), 'chaine', 0, '', $conf->entity);

	setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF'].'?token='.newToken());
	exit;
}

llxHeader('', $langs->trans("BankSyncSetupTitle"), '', '', 0, 0, '', '', '', 'mod-banksync page-banksync-setup');

$linkback = '<a href="'.(DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("BankSyncSetupTitle"), $linkback, 'banksync@banksync');

print dol_get_fiche_head(banksyncAdminPrepareHead(), 'settings', '', -1, 'banksync@banksync');

$accounts = array();
$sql = "SELECT rowid, ref, label FROM ".MAIN_DB_PREFIX."bank_account";
$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") ORDER BY label";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$accounts[$obj->rowid] = $obj->label.' ('.$obj->ref.')';
	}
	$db->free($resql);
}

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th class="titlefield">'.$langs->trans("Parameter").'</th><th>'.$langs->trans("Value").'</th></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("BankSyncTransferKeywords").'</td><td>';
print '<input type="text" class="flat minwidth500" name="BANKSYNC_TRANSFER_KEYWORDS" value="'.dol_escape_htmltag(getDolGlobalString('BANKSYNC_TRANSFER_KEYWORDS') !== '' ? getDolGlobalString('BANKSYNC_TRANSFER_KEYWORDS') : 'Wero, SumUp, Storting').'">';
print '<br><span class="opacity70">'.$langs->trans("BankSyncTransferKeywordsHelp").'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("BankSyncDateTolerance").'</td><td>';
print '<input type="number" class="flat maxwidth75" name="BANKSYNC_DATE_TOLERANCE" value="'.(getDolGlobalInt('BANKSYNC_DATE_TOLERANCE') ? getDolGlobalInt('BANKSYNC_DATE_TOLERANCE') : 3).'" min="0" max="30"> ';
print '<span class="opacity70">'.$langs->trans("BankSyncDateToleranceHelp").'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("BankSyncPayTolerance").'</td><td>';
print '<input type="text" class="flat maxwidth75 right" name="BANKSYNC_PAY_TOLERANCE" value="'.dol_escape_htmltag(price(banksyncPayTolerance())).'"> '.$langs->getCurrencySymbol($conf->currency).' ';
print '<span class="opacity70">'.$langs->trans("BankSyncPayToleranceHelp").'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("BankSyncDefaultAccount").'</td><td>';
print $form->selectarray('BANKSYNC_DEFAULT_ACCOUNT', $accounts, getDolGlobalString('BANKSYNC_DEFAULT_ACCOUNT'), 1, 0, 0, '', 0, 0, 0, '', 'minwidth300');
print '</td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("BankSyncPaymentMode").'</td><td>';
print '<input type="text" class="flat maxwidth100" name="BANKSYNC_PAYMENT_MODE" value="'.dol_escape_htmltag(getDolGlobalString('BANKSYNC_PAYMENT_MODE') !== '' ? getDolGlobalString('BANKSYNC_PAYMENT_MODE') : 'VIR').'"> ';
print '<span class="opacity70">'.$langs->trans("BankSyncPaymentModeHelp").'</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>'.$form->textwithpicto($langs->trans("BankSyncCodaSenders"), $langs->trans("BankSyncCodaSendersHelp")).'</td><td>';
print '<input type="text" class="flat minwidth500" name="BANKSYNC_CODA_SENDERS" value="'.dol_escape_htmltag(getDolGlobalString('BANKSYNC_CODA_SENDERS')).'" placeholder="coda@bank.example, @accountant.example">';
print '</td></tr>';

print '</table>';

print $form->buttonsSaveCancel("Save", '');
print '</form>';

print dol_get_fiche_end();

llxFooter();
