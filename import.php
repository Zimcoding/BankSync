<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/import.php
 * \ingroup banksync
 * \brief   Import wizard: upload a bank CSV/TSV, map the columns, analyze.
 */

// Load Dolibarr environment (works in htdocs/custom/banksync and in htdocs/banksync)
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
if (!$res && file_exists(__DIR__."/../main.inc.php")) {
	$res = @include __DIR__."/../main.inc.php";
}
if (!$res && file_exists(__DIR__."/../../main.inc.php")) {
	$res = @include __DIR__."/../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

require_once __DIR__.'/class/banksyncparser.class.php';
require_once __DIR__.'/class/banksyncmatcher.class.php';
require_once __DIR__.'/class/banksynccoda.class.php';
require_once __DIR__.'/lib/banksync.lib.php';
require_once __DIR__.'/lib/banksync.booking.lib.php';
require_once __DIR__.'/lib/banksync.compare.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

$langs->loadLangs(array('banksync@banksync', 'banks', 'compta'));

if (!$user->hasRight('banksync', 'import', 'write')) {
	accessforbidden();
}

$action = GETPOST('action', 'alpha');
$step = GETPOST('step', 'int');

$form = new Form($db);

$error = 0;
$errors = array();
$check = null;	// result of "Check file"

$tempDir = DOL_DATA_ROOT.'/banksync/temp';
if (!empty($conf->entity) && $conf->entity > 1) {
	$tempDir = DOL_DATA_ROOT.'/'.$conf->entity.'/banksync/temp';
}

$accounts = array();
$sql = "SELECT rowid, ref, label, clos FROM ".MAIN_DB_PREFIX."bank_account";
$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") AND clos = 0";
$sql .= " ORDER BY label";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$accounts[$obj->rowid] = $obj->label.' ('.$obj->ref.')';
	}
	$db->free($resql);
}

$defaultAccount = getDolGlobalString('BANKSYNC_DEFAULT_ACCOUNT');

/*
 * Actions
 */

if ($action == 'upload') {
	$token = GETPOST('token', 'alpha');
	if (empty($_FILES) || !isset($_FILES['statementfile']) || $_FILES['statementfile']['error'] > 0) {
		$error++;
		$errors[] = $langs->trans("BankSyncErrorNoFile");
	} else {
		$name = $_FILES['statementfile']['name'];
		if (!preg_match('/\.(csv|tsv|txt|cod|coda|zip)$/i', $name)) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorBadExtension");
		}
	}

	if (!$error) {
		dol_mkdir($tempDir);
		if (!is_dir($tempDir) || !is_writable($tempDir)) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorTempDirFailed", $tempDir);
		} else {
			$tempFile = $tempDir.'/'.dol_print_date(dol_now(), 'dayhourlog').'_'.dol_basename($name);
			$content = (string) file_get_contents($_FILES['statementfile']['tmp_name']);
			if (BankSyncCoda::isCoda($content)) {
				// CODA: no column mapping, the account comes from the IBAN in the file, the analysis runs right away
				$coda = new BankSyncCoda($db);
				$res = $coda->import($user, $content, $name);
				setEventMessages(null, $coda->messages, 'mesgs');
				setEventMessages(null, $coda->errors, 'errors');
				if (count($coda->imports) == 1) {
					header('Location: ./dashboard.php?id='.$coda->imports[0]);
				} else {
					header('Location: ./index.php');
				}
				exit;
			}
			if (move_uploaded_file($_FILES['statementfile']['tmp_name'], $tempFile)) {
				$db->begin();

				$ref = 'BSI'.dol_print_date(dol_now(), 'ymd').'-'.substr(sha1(uniqid('', true)), 0, 4);

				$sql = "INSERT INTO ".MAIN_DB_PREFIX."banksync_import";
				$sql .= " (ref, entity, filename, status, fk_user_creat, datec)";
				$sql .= " VALUES ('".$db->escape($ref)."', ".((int) $conf->entity).", '".$db->escape($name)."', 'mapping', ".((int) $user->id).", '".$db->idate(dol_now())."')";

				$resql = $db->query($sql);
				if ($resql) {
					$importId = $db->last_insert_id(MAIN_DB_PREFIX.'banksync_import');

					$metaFile = $tempDir.'/'.$importId.'.meta';
					if (file_put_contents($metaFile, $tempFile) === false) {
						$db->rollback();
						$error++;
						$errors[] = $langs->trans("BankSyncErrorTempDirFailed", $tempDir);
					} else {
						$db->commit();
						header('Location: '.$_SERVER['PHP_SELF'].'?id='.$importId.'&step=2&token='.newToken());
						exit;
					}
				} else {
					$db->rollback();
					$error++;
					$errors[] = $db->lasterror();
				}
			} else {
				$error++;
				$errors[] = $langs->trans("BankSyncErrorUploadFailed");
			}
		}
	}
	$action = '';
}

if ($action == 'analyze') {
	$importId = GETPOST('id', 'int');
	$fkAccount = GETPOSTINT('accountid');
	$statementRef = dol_trunc(trim(GETPOST('statement_ref', 'alphanohtml')), 50, 'right', 'UTF-8', 1);
	if ($fkAccount <= 0) {
		$error++;
		$errors[] = $langs->trans("BankSyncErrorNoAccountSelected");
	}
	$mapping = array();
	foreach (BankSyncParser::MAP_FIELDS as $field) {
		$col = GETPOST('map_'.$field, 'int');
		if ($col > 0) {
			$mapping[$field] = $col - 1;
		}
	}

	$parser = new BankSyncParser($db, $conf->entity);

	if ($error) {
		// Account missing: show the mapping step again
	} elseif (!isset($mapping['date']) || !isset($mapping['amount'])) {
		$error++;
		$errors[] = $langs->trans("BankSyncErrorMappingRequired");
	} else {
		$metaFile = $tempDir.'/'.$importId.'.meta';
		if (!file_exists($metaFile)) {
			$error++;
			$errors[] = $langs->trans("BankSyncErrorTempFileGone");
		} else {
			$content = file_get_contents(trim(file_get_contents($metaFile)));
			$lines = $parser->parseFile($content, $mapping);
			if (empty($lines)) {
				$error++;
				$errors[] = $langs->trans("BankSyncErrorNoLines");
				$errors[] = $langs->trans("BankSyncErrorNoLinesDetail", implode(' | ', array_slice($parser->headers, 0, 8)));
			} elseif (GETPOST('checkfile', 'alpha')) {
				// Only look where every movement of the file is, nothing is stored
				$check = array('lines' => $lines, 'found' => $parser->locateLines($lines, $fkAccount), 'unreadable' => $parser->unreadable, 'account' => $fkAccount);
			} else {
				$db->begin();

				$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_import SET";
				if ($statementRef === '') {
					// Default statement number: year and month of the last line (e.g. 202612)
					$lastDate = '';
					foreach ($lines as $l) {
						$lastDate = max($lastDate, (string) $l['date_op']);
					}
					$statementRef = ($lastDate !== '' ? substr(str_replace('-', '', $lastDate), 0, 6) : '');
				}
				$sql .= " fk_bank_account = ".((int) $fkAccount).",";
				$sql .= " statement_ref = ".($statementRef !== '' ? "'".$db->escape($statementRef)."'" : "NULL").",";
				$sql .= " mapping = '".$db->escape(json_encode($mapping))."',";
				$sql .= " status = 'imported',";
				$sql .= " date_import = '".$db->idate(dol_now())."'";
				$sql .= " WHERE rowid = ".((int) $importId)." AND entity = ".((int) $conf->entity);

				if (!$db->query($sql)) {
					$error++;
					$errors[] = $db->lasterror();
				}

				if (!$error) {
					$stored = $parser->storeLines($importId, $lines, $fkAccount);

					$matcher = new BankSyncMatcher($db, $conf->entity);
					$matcher->run($importId);

					$db->commit();

					// One statement per month. After the analysis, so a match over a month boundary is made only once.
					$openId = (int) $importId;
					$splitMonths = 0;
					if (GETPOSTINT('splitmonths') && $stored['inserted'] > 0) {
						$split = banksyncSplitByMonth($db, $langs, $importId);
						if ($split['ok']) {
							$openId = $split['id'];
							$splitMonths = $split['months'];
							if ($splitMonths > 1) {
								setEventMessages($langs->trans("BankSyncSplitDone", $split['months']), null, 'mesgs');
							}
						} else {
							setEventMessages($split['error'], null, 'warnings');
						}
					}

					// The statement is now in the database: do not keep the uploaded bank file (personal data).
					$tempFile = trim(file_get_contents($metaFile));
					if (strpos(realpath(dirname($tempFile)) ?: '', realpath($tempDir) ?: '-') === 0) {
						dol_delete_file($tempFile, 0, 0, 0, null, false, 0);
					}
					dol_delete_file($metaFile, 0, 0, 0, null, false, 0);

					setEventMessages($langs->trans("BankSyncImportDone", $stored['inserted'], $stored['duplicates']), null, 'mesgs');
					if ($stored['repaired'] > 0) {
						setEventMessages($langs->trans("BankSyncImportRepaired", $stored['repaired']), null, 'mesgs');
					}
					if ($stored['replaced'] > 0) {
						setEventMessages($langs->trans("BankSyncImportReplaced", $stored['replaced']), null, 'warnings');
					}
					if ($stored['skipped'] > 0) {
						setEventMessages($langs->trans("BankSyncImportNotStored", $stored['skipped'], dol_escape_htmltag($stored['error'])), null, 'errors');
					}
					if (!empty($parser->unreadable)) {
						$examples = array();
						foreach (array_slice($parser->unreadable, 0, 3) as $row) {
							$examples[] = dol_escape_htmltag(dol_trunc($row, 120));
						}
						setEventMessages($langs->trans("BankSyncImportUnreadable", count($parser->unreadable)).'<br>'.implode('<br>', $examples), null, 'warnings');
					}
					$stats = $matcher->stats;
					if ($stored['inserted'] > 0) {
						setEventMessages($langs->trans("BankSyncImportSummary", $stats['verified'], $stats['suggested'], $stats['discrepancy'], $stats['transfer']), null, 'mesgs');
					}
					if ($stored['inserted'] == 0) {
						// Everything was already there: do not leave an empty statement behind
						$db->query("DELETE FROM ".MAIN_DB_PREFIX."banksync_import WHERE rowid = ".((int) $importId)." AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."banksync_line as l WHERE l.fk_import = ".((int) $importId).")");
						header('Location: ./index.php');
						exit;
					}
					header('Location: '.($splitMonths > 1 ? './compare.php?accountid='.$fkAccount : './dashboard.php?id='.$openId));
					exit;
				} else {
					$db->rollback();
				}
			}
		}
	}
	$step = 2;
}

/*
 * View
 */

if (!empty($errors)) {
	setEventMessages(null, $errors, 'errors');
}

llxHeader('', $langs->trans("BankSyncImportTitle"), '', '', 0, 0, '', '', '', 'mod-banksync page-banksync-import');

if ($step == 2) {
	$importId = GETPOST('id', 'int');
	$sql = "SELECT rowid, ref, filename FROM ".MAIN_DB_PREFIX."banksync_import";
	$sql .= " WHERE rowid = ".((int) $importId)." AND entity = ".((int) $conf->entity);
	$resql = $db->query($sql);

	if ($resql && ($import = $db->fetch_object($resql))) {
		$metaFile = $tempDir.'/'.$import->rowid.'.meta';
		$content = file_exists($metaFile) ? file_get_contents(trim(file_get_contents($metaFile))) : '';

		$parser = new BankSyncParser($db, $conf->entity);
		$content = $parser->toUtf8($content);
		$analysis = $parser->analyze($content);
		$headers = $analysis['headers'];
		$mapped = $analysis['mapping'];
		if ($check !== null) {
			banksyncPrintFileCheck($check);
			$mapped = $mapping;	// keep the choices of the form
			$defaultAccount = $check['account'];
		}

		$preview = array();
		if ($content !== '') {
			$allLines = preg_split("/\r\n|\n|\r/", $content);
			$count = 0;
			foreach ($allLines as $l) {
				if (trim($l) === '') {
					continue;
				}
				$preview[] = str_getcsv($l, $parser->delimiter);
				if (++$count >= 5) {
					break;
				}
			}
		}

		print load_fiche_titre($langs->trans("BankSyncStep2Title", $import->ref), '', 'banksync@banksync');

		print dol_get_fiche_head(banksyncImportPrepareHead($import), 'mapping', '', -1);

		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="analyze">';
		print '<input type="hidden" name="id" value="'.$import->rowid.'">';

		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><th colspan="'.max(2, count($headers) + 1).'">'.$langs->trans("BankSyncPreview", $import->filename).'</th></tr>';
		foreach ($preview as $row) {
			print '<tr class="oddeven"><td class="opacity70">'.dol_escape_htmltag(implode(' | ', array_slice($row, 0, 8))).'</td></tr>';
		}
		print '</table><br>';

		print '<table class="border centpercent">';
		print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans("BankSyncBankAccount").'</td><td>';
		print $form->selectarray('accountid', $accounts, $defaultAccount, 1, 0, 0, '', 0, 0, 0, '', 'minwidth200');
		print '</td></tr>';

		$labels = array(
			'date' => $langs->trans("BankSyncFieldDate"),
			'value_date' => $langs->trans("BankSyncFieldValueDate"),
			'amount' => $langs->trans("BankSyncFieldAmount"),
			'description' => $langs->trans("BankSyncFieldDescription"),
			'reference' => $langs->trans("BankSyncFieldReference"),
			'counterparty_name' => $langs->trans("BankSyncFieldCounterpartyName"),
			'counterparty_account' => $langs->trans("BankSyncFieldCounterpartyAccount"),
			'movement_type' => $langs->trans("BankSyncFieldMovementType"),
			'balance' => $langs->trans("BankSyncFieldBalance"),
		);

		$splitChecked = ($action != 'analyze' || GETPOSTINT('splitmonths'));
		print '<tr><td>'.$form->textwithpicto($langs->trans("BankSyncSplitMonths"), $langs->trans("BankSyncSplitMonthsHelp")).'</td><td>';
		print '<label><input type="checkbox" name="splitmonths" value="1"'.($splitChecked ? ' checked' : '').' onchange="jQuery(\'#banksyncstatementref\').toggle(!this.checked)"> '.$langs->trans("BankSyncSplitMonthsLabel").'</label>';
		print '</td></tr>';
		print '<tr id="banksyncstatementref"'.($splitChecked ? ' style="display: none"' : '').'><td>'.$form->textwithpicto($langs->trans("BankSyncStatementRef"), $langs->trans("BankSyncStatementRefHelp")).'</td><td>';
		print '<input type="text" class="flat maxwidth150" name="statement_ref" value="'.dol_escape_htmltag(GETPOST('statement_ref', 'alphanohtml')).'" placeholder="'.dol_escape_htmltag(dol_print_date(dol_now(), '%Y%m')).'">';
		print '</td></tr>';

		print '<tr><td colspan="2"><b>'.$langs->trans("BankSyncColumnMapping").'</b></td></tr>';
		foreach ($labels as $field => $label) {
			$selected = isset($mapped[$field]) ? $mapped[$field] + 1 : 0;
			print '<tr><td>'.$label.($field == 'date' || $field == 'amount' ? ' *' : '').'</td><td>';
			$options = array(0 => $langs->trans("BankSyncNotUsed"));
			foreach ($headers as $idx => $h) {
				$options[$idx + 1] = ($idx + 1).'. '.($h !== '' ? $h : '?');
			}
			print $form->selectarray('map_'.$field, $options, $selected, 0, 0, 0, '', 0, 0, 0, '', 'minwidth300');
			print '</td></tr>';
		}
		print '</table>';

		print '<div class="center paddingtop"><input type="submit" class="button" name="checkfile" value="'.dol_escape_htmltag($langs->trans("BankSyncCheckFile")).'"> <span class="opacitymedium small">'.$langs->trans("BankSyncCheckFileHelp").'</span></div>';
		print $form->buttonsSaveCancel("BankSyncAnalyze", "Cancel");
		print '</form>';

		print dol_get_fiche_end();
	} else {
		setEventMessages($langs->trans("BankSyncErrorImportNotFound"), null, 'errors');
	}
} else {
	print load_fiche_titre($langs->trans("BankSyncImportTitle"), '', 'banksync@banksync');

	print dol_get_fiche_head(array(), '', '', -1);

	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" enctype="multipart/form-data">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="upload">';

	print '<table class="border centpercent">';
	print '<tr><td class="titlefieldcreate fieldrequired">'.$langs->trans("BankSyncFile").'</td><td>';
	print '<input type="file" name="statementfile" accept=".csv,.tsv,.txt,.cod,.coda,.zip">';
	print '</td></tr>';
	print '</table>';

	print $form->buttonsSaveCancel("BankSyncUpload", "Cancel");
	print '</form>';

	print dol_get_fiche_end();

	print info_admin($langs->trans("BankSyncImportHelp"));
}

llxFooter();
