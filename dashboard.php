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

$langs->loadLangs(array('banksync@banksync', 'banks@bank', 'compta', 'bills', 'suppliers'));

if (!$user->rights->banksync->import->read) {
	accessforbidden();
}

$action = GETPOST('action', 'alpha');
$id = GETPOST('id', 'int');
$tab = GETPOST('tab', 'alpha') ? GETPOST('tab', 'alpha') : 'suggested';
if (!in_array($tab, array('verified', 'suggested', 'discrepancy', 'transfer', 'orphans'))) {
	$tab = 'suggested';
}

$error = 0;
$errors = array();

$sql = "SELECT rowid, ref, filename, fk_bank_account, nb_lines, nb_verified, nb_suggested, nb_discrepancy, nb_transfer, nb_ignored, status";
$sql .= " FROM ".MAIN_DB_PREFIX."banksync_import";
$sql .= " WHERE rowid = ".((int) $id)." AND entity = ".((int) $conf->entity);
$resql = $db->query($sql);
$import = $resql ? $db->fetch_object($resql) : null;
if (!$import) {
	// Opened without an import id (e.g. from the left menu) or with an unknown id:
	// send the user to the imports list instead of an error page.
	setEventMessages($langs->trans("BankSyncErrorImportNotFound"), null, 'warnings');
	header('Location: ./index.php?token='.newToken());
	exit;
}

$accounts = array();
$sql = "SELECT rowid, ref, label FROM ".MAIN_DB_PREFIX."bank_account";
$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") ORDER BY label";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$accounts[$obj->rowid] = $obj->label;
	}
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
	$invoiceType = GETPOST('invtype', 'alpha') == 'supplier' ? 'supplier' : 'customer';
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
		$db->begin();

		$resLine = $db->query("SELECT rowid, date_op, amount, description, counterparty_name FROM ".MAIN_DB_PREFIX."banksync_line WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity));
		$line = $resLine ? $db->fetch_object($resLine) : null;
		if (!$line) {
			$db->rollback();
			$error++;
			$errors[] = $langs->trans("BankSyncErrorLineNotFound");
		} else {
			$amount = abs((float) $line->amount);

			require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
			$paymentOk = false;
			$paymentId = 0;
			$invoicePaid = false;

			if ($invoiceType == 'customer') {
				require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

				$facture = new Facture($db);
				if ($facture->fetch($invoiceId) <= 0) {
					$error++;
					$errors[] = $langs->trans("BankSyncErrorInvoiceNotFound");
				} else {
					$paiement = new Paiement($db);
					$paiement->datepaye = $db->jdate($line->date_op);
					$paiement->amounts = array($invoiceId => $amount);
					$paiement->multicurrency_amounts = array();
					$paiement->num_payment = '';
					$paiement->paiementcode = $paymentMode;
					$paiement->paiementid = $paymentModeId;
					$paiement->note = '[BankSync] '.dol_trunc($line->counterparty_name.' '.$line->description, 80);

					$paymentId = $paiement->create($user, 0);
					if ($paymentId < 0) {
						$error++;
						$errors[] = $langs->trans("BankSyncErrorPaymentFailed").': '.$paiement->error;
					} else {
						$bankRes = $paiement->addPaymentToBank($user, 'payment', 'BankSync '.$facture->ref, $accountId, '', '');
						if ($bankRes < 0) {
							$error++;
							$errors[] = $langs->trans("BankSyncErrorBankLinkFailed").': '.$paiement->error;
						}
					}

					if (!$error) {
						$paidTotal = 0.0;
						$resPaid = $db->query("SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."paiement_facture WHERE fk_facture = ".((int) $invoiceId));
						if ($resPaid) {
							$o = $db->fetch_object($resPaid);
							$paidTotal = $o && $o->total !== null ? (float) $o->total : 0.0;
							$db->free($resPaid);
						}
						if ($paidTotal >= (float) $facture->total_ttc - 0.005 && $facture->statut == 1) {
							if ($facture->set_paid($user) < 0) {
								$error++;
								$errors[] = $langs->trans("BankSyncErrorSetPaidFailed").': '.$facture->error;
							} else {
								$invoicePaid = true;
							}
						}
					}
				}
			} else {
				require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
				require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';

				$facture = new FactureFournisseur($db);
				if ($facture->fetch($invoiceId) <= 0) {
					$error++;
					$errors[] = $langs->trans("BankSyncErrorInvoiceNotFound");
				} else {
					$paiement = new PaiementFourn($db);
					$paiement->datepaye = $db->jdate($line->date_op);
					$paiement->amounts = array($invoiceId => $amount);
					$paiement->num_payment = '';
					$paiement->paiementcode = $paymentMode;
					$paiement->paiementid = $paymentModeId;
					$paiement->note = '[BankSync] '.dol_trunc($line->counterparty_name.' '.$line->description, 80);

					$paymentId = $paiement->create($user, 0);
					if ($paymentId < 0) {
						$error++;
						$errors[] = $langs->trans("BankSyncErrorPaymentFailed").': '.$paiement->error;
					} else {
						$bankRes = $paiement->addPaymentToBank($user, 'payment_supplier', 'BankSync '.$facture->ref, $accountId, '', '');
						if ($bankRes < 0) {
							$error++;
							$errors[] = $langs->trans("BankSyncErrorBankLinkFailed").': '.$paiement->error;
						}
					}

					if (!$error) {
						$paidTotal = 0.0;
						$resPaid = $db->query("SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn WHERE fk_facturefourn = ".((int) $invoiceId));
						if ($resPaid) {
							$o = $db->fetch_object($resPaid);
							$paidTotal = $o && $o->total !== null ? (float) $o->total : 0.0;
							$db->free($resPaid);
						}
						if ($paidTotal >= (float) $facture->total_ttc - 0.005 && $facture->statut == 1) {
							if ($facture->set_paid($user) < 0) {
								$error++;
								$errors[] = $langs->trans("BankSyncErrorSetPaidFailed").': '.$facture->error;
							} else {
								$invoicePaid = true;
							}
						}
					}
				}
			}

			if (!$error) {
				$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified', match_type = 'invoice', match_id = ".((int) $invoiceId).", match_label = 'payment_".((int) $paymentId)."'";
				$sql .= " WHERE rowid = ".((int) $lineId);
				$db->query($sql);

				$matcher = new BankSyncMatcher($db, $conf->entity);
				$counts = array('verified' => 0, 'suggested' => 0, 'discrepancy' => 0, 'transfer' => 0, 'ignored' => 0);
				$resCount = $db->query("SELECT status, COUNT(*) as nb FROM ".MAIN_DB_PREFIX."banksync_line WHERE fk_import = ".((int) $import->rowid)." GROUP BY status");
				if ($resCount) {
					while ($o = $db->fetch_object($resCount)) {
						if (isset($counts[$o->status])) {
							$counts[$o->status] = (int) $o->nb;
						}
					}
					$db->free($resCount);
				}
				$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_import SET nb_verified = ".((int) $counts['verified']).", nb_suggested = ".((int) $counts['suggested']).", nb_discrepancy = ".((int) $counts['discrepancy']).", nb_transfer = ".((int) $counts['transfer']).", nb_ignored = ".((int) $counts['ignored']);
				$sql .= " WHERE rowid = ".((int) $import->rowid);
				$db->query($sql);

				$db->commit();
				$accountLabel = isset($accounts[$accountId]) ? $accounts[$accountId] : (string) $accountId;
				// PaiementFourn::create() does not set ->ref, fall back to the payment id.
				$paymentRef = !empty($paiement->ref) ? $paiement->ref : (string) $paymentId;
				$msg = $langs->trans("BankSyncPaymentCreated", $paymentRef, $facture->ref, price($amount, 0, '', 1, -1, -1, $conf->currency), $accountLabel);
				if (!empty($invoicePaid)) {
					$msg .= ' '.$langs->trans("BankSyncInvoiceMarkedPaid", $facture->ref);
				}
				setEventMessages($msg, null, 'mesgs');
			} else {
				$db->rollback();
			}
		}
	}

	if ($error && !empty($errors)) {
		setEventMessages(null, $errors, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab='.$tab.'&token='.newToken());
	exit;
}

if ($action == 'ignore' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'ignored', match_type = null, match_id = 0 WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity);
	if ($db->query($sql)) {
		setEventMessages($langs->trans("BankSyncLineIgnored"), null, 'mesgs');
	} else {
		setEventMessages(null, array($db->lasterror()), 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$id.'&tab='.$tab.'&token='.newToken());
	exit;
}

if ($action == 'confirmsuggested' && $user->rights->banksync->import->write) {
	$lineId = GETPOST('lineid', 'int');
	$sql = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET status = 'verified' WHERE rowid = ".((int) $lineId)." AND entity = ".((int) $conf->entity)." AND status = 'suggested'";
	if ($db->query($sql)) {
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

$head = banksyncDashboardPrepareHead($import);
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

function banksyncRenderLine($db, $langs, $conf, $line, $openInvoices, $import, $mode)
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
	if (!empty($line->match_type)) {
		$url = '';
		if ($line->match_type == 'invoice') {
			$url = dol_buildpath('/compta/facture/card.php', 1).'?id='.$line->match_id;
		} elseif ($line->match_type == 'bank') {
			$url = dol_buildpath('/compta/bank/line.php', 1).'?rowid='.$line->match_id;
		} elseif ($line->match_type == 'payment') {
			$url = dol_buildpath('/compta/paiement/card.php', 1).'?id='.$line->match_id;
		}
		$label = $line->match_type.' '.($line->match_label != '' ? $line->match_label : $line->match_id);
		print ($url ? '<a href="'.$url.'" target="_blank">'.dol_escape_htmltag($label).'</a>' : dol_escape_htmltag($label));
		print ' <span class="badge badge-info">'.round($line->match_score).'%</span>';
	} elseif ($line->transfer_pair > 0) {
		print '<span class="badge badge-primary">'.$langs->trans("BankSyncTransferPair").'</span>';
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
	'transfer' => array('sql' => "l.status = 'transfer'", 'mode' => 'transfer'),
);

$def = isset($tabsDef[$tab]) ? $tabsDef[$tab] : null;
if ($def !== null) {
	$sql = "SELECT ".$lineFields;
	$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l";
	$sql .= " WHERE l.fk_import = ".((int) $import->rowid)." AND l.entity = ".((int) $conf->entity)." AND ".$def['sql'];
	$sql .= " ORDER BY l.date_op DESC, l.rowid DESC";
	$sql .= " LIMIT 1000";

	$resql = $db->query($sql);
	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Date").'</th>';
	print '<th class="right">'.$langs->trans("Amount").'</th>';
	print '<th>'.$langs->trans("BankSyncCounterparty").'</th>';
	print '<th>'.$langs->trans("BankSyncMatch").'</th>';
	print '<th class="right">'.$langs->trans("BankSyncActions").'</th>';
	print '</tr>';

	$found = false;
	if ($resql) {
		while ($line = $db->fetch_object($resql)) {
			$found = true;
			banksyncRenderLine($db, $langs, $conf, $line, $openInvoices, $import, $def['mode']);
		}
		$db->free($resql);
	}
	if (!$found) {
		print '<tr class="oddeven"><td colspan="5" class="opacity70">'.$langs->trans("BankSyncNoLines").'</td></tr>';
	}
	print '</table></div>';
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
