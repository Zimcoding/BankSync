<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/banksynccoda.class.php
 * \ingroup banksync
 * \brief   Belgian CODA bank statements (Febelfin, version 2): parse and import.
 *
 * A CODA file has records of 128 characters: 0 header, 1 opening balance, 2.1/2.2/2.3 movement,
 * 3.x extra information, 4 free message, 8 closing balance, 9 trailer. One file can hold several
 * statements (several days or accounts); every statement becomes one BankSync import.
 */

require_once __DIR__.'/banksyncparser.class.php';
require_once __DIR__.'/banksyncmatcher.class.php';

/**
 * CODA parser and importer
 */
class BankSyncCoda
{
	/** @var DoliDB */
	public $db;

	/** @var string[] Errors */
	public $errors = array();

	/** @var string[] Information messages */
	public $messages = array();

	/** @var int[] Imports created */
	public $imports = array();

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Is this content a CODA file (or a zip that may hold CODA files)?
	 *
	 * @param  string $content File content
	 * @return bool
	 */
	public static function isCoda($content)
	{
		if (strncmp($content, "PK\x03\x04", 4) === 0) {
			return true;
		}
		$first = ltrim(substr($content, 0, 200), "\xEF\xBB\xBF\r\n ");
		return (bool) preg_match('/^0{5}\d{6}/', $first) && preg_match('/^1/m', $content) && preg_match('/^8/m', $content);
	}

	/**
	 * Parse CODA content into statements.
	 *
	 * @param  string $content CODA content
	 * @return array<int,array<string,mixed>> Statements: account, currency, number, opening, closing, opening_date, closing_date, holder, lines
	 */
	public function parse($content)
	{
		if (!mb_check_encoding($content, 'UTF-8')) {
			$content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
		}
		$statements = array();
		$st = null;
		$mov = null;
		foreach (preg_split("/\r\n|\n|\r/", $content) as $rec) {
			if (trim($rec) === '') {
				continue;
			}
			$rec = str_pad(ltrim($rec, "\xEF\xBB\xBF"), 128);
			$type = $rec[0];
			if ($type === '1') {
				if ($st !== null) {
					$statements[] = $st;	// statement without closing record: keep what we have
				}
				$structure = $rec[1];
				if ($structure === '0') {
					$account = substr($rec, 5, 12);
				} elseif ($structure === '2') {
					$account = substr($rec, 5, 16);
				} else {
					$account = substr($rec, 5, 34);
				}
				$st = array(
					'account' => BankSyncMatcher::normalizeAccountNumber(trim($account)),
					'currency' => trim(substr($rec, 39, 3)),
					'number' => (int) substr($rec, 2, 3),
					'opening' => self::amount($rec[42], substr($rec, 43, 15)),
					'opening_date' => self::date(substr($rec, 58, 6)),
					'holder' => trim(substr($rec, 64, 26)),
					'closing' => null,
					'closing_date' => null,
					'lines' => array(),
				);
				$mov = null;
			} elseif ($type === '2' && $st !== null) {
				$sub = $rec[1];
				$detail = substr($rec, 6, 4);
				if ($sub === '1') {
					$mov = null;
					if ($detail !== '0000') {
						continue;	// detail of a grouped movement: the movement itself (detail 0000) is already counted
					}
					$comm = substr($rec, 62, 53);
					$ogm = '';
					if ($rec[61] === '1') {
						// Structured communication: 101/102 = Belgian +++xxx/xxxx/xxxxx+++
						if (in_array(substr($comm, 0, 3), array('101', '102'), true)) {
							$ogm = substr($comm, 3, 12);
							$comm = '';
						} else {
							$comm = substr($comm, 3);
						}
					}
					$st['lines'][] = array(
						'seq' => (int) substr($rec, 2, 4),
						'bankref' => trim(substr($rec, 10, 21)),
						'amount' => self::amount($rec[31], substr($rec, 32, 15)),
						'value_date' => self::date(substr($rec, 47, 6)),
						'code' => substr($rec, 53, 8),
						'ogm' => $ogm,
						'comm' => $comm,
						'date_op' => self::date(substr($rec, 115, 6)),
						'counterparty_name' => '',
						'counterparty_account' => '',
					);
					$mov = count($st['lines']) - 1;
				} elseif ($mov !== null && $sub === '2') {
					$st['lines'][$mov]['comm'] .= substr($rec, 10, 53);
				} elseif ($mov !== null && $sub === '3') {
					$st['lines'][$mov]['counterparty_account'] = self::counterpartyAccount(substr($rec, 10, 37));
					$st['lines'][$mov]['counterparty_name'] = trim(substr($rec, 47, 35));
					$st['lines'][$mov]['comm'] .= substr($rec, 82, 43);
				}
			} elseif ($type === '8' && $st !== null) {
				$st['closing'] = self::amount($rec[41], substr($rec, 42, 15));
				$st['closing_date'] = self::date(substr($rec, 57, 6));
				$statements[] = $st;
				$st = null;
				$mov = null;
			}
		}
		if ($st !== null) {
			$statements[] = $st;
		}
		return $statements;
	}

	/**
	 * Import CODA content (or a zip of CODA files): one BankSync import per statement, analyzed right away.
	 *
	 * @param  User   $user     User
	 * @param  string $content  File content
	 * @param  string $filename File name (stored on the import)
	 * @return int Number of imports created, -1 on error (see $this->errors)
	 */
	public function import($user, $content, $filename)
	{
		global $conf, $langs;

		if (strncmp($content, "PK\x03\x04", 4) === 0) {
			return $this->importZip($user, $content, $filename);
		}
		if (!self::isCoda($content)) {
			$this->errors[] = $langs->trans('BankSyncCodaNotCoda', $filename);
			return -1;
		}

		$accounts = $this->ownAccounts();
		$parser = new BankSyncParser($this->db, $conf->entity);
		$created = 0;
		foreach ($this->parse($content) as $st) {
			$label = $st['account'].' #'.$st['number'];
			$accountId = $this->findAccount($accounts, $st['account']);
			if ($accountId <= 0) {
				$this->errors[] = $langs->trans('BankSyncCodaNoAccount', $st['account']);
				continue;
			}
			if (empty($st['lines'])) {
				continue;	// day without movements
			}

			// Lines in the BankSync format, with the running balance
			$balance = (float) $st['opening'];
			$year = substr((string) ($st['closing_date'] ?: $st['lines'][0]['date_op']), 0, 4);
			$lines = array();
			foreach ($st['lines'] as $l) {
				$balance = round($balance + $l['amount'], 2);
				$comm = trim(preg_replace('/\s+/', ' ', $l['comm']));
				$ogm = ($l['ogm'] !== '' ? '+++'.substr($l['ogm'], 0, 3).'/'.substr($l['ogm'], 3, 4).'/'.substr($l['ogm'], 7, 5).'+++' : '');
				$line = array(
					'date_op' => $l['date_op'] ?: $l['value_date'],
					'value_date' => $l['value_date'],
					'amount' => $l['amount'],
					'description' => ($comm !== '' ? $comm : $ogm),
					'reference' => $ogm,
					'movement_type' => $l['code'],
					'counterparty_name' => $l['counterparty_name'],
					'counterparty_account' => $l['counterparty_account'],
					'balance' => $balance,
					'raw_line' => 'CODA '.$label.' '.$l['seq'].' '.$l['bankref'],
				);
				// Stable per movement, so a file sent twice (or by mail and by hand) is imported once
				$line['line_hash'] = hash('sha256', 'coda|'.$st['account'].'|'.$year.'|'.$st['number'].'|'.$l['seq']);
				$lines[] = $line;
			}
			if ($st['closing'] !== null && abs($balance - (float) $st['closing']) > 0.005) {
				$this->messages[] = $langs->trans('BankSyncCodaClosingMismatch', $label, price($balance), price($st['closing']));
			}

			$new = array();
			foreach ($lines as $line) {
				if (!$parser->hashExists($line['line_hash'])) {
					$new[] = $line;
				}
			}
			if (empty($new)) {
				$this->messages[] = $langs->trans('BankSyncCodaAlreadyImported', $label);
				continue;
			}

			$this->db->begin();
			$ref = 'BSI'.dol_print_date(dol_now(), 'ymd').'-'.substr(sha1(uniqid('', true)), 0, 4);
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."banksync_import";
			$sql .= " (ref, entity, fk_bank_account, statement_ref, filename, status, mapping, date_import, fk_user_creat, datec)";
			$sql .= " VALUES ('".$this->db->escape($ref)."', ".((int) $conf->entity).", ".((int) $accountId).",";
			$sql .= " '".$this->db->escape($year.'-'.sprintf('%03d', $st['number']))."',";
			$sql .= " '".$this->db->escape(dol_trunc($filename, 255, 'right', 'UTF-8', 1))."', 'imported', '".$this->db->escape(json_encode(array('format' => 'coda')))."',";
			$sql .= " '".$this->db->idate(dol_now())."', ".((int) $user->id).", '".$this->db->idate(dol_now())."')";
			if (!$this->db->query($sql)) {
				$this->errors[] = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
			$importId = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'banksync_import');
			$stored = $parser->storeLines($importId, $new, $accountId);
			if ($stored['skipped'] > 0) {
				$this->errors[] = $langs->trans('BankSyncImportNotStored', $stored['skipped'], $stored['error']);
			}
			$matcher = new BankSyncMatcher($this->db, $conf->entity);
			$matcher->run($importId);
			$this->db->commit();

			$this->imports[] = $importId;
			$this->messages[] = $langs->trans('BankSyncCodaImported', $label, count($new), $matcher->stats['verified'], $matcher->stats['suggested'], $matcher->stats['discrepancy']);
			$created++;
		}
		return (empty($this->errors) ? $created : -1);
	}

	/**
	 * Import every CODA file found in a zip.
	 *
	 * @param  User   $user     User
	 * @param  string $content  Zip content
	 * @param  string $filename Zip name
	 * @return int Number of imports created, -1 on error
	 */
	protected function importZip($user, $content, $filename)
	{
		global $langs;
		if (!class_exists('ZipArchive')) {
			$this->errors[] = $langs->trans('BankSyncCodaNoZip');
			return -1;
		}
		$tmp = tempnam(sys_get_temp_dir(), 'bsc');
		file_put_contents($tmp, $content);
		$zip = new ZipArchive();
		$created = 0;
		$found = 0;
		if ($zip->open($tmp) === true) {
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = (string) $zip->getNameIndex($i);
				$data = (string) $zip->getFromIndex($i);
				if (substr($name, -1) === '/' || strncmp($data, "PK\x03\x04", 4) === 0 || !self::isCoda($data)) {
					continue;	// folders, nested zips and other files
				}
				$found++;
				$res = $this->import($user, $data, $filename.'/'.basename($name));
				if ($res > 0) {
					$created += $res;
				}
			}
			$zip->close();
		}
		@unlink($tmp);
		if (!$found) {
			$this->errors[] = $langs->trans('BankSyncCodaNotCoda', $filename);
		}
		return (empty($this->errors) ? $created : -1);
	}

	/**
	 * Open bank accounts by normalized IBAN and account number.
	 *
	 * @return array<string,int>
	 */
	protected function ownAccounts()
	{
		$list = array();
		$sql = "SELECT rowid, iban_prefix, number FROM ".MAIN_DB_PREFIX."bank_account";
		$sql .= " WHERE entity IN (".getEntity('bank_account', 1).") AND clos = 0";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			foreach (array($obj->iban_prefix, $obj->number) as $nr) {
				if (function_exists('dolDecrypt') && strpos((string) $nr, 'dolcrypt:') === 0) {
					$nr = dolDecrypt($nr);
				}
				$nr = BankSyncMatcher::normalizeAccountNumber($nr);
				if (strlen($nr) >= 8) {
					$list[$nr] = (int) $obj->rowid;
				}
			}
		}
		return $list;
	}

	/**
	 * Dolibarr bank account of a statement: same IBAN, or (old Belgian number) same last 12 digits.
	 *
	 * @param  array<string,int> $accounts Own accounts
	 * @param  string            $number   Account of the statement
	 * @return int
	 */
	protected function findAccount($accounts, $number)
	{
		if ($number === '') {
			return 0;
		}
		if (isset($accounts[$number])) {
			return $accounts[$number];
		}
		foreach ($accounts as $nr => $id) {
			if (strlen($number) >= 12 && strlen($nr) >= 12 && substr($nr, -12) === substr($number, -12)) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Counterparty account of record 2.3: IBAN (34) + currency (3), or an old Belgian number.
	 *
	 * @param  string $field Field of 37 characters
	 * @return string Normalized account
	 */
	protected static function counterpartyAccount($field)
	{
		$nr = BankSyncMatcher::normalizeAccountNumber(trim(substr($field, 0, 34)));
		// Some banks write the currency right after the IBAN: drop it when the rest is a valid IBAN
		if (preg_match('/^(.+)[A-Z]{3}$/', $nr, $m) && self::validIban($m[1])) {
			$nr = $m[1];
		}
		return $nr;
	}

	/**
	 * IBAN check digits (mod 97).
	 *
	 * @param  string $iban Normalized IBAN
	 * @return bool
	 */
	protected static function validIban($iban)
	{
		if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{8,30}$/', $iban)) {
			return false;
		}
		$digits = '';
		foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $ch) {
			$digits .= (ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch);
		}
		$rest = 0;
		foreach (str_split($digits, 7) as $part) {
			$rest = (int) (($rest.$part) % 97);
		}
		return $rest === 1;
	}

	/**
	 * CODA amount: sign (0 credit, 1 debit) and 15 digits with 3 decimals.
	 *
	 * @param  string $sign   Sign code
	 * @param  string $digits Amount digits
	 * @return float
	 */
	protected static function amount($sign, $digits)
	{
		$value = round(((float) preg_replace('/[^0-9]/', '', $digits)) / 1000, 2);
		return ($sign === '1' ? -$value : $value);
	}

	/**
	 * CODA date DDMMYY as Y-m-d, or null.
	 *
	 * @param  string $value Date
	 * @return string|null
	 */
	protected static function date($value)
	{
		if (!preg_match('/^(\d\d)(\d\d)(\d\d)$/', $value, $m) || $m[1] === '00') {
			return null;
		}
		return '20'.$m[3].'-'.$m[2].'-'.$m[1];
	}
}
