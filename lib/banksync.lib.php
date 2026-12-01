<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/lib/banksync.lib.php
 * \ingroup banksync
 * \brief   Library of helper functions for BankSync module pages.
 */

/**
 * Prepare admin pages header.
 *
 * @return array
 */
function banksyncAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("banksync@banksync");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath('/custom/banksync/admin/setup.php', 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	return $head;
}

/**
 * Prepare import page header.
 *
 * @param  object $import Import object (row from llx_banksync_import)
 * @return array
 */
function banksyncImportPrepareHead($import)
{
	global $langs;

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath('/custom/banksync/import.php', 1);
	$head[$h][1] = $langs->trans("BankSyncUpload");
	$head[$h][2] = 'upload';
	$h++;

	$head[$h][0] = $_SERVER['PHP_SELF'].'?id='.$import->rowid.'&step=2';
	$head[$h][1] = $langs->trans("BankSyncColumnMapping");
	$head[$h][2] = 'mapping';
	$h++;

	return $head;
}

/**
 * Prepare dashboard page header with category tabs.
 *
 * @param  object $import Import row
 * @return array
 */
function banksyncDashboardPrepareHead($import)
{
	global $langs;

	$h = 0;
	$head = array();

	$tabs = array(
		'verified' => array('BankSyncTabVerified', $import->nb_verified),
		'suggested' => array('BankSyncTabSuggested', $import->nb_suggested),
		'discrepancy' => array('BankSyncTabDiscrepancy', $import->nb_discrepancy),
		'transfer' => array('BankSyncTabTransfer', $import->nb_transfer),
		'orphans' => array('BankSyncTabOrphans', ''),
	);

	foreach ($tabs as $key => $info) {
		$head[$h][0] = dol_buildpath('/custom/banksync/dashboard.php', 1).'?id='.$import->rowid.'&tab='.$key;
		$head[$h][1] = $langs->trans($info[0]).(is_numeric($info[1]) && $info[1] !== '' ? ' <span class="badge">'.$info[1].'</span>' : '');
		$head[$h][2] = $key;
		$h++;
	}

	return $head;
}
