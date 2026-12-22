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

	$head[$h][0] = './admin/setup.php';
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

	$head[$h][0] = './import.php';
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
 * Progress of statements: booked, ignored, still to link and total lines, per import id.
 *
 * @param int[] $importIds Import ids
 * @return array<int,array{total:int,booked:int,ignored:int,open:int}>
 */
function banksyncProgress($importIds)
{
	global $db, $conf;
	$out = array();
	$importIds = array_filter(array_map('intval', (array) $importIds));
	if (empty($importIds)) {
		return $out;
	}
	$sql = "SELECT fk_import, COUNT(*) as total, SUM(CASE WHEN fk_bank <> 0 THEN 1 ELSE 0 END) as booked,";
	$sql .= " SUM(CASE WHEN (fk_bank IS NULL OR fk_bank = 0) AND status = 'ignored' THEN 1 ELSE 0 END) as ignored";
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line WHERE entity = ".((int) $conf->entity)." AND fk_import IN (".implode(',', $importIds).") GROUP BY fk_import";
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$out[(int) $o->fk_import] = array('total' => (int) $o->total, 'booked' => (int) $o->booked, 'ignored' => (int) $o->ignored, 'open' => (int) $o->total - (int) $o->booked - (int) $o->ignored);
	}
	return $out;
}

/**
 * "Booked 42 of 50 - To link 6 - Ignored 2" with a bar (booked green, ignored grey).
 *
 * @param array{total:int,booked:int,ignored:int,open:int}|null $p Progress
 * @return string
 */
function banksyncProgressHtml($p)
{
	global $langs;
	if (empty($p) || empty($p['total'])) {
		return '';
	}
	$wb = round(100 * $p['booked'] / $p['total']);
	$wi = round(100 * $p['ignored'] / $p['total']);
	$out = '<div class="nowraponall">'.$langs->trans("BankSyncProgress", $p['booked'], $p['total'], $p['open'], $p['ignored']);
	if ($p['open'] == 0) {
		$out .= ' <span class="badge badge-status4">'.$langs->trans("BankSyncStatementDone").'</span>';
	}
	$out .= '</div><div style="display: flex; height: 6px; width: 100%; max-width: 220px; background: #e6e6e6; border-radius: 3px; overflow: hidden; margin-top: 3px">';
	$out .= '<div style="width: '.$wb.'%; background: #55a580"></div><div style="width: '.$wi.'%; background: #aaa"></div></div>';
	return $out;
}

/**
 * Number of lines of a statement that are not booked and not ignored.
 *
 * @param int $importId Import id
 * @return int
 */
function banksyncCountUnbooked($importId)
{
	global $db, $conf;
	$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $importId)." AND entity = ".((int) $conf->entity)." AND (fk_bank IS NULL OR fk_bank = 0) AND status <> 'ignored'");
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? (int) $obj->nb : 0;
}

/**
 * Prepare dashboard page header with category tabs.
 *
 * @param  object $import Import row
 * @return array
 */
function banksyncDashboardPrepareHead($import, $nbInvoices = '')
{
	global $langs;

	$h = 0;
	$head = array();

	// Open invoices first: it is the default tab (invoices with the statement lines that can pay them)
	$tabs = array(
		'invoices' => array('BankSyncTabInvoices', $nbInvoices),
		'suggested' => array('BankSyncTabSuggested', $import->nb_suggested),
		'discrepancy' => array('BankSyncTabDiscrepancy', $import->nb_discrepancy),
		'transfer' => array('BankSyncTabTransfer', $import->nb_transfer),
		'verified' => array('BankSyncTabVerified', $import->nb_verified),
		'orphans' => array('BankSyncTabOrphans', ''),
		'unmatched' => array('BankSyncTabUnmatched', banksyncCountUnbooked($import->rowid)),
	);

	foreach ($tabs as $key => $info) {
		$head[$h][0] = ($key == 'unmatched') ? './unmatched.php?id='.$import->rowid : './dashboard.php?id='.$import->rowid.'&tab='.$key;
		$head[$h][1] = $langs->trans($info[0]).(is_numeric($info[1]) && $info[1] !== '' ? ' <span class="badge">'.$info[1].'</span>' : '');
		$head[$h][2] = $key;
		$h++;
	}

	return $head;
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
function banksyncColumnChooserAutoSubmit()
{
	print '<script nonce="'.getNonce().'">
jQuery(document).ready(function () {
	jQuery(".multiselectcheckboxselectedfields input[type=\'checkbox\']").on("change", function () {
		jQuery(this).parents("form:first").submit();
	});
});
</script>';
}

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
function banksyncLimitSelectorNav($baseUrl, $page)
{
	print '<script nonce="'.getNonce().'">
jQuery(document).ready(function () {
	jQuery(".selectlimit").off("change").on("change", function () {
		var v = parseInt(jQuery(this).val(), 10);
		if (v > 0) {
			window.location.href = "'.$baseUrl.'&limit=" + v + "&page='.((int) $page).'";
		}
	});
});
</script>';
}

/**
 * Print the confirmation popup in the style of Dolibarr's formconfirm (same dialog, classes and Yes/No buttons).
 * It opens in the page itself, so filters and scroll position stay. Used by:
 * - a.banksyncconfirm: data-title and data-text, Yes follows the link;
 * - a.banksynctransfer and select.banksynctransferchoice: details from banksyncTransferPopupData().
 *
 * @return void
 */
function banksyncPopupScript()
{
	global $langs;
	$t = array(
		'title' => $langs->transnoentities("BankSyncTransferPopupTitle"),
		'question' => $langs->transnoentities("BankSyncTransferPopupQuestion"),
		'help' => $langs->transnoentities("BankSyncTransferPopupHelp"),
		'from' => $langs->transnoentities("BankSyncFrom"),
		'to' => $langs->transnoentities("BankSyncTo"),
		'amount' => $langs->transnoentities("Amount"),
		'date' => $langs->transnoentities("Date"),
		'party' => $langs->transnoentities("BankSyncCounterparty"),
		'yes' => $langs->transnoentities("Yes"),
		'no' => $langs->transnoentities("No"),
	);
	print '<script nonce="'.getNonce().'">
jQuery(document).ready(function () {
	var t = '.json_encode($t, JSON_HEX_TAG | JSON_HEX_AMP).';
	function popup(title, rows, question, help, url, cancel) {
		var box = jQuery("<div>").attr("title", title);
		if (rows.length) {
			var table = jQuery("<div>").addClass("tagtable paddingtopbottomonly centpercent noborderspacing");
			jQuery.each(rows, function (i, row) {
				table.append(jQuery("<div>").addClass("tagtr").append(jQuery("<div>").addClass("tagtd").text(row[0]), jQuery("<div>").addClass("tagtd").append(jQuery("<strong>").text(row[1]))));
			});
			box.append(jQuery("<div>").addClass("confirmquestions").append(table));
		}
		box.append(jQuery("<div>").addClass("confirmmessage").append(jQuery("<span>").addClass("fas fa-info-circle paddingright"), document.createTextNode(question)));
		if (help) {
			box.append(jQuery("<div>").addClass("opacitymedium small margintoponly").text(help));
		}
		var ok = false;
		box.dialog({
			resizable: false, modal: true, width: Math.min(560, jQuery(window).width() - 20),
			buttons: [
				{ text: t.yes, click: function () { ok = true; jQuery(this).dialog("close"); jQuery("html,body,#id-container").addClass("cursorwait"); window.location.href = url; } },
				{ text: t.no, click: function () { jQuery(this).dialog("close"); } }
			],
			close: function () { jQuery(this).dialog("destroy").remove(); if (!ok && cancel) { cancel(); } }
		});
	}
	function transfer(el, other, url, cancel) {
		var account = el.attr("data-account"), out = el.attr("data-out") === "1";
		popup(t.title, [
			[t.from, out ? account : other], [t.to, out ? other : account], [t.amount, el.attr("data-amount")],
			[t.date, el.attr("data-date")], [t.party, el.attr("data-party")]
		], t.question, t.help, url, cancel);
	}
	jQuery(document).on("click", "a.banksyncconfirm", function (e) {
		e.preventDefault();
		popup(jQuery(this).attr("data-title"), [], jQuery(this).attr("data-text"), "", this.href, null);
	});
	jQuery(document).on("click", "a.banksynctransfer", function (e) {
		e.preventDefault();
		transfer(jQuery(this), jQuery(this).attr("data-other"), this.href, null);
	});
	jQuery(document).on("change", "select.banksynctransferchoice", function () {
		var el = jQuery(this), v = el.val();
		if (v && v !== "-1") {
			transfer(el, jQuery.trim(el.find("option:selected").text()), el.attr("data-url") + "&accountto=" + encodeURIComponent(v), function () { el.prop("selectedIndex", 0); });
		}
	});
});
</script>';
}

/**
 * Print the result of "Check file": every movement of the file and where it is in BankSync, missing ones first.
 *
 * @param array $check lines, found (BankSyncParser::locateLines), unreadable, account
 * @return void
 */
function banksyncPrintFileCheck($check)
{
	global $db, $langs;

	$missing = array();
	$present = array();
	foreach ($check['lines'] as $k => $line) {
		$o = $check['found'][$k];
		if ($o === null || (int) $o->import_id <= 0 || (int) $o->fk_bank_account != (int) $check['account']) {
			$missing[] = $k;
		} else {
			$present[] = $k;
		}
	}
	print load_fiche_titre($langs->trans("BankSyncCheckFile"), '', '');
	print '<div class="'.($missing || $check['unreadable'] ? 'warning' : 'info').'">'.$langs->trans("BankSyncCheckResult", count($check['lines']), count($present), count($missing), count($check['unreadable'])).'</div>';

	if ($check['unreadable']) {
		print '<strong>'.$langs->trans("BankSyncCheckUnreadable").'</strong>';
		foreach (array_slice($check['unreadable'], 0, 50) as $row) {
			print '<br><code class="small wordbreak">'.dol_escape_htmltag(dol_trunc($row, 400)).'</code>';
		}
		print '<br><br>';
	}

	print '<input type="text" id="bscheckfilter" class="flat minwidth300" placeholder="'.dol_escape_htmltag($langs->trans("BankSyncCheckFilter")).'">';
	print '<div class="div-table-responsive" style="max-height: 500px; overflow-y: auto"><table class="noborder centpercent" id="bschecktable">';
	print '<tr class="liste_titre"><th class="center">'.$langs->trans("Date").'</th><th class="right">'.$langs->trans("Amount").'</th><th>'.$langs->trans("BankSyncCounterparty").'</th><th>'.$langs->trans("BankSyncCommunication").'</th><th>'.$langs->trans("BankSyncCheckWhere").'</th></tr>';
	foreach (array_merge($missing, $present) as $k) {
		$line = $check['lines'][$k];
		$o = $check['found'][$k];
		if ($o === null) {
			$where = '<span class="badge badge-status8">'.$langs->trans("BankSyncCheckMissing").'</span>';
		} elseif ((int) $o->import_id <= 0) {
			$where = '<span class="badge badge-status8">'.$langs->trans("BankSyncCheckMissing").'</span> '.$langs->trans("BankSyncCheckNoStatement");
		} else {
			if ((int) $o->fk_bank != 0) {
				$state = $langs->trans("BankSyncStateBooked");
			} elseif ($o->status == 'ignored') {
				$state = $langs->trans($o->match_type == 'cancel' ? "BankSyncCancelled" : "BankSyncStateIgnored");
			} else {
				$state = $langs->trans("BankSyncStateOpen");
			}
			$where = '<a href="'.dol_buildpath('/banksync/line.php', 1).'?lineid='.((int) $o->rowid).'" target="_blank">'.$langs->trans("BankSyncStatement").' '.dol_escape_htmltag($o->statement_ref != '' ? $o->statement_ref : $o->ref).'</a> - '.$state;
			if ((int) $o->fk_bank_account != (int) $check['account']) {
				$where = '<span class="badge badge-status8">'.$langs->trans("BankSyncCheckMissing").'</span> '.$langs->trans("BankSyncCheckOtherAccount", dol_escape_htmltag((string) $o->account)).' '.$where;
			}
		}
		$search = $line['counterparty_name'].' '.$line['counterparty_account'].' '.$line['description'].' '.$line['reference'].' '.price($line['amount']).' '.price2num($line['amount']).' '.str_replace('.', ',', (string) price2num($line['amount'])).' '.dol_print_date($db->jdate($line['date_op']), 'day');
		print '<tr class="oddeven" data-search="'.dol_escape_htmltag(mb_strtolower($search, 'UTF-8')).'">';
		print '<td class="center nowraponall">'.dol_print_date($db->jdate($line['date_op']), 'day').'</td><td class="right nowraponall">'.price($line['amount']).'</td>';
		print '<td>'.dol_escape_htmltag($line['counterparty_name']).'</td><td class="small">'.dol_escape_htmltag(dol_trunc($line['description'], 100)).'</td><td>'.$where.'</td></tr>';
	}
	print '</table></div><br>';
	print '<script nonce="'.getNonce().'">
jQuery(function () {
	jQuery("#bscheckfilter").on("input", function () {
		var q = this.value.toLowerCase().trim();
		jQuery("#bschecktable tr[data-search]").each(function () { this.style.display = (q === "" || this.getAttribute("data-search").indexOf(q) >= 0) ? "" : "none"; });
	}).on("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); } });
});
</script>';
}
