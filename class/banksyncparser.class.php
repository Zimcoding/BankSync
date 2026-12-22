<?php
/* Copyright (C) 2026 Zimcoding
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    htdocs/custom/banksync/class/banksyncparser.class.php
 * \ingroup banksync
 * \brief   Parsing, field mapping and duplicate-safe storage of bank statement files.
 */

/**
 * Class BankSyncParser
 *
 * Converts a CSV/TSV bank statement (thousands of rows) into
 * llx_banksync_line records, guaranteeing each movement is imported only once
 * through a content hash.
 */
class BankSyncParser
{
	/** @var DoliDB */
	public $db;

	/** @var string Detected delimiter */
	public $delimiter = "\t";

	/** @var array Header labels */
	public $headers = array();

	/** @var int Line index (0-based) of the detected header row */
	public $headerLineIndex = 0;

	/** @var array Detected mapping: field => column index */
	public $mapping = array();

	/** @var int */
	public $entity = 1;

	/** @var string[] Rows of the last parsed file without a readable date or amount */
	public $unreadable = array();

	const MAP_FIELDS = array('date', 'value_date', 'amount', 'description', 'reference', 'counterparty_name', 'counterparty_account', 'movement_type', 'balance');

	/**
	 * Header keywords used for automatic field detection (English, Dutch, German, French).
	 *
	 * @var array
	 */
	public $autoKeywords = array(
		'date' => array('uitvoeringsdatum', 'boekingsdatum', 'buchungsdatum', 'transaktionsdatum', 'valutadatum', 'operation', 'date', 'datum', 'bookingdate', 'transactiondate', 'executiedatum'),
		'value_date' => array('valutadatum', 'valuta', 'valuedate', 'datevaleur'),
		'amount' => array('bedrag', 'betrag', 'amount', 'montant', 'bedrag beweging', 'saldo beweging'),
		'description' => array('mededeling', 'omschrijving', 'verwendungszweck', 'description', 'libelle', 'libellé', 'communication', 'opmerkingen'),
		'reference' => array('referentie', 'reference', 'referenz', 'vdk-refertenummer', 'nummer uittreksel', 'ordernummer'),
		'counterparty_name' => array('tegenpartij naam', 'naam tegenpartij', 'empfaenger', 'empfänger', 'beguenstigter', 'naam', 'beneficiary', 'name', 'contrepartie', 'partenaire'),
		'counterparty_account' => array('tegenpartij rekeningnummer', 'rekeningnummer tegenpartij', 'iban', 'kontonummer', 'accountnumber', 'compte'),
		'movement_type' => array('soort beweging', 'soort', 'buchungstext', 'transactiontype', 'type'),
		// Running balance of the account after the line (optional, used for the balance checks)
		'balance' => array('saldo', 'nieuw saldo', 'saldo na verrichting', 'saldo na beweging', 'balance', 'running balance', 'solde', 'nouveau solde', 'kontostand', 'saldo nach buchung'),
	);

	/**
	 * Constructor
	 *
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Multi-company entity id
	 */
	public function __construct($db, $entity = 1)
	{
		$this->db = $db;
		$this->entity = $entity;
	}

	/**
	 * Detect the delimiter used by a statement.
	 *
	 * @param  string $content Raw file content
	 * @return string
	 */
	public function detectDelimiter($content)
	{
		$lines = preg_split("/\r\n|\n|\r/", $content);
		$sample = '';
		foreach ($lines as $line) {
			$line = trim($line);
			if ($line !== '') {
				$sample .= $line."\n";
			}
			if (strlen($sample) > 8192) {
				break;
			}
		}

		$candidates = array("\t", ';', ',', '|');
		$bestScore = 2;
		$found = '';
		foreach ($candidates as $sep) {
			foreach (array_slice($lines, 0, 100) as $line) {
				$cols = str_getcsv($line, $sep, '"', "\0");
				$score = count($cols) > 2 ? $this->scoreHeaderRow($this->normalizeHeaders($cols)) : 0;
				if ($score > $bestScore) {
					$bestScore = $score;
					$found = $sep;
				}
			}
		}
		if ($found !== '') {
			return $found;
		}
		$best = "\t";
		$bestCount = 0;
		foreach ($candidates as $sep) {
			$count = substr_count($sample, $sep);
			if ($count > $bestCount) {
				$bestCount = $count;
				$best = $sep;
			}
		}

		return $best;
	}

	/**
	 * Read the file, locate the real header row and auto-map columns.
	 *
	 * Many bank exports start with preamble lines (account holder, IBAN,
	 * statement period, ...). The header is the line matching the most
	 * known column keywords, not necessarily the first line.
	 *
	 * @param  string $content Raw file content
	 * @return array  array('headers'=>array, 'mapping'=>array)
	 */
	public function analyze($content)
	{
		$content = $this->toUtf8($content);
		$this->delimiter = $this->detectDelimiter($content);
		$lines = preg_split("/\r\n|\n|\r/", $content);

		$bestIndex = -1;
		$bestScore = 0;
		$bestHeaders = array();
		$firstIndex = -1;
		$firstHeaders = array();
		$scanned = 0;

		foreach ($lines as $i => $line) {
			if (trim($line) === '') {
				continue;
			}
			if ($firstIndex < 0) {
				$firstIndex = $i;
				$firstHeaders = $this->normalizeHeaders(str_getcsv($line, $this->delimiter));
			}
			if (++$scanned > 100) {
				break;
			}

			$cols = $this->normalizeHeaders(str_getcsv($line, $this->delimiter));
			$score = $this->scoreHeaderRow($cols);
			if ($score > $bestScore) {
				$bestScore = $score;
				$bestIndex = $i;
				$bestHeaders = $cols;
			}
			if ($bestScore >= 4) {
				break;	// Unambiguous header row found
			}
		}

		if ($bestIndex >= 0 && $bestScore >= 3) {
			$this->headerLineIndex = $bestIndex;
			$this->headers = $bestHeaders;
		} else {
			$this->headerLineIndex = ($firstIndex >= 0 ? $firstIndex : 0);
			$this->headers = $firstHeaders;
		}

		$this->mapping = $this->autoMap();

		return array('headers' => $this->headers, 'mapping' => $this->mapping, 'header_line' => $this->headerLineIndex);
	}

	/**
	 * Normalize a candidate header row (lowercase, collapse spaces).
	 *
	 * @param  array $cols Columns
	 * @return array
	 */
	protected function normalizeHeaders($cols)
	{
		return array_map(function ($h) {
			return trim(mb_strtolower(preg_replace('/\s+/', ' ', (string) $h)));
		}, $cols);
	}

	/**
	 * Score how likely a row is the header (number of known column labels).
	 *
	 * @param  array $cols Normalized columns
	 * @return int
	 */
	protected function scoreHeaderRow($cols)
	{
		$score = 0;
		foreach ($cols as $header) {
			if ($header === '') {
				continue;
			}
			foreach ($this->autoKeywords as $keywords) {
				foreach ($keywords as $keyword) {
					if ($header === $keyword) {
						$score += 2;
						break 2;
					}
					if (strpos($header, $keyword) !== false) {
						$score += 1;
						break 2;
					}
				}
			}
		}

		return $score;
	}

	/**
	 * Auto-detect column positions from the header labels.
	 *
	 * @return array
	 */
	public function autoMap()
	{
		$mapping = array();

		foreach ($this->autoKeywords as $field => $keywords) {
			$found = -1;
			foreach ($keywords as $keyword) {
				foreach ($this->headers as $idx => $header) {
					if ($header === $keyword && !($field == 'balance' && in_array($idx, $mapping, true))) {
						$found = $idx;
						break 2;
					}
				}
			}
			if ($found < 0) {
				foreach ($keywords as $keyword) {
					foreach ($this->headers as $idx => $header) {
						// The balance never takes a column already used, nor an amount column ("saldo beweging" = amount)
						if ($field == 'balance' && (in_array($idx, $mapping, true) || $this->isAmountHeader($header))) {
							continue;
						}
						if ($header !== '' && strpos($header, $keyword) !== false) {
							$found = $idx;
							break 2;
						}
					}
				}
			}
			if ($found >= 0) {
				$mapping[$field] = $found;
			}
		}

		if (!isset($mapping['date']) && isset($mapping['value_date'])) {
			$mapping['date'] = $mapping['value_date'];
		}

		return $mapping;
	}

	/**
	 * Does a header name an amount column (used to keep it out of the balance)?
	 *
	 * @param  string $header Normalized header
	 * @return bool
	 */
	protected function isAmountHeader($header)
	{
		foreach ($this->autoKeywords['amount'] as $keyword) {
			if ($header === $keyword || (strlen($keyword) > 6 && strpos($header, $keyword) !== false)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse a raw date string into a SQL date.
	 *
	 * @param  string $value Raw value
	 * @return string|null SQL date or null
	 */
	public function parseDate($value)
	{
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}

		$formats = array('d/m/Y', 'd-m-Y', 'd.m.Y', 'Y-m-d', 'Y/m/d', 'd/m/y', 'd-m-y');
		foreach ($formats as $format) {
			$date = date_create_from_format($format, $value);
			if ($date instanceof DateTime) {
				$errors = DateTime::getLastErrors();
				if (empty($errors['warning_count']) && empty($errors['error_count'])) {
					return $date->format('Y-m-d');
				}
			}
		}

		$timestamp = strtotime($value);
		if ($timestamp !== false && $timestamp > 0) {
			return date('Y-m-d', $timestamp);
		}

		return null;
	}

	/**
	 * Normalize an amount like "51,83" or "-1.234,56" or "1,234.56".
	 *
	 * @param  string $value Raw amount
	 * @return float|null
	 */
	public function parseAmount($value)
	{
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}

		$negative = false;
		if (preg_match('/^\(.*\)$/', $value)) {
			$negative = true;
		}
		$value = str_replace(array('(', ')'), '', $value);
		$value = preg_replace('/[^\d,.\-]/', '', $value);
		if (strpos($value, '-') > 0) {
			$negative = true;
			$value = str_replace('-', '', $value);
		}

		$lastComma = strrpos($value, ',');
		$lastDot = strrpos($value, '.');

		if ($lastComma !== false && $lastDot !== false) {
			if ($lastComma > $lastDot) {
				$value = str_replace('.', '', $value);
				$value = str_replace(',', '.', $value);
			} else {
				$value = str_replace(',', '', $value);
			}
		} elseif ($lastComma !== false) {
			$value = str_replace(',', '.', $value);
		} elseif ($lastDot !== false && preg_match('/\.\d{3}(\D|$)/', $value)) {
			$value = str_replace('.', '', $value);
		}

		$amount = (float) $value;
		if ($negative) {
			$amount = -abs($amount);
		}

		return $amount;
	}

	/**
	 * Build the deterministic hash used for duplicate detection.
	 *
	 * @param  array $line Normalized line
	 * @return string
	 */
	public function hashLine($line)
	{
		$parts = array(
			$line['date_op'],
			number_format((float) $line['amount'], 2, '.', ''),
			$line['counterparty_account'],
			$line['counterparty_name'],
			mb_substr((string) $line['description'], 0, 120),
		);

		return hash('sha256', implode('|', $parts));
	}

	/**
	 * Check whether a hash was already imported (any import, any entity).
	 *
	 * @param  string $hash      Line hash
	 * @param  int    $accountId Only on this bank account, 0 = any
	 * @return bool
	 */
	public function hashExists($hash, $accountId = 0)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."banksync_line";
		$sql .= " WHERE entity = ".((int) $this->entity)." AND line_hash = '".$this->db->escape($hash)."'";
		if ($accountId > 0) {
			$sql .= " AND fk_import IN (SELECT i.rowid FROM ".MAIN_DB_PREFIX."banksync_import as i WHERE i.fk_bank_account = ".((int) $accountId).")";
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			$found = ($this->db->num_rows($resql) > 0);
			$this->db->free($resql);
			return $found;
		}

		return false;
	}

	/**
	 * Parse the whole file into normalized lines.
	 *
	 * @param  string $content Raw file content
	 * @param  array  $mapping Optional explicit mapping (field => column index)
	 * @return array  array of normalized lines
	 */
	public function parseFile($content, $mapping = null)
	{
		// Always locate the delimiter and the real header row first
		// (preamble lines with bank account info are skipped automatically).
		$original = preg_split("/\r\n|\n|\r/", $content);
		$content = $this->toUtf8($content);
		$this->analyze($content);
		if (is_array($mapping) && !empty($mapping)) {
			$this->mapping = $mapping;
		}
		$mapping = $this->mapping;

		$lines = preg_split("/\r\n|\n|\r/", $content);
		if (count($original) != count($lines)) {
			$original = $lines;
		}
		$nbLines = count($lines);
		$this->unreadable = array();

		// Usual number of columns, and the rows on which a movement starts (a real date in the date column)
		$starts = array();
		$counts = array();
		for ($i = $this->headerLineIndex + 1; $i < $nbLines; $i++) {
			$cols = $this->splitRow($lines[$i]);
			if ($this->startsMovement($cols, $mapping)) {
				$starts[$i] = true;
				$counts[count($cols)] = isset($counts[count($cols)]) ? $counts[count($cols)] + 1 : 1;
			}
		}
		$expected = count($this->headers);
		if (count($starts) >= 3 && empty($counts[$expected])) {
			arsort($counts);
			$expected = (int) key($counts);
		}

		$result = array();
		$seen = array();
		for ($i = $this->headerLineIndex + 1; $i < $nbLines; $i++) {
			if (trim($lines[$i]) === '') {
				continue;
			}

			// The rows up to the next movement can be the rest of a text with line breaks
			$last = $i;
			while (isset($starts[$i]) && $last + 1 < $nbLines && !isset($starts[$last + 1]) && $last - $i < 200) {
				$last++;
			}
			$row = $lines[$i];
			$used = $i;
			$cols = null;
			// A text with line breaks stands between quotes: join the physical
			// lines while the quotes of the row are unbalanced. This is tried
			// FIRST, independent of the movement starts: a continuation line
			// like "12/12/26 20:39" itself looks like a date and would else
			// stop the join too early. The joined row is only accepted when it
			// reads as one complete movement, so a stray quote can never
			// swallow the next movement.
			if (substr_count($row, '"') % 2 == 1) {
				$joined = $row;
				for ($j = $i + 1; $j < $nbLines && $j - $i <= 200; $j++) {
					$joined .= "\n".$lines[$j];
					if (substr_count($joined, '"') % 2 == 0) {
						$try = $this->readRow($joined, $mapping, $expected);
						if ($try !== null && count($try) == $expected) {
							$cols = $try;
							$row = $joined;
							$used = $j;
						}
						break;
					}
				}
			}
			if ($cols === null) {
				$cols = $this->readRow($row, $mapping, $expected);
			}
			for ($j = $i + 1, $joined = $row; $cols === null && $j <= $last; $j++) {
				$joined .= ' '.$lines[$j];
				$cols = $this->readRow($joined, $mapping, $expected);
				if ($cols !== null) {
					$row = $joined;
					$used = $j;
				}
			}
			if ($cols === null) {
				// Unusual notation of the amount: accept it when it holds a number and is not a text
				$try = $this->splitRow($row);
				$amount = isset($try[$mapping['amount']]) ? $try[$mapping['amount']] : '';
				if (isset($starts[$i]) && preg_match('/\d/', $amount) && !preg_match('/\pL{4}/u', $amount)) {
					$cols = $try;
				} else {
					$this->unreadable[] = $row;
					continue;
				}
			}

			$line = $this->buildLine($cols, $mapping, $row);

			// Duplicate check. Versions before 2.10.5 read only the first row, as it was in the file: keep their hash when they
			// read the same movement, so that it is not imported twice. When they read a wrong amount, that line is replaced.
			$line['line_hash'] = $this->hashLine($line);
			$line['other_hashes'] = array();
			$line['wrong_hash'] = '';
			$old = $this->buildLine(str_getcsv($original[$i], $this->delimiter), $mapping, $original[$i]);
			if (!empty($old['date_op']) && $old['amount'] !== null) {
				if ($old['date_op'] === $line['date_op'] && abs($old['amount'] - $line['amount']) < 0.005) {
					$line['line_hash'] = $this->hashLine($old);
					if (preg_match('/[\x80-\xff]/', $lines[$i])) {
						// Same movement from a file in another character set, or from a file with "?" for accents
						foreach (array($lines[$i], mb_convert_encoding($lines[$i], 'Windows-1252', 'UTF-8'), preg_replace('/[^\x00-\x7F]/u', '?', $lines[$i])) as $variant) {
							$line['other_hashes'][] = $this->hashLine($this->buildLine(str_getcsv($variant, $this->delimiter), $mapping, ''));
						}
					}
				} else {
					$line['wrong_hash'] = $this->hashLine($old);
				}
			} elseif ($used > $i) {
				// 2.10.4: amount of the joined rows, texts of the first row
				$old['date_op'] = $line['date_op'];
				$old['amount'] = $line['amount'];
				$line['other_hashes'][] = $this->hashLine($old);
			}

			// Identical movements on one day exist (two equal transfers): number them instead of dropping the second one.
			// Only a repeated row with the same running balance really is the same movement.
			$hash = $line['line_hash'];
			if ($line['balance'] !== null && $line['amount'] != 0 && isset($seen[$hash]['raw'][$row])) {
				$i = $used;
				continue;
			}
			$seen[$hash]['raw'][$row] = true;
			$nb = isset($seen[$hash]['nb']) ? $seen[$hash]['nb'] + 1 : 1;
			$seen[$hash]['nb'] = $nb;
			if ($nb > 1) {
				$line['line_hash'] = hash('sha256', $hash.'|#'.$nb);
				foreach ($line['other_hashes'] as $k => $other) {
					$line['other_hashes'][$k] = hash('sha256', $other.'|#'.$nb);
				}
			}
			$result[] = $line;
			$i = $used;
		}

		return $result;
	}

	/**
	 * Text of a bank file in UTF-8. Many banks export in the Windows character set: the database refuses such a line
	 * as soon as it holds an accent or a euro sign. Done per row, line breaks stay where they are.
	 *
	 * @param  string $content Raw file content
	 * @return string
	 */
	public function toUtf8($content)
	{
		if (strncmp($content, "\xFF\xFE", 2) === 0) {
			$content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
		} elseif (strncmp($content, "\xFE\xFF", 2) === 0) {
			$content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
		} elseif (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
			$content = substr($content, 3);
		}
		if (mb_check_encoding($content, 'UTF-8')) {
			return $content;
		}
		$rows = explode("\n", $content);
		foreach ($rows as $k => $row) {
			if (!mb_check_encoding($row, 'UTF-8')) {
				$rows[$k] = mb_convert_encoding($row, 'UTF-8', 'Windows-1252');
			}
		}
		return implode("\n", $rows);
	}

	/**
	 * Split a row in columns. No escape character: a backslash in a text is just a backslash.
	 *
	 * @param  string $row Row
	 * @return array
	 */
	protected function splitRow($row)
	{
		return str_getcsv($row, $this->delimiter, '"', "\0");
	}

	/**
	 * Does a movement start on this row: a real date in the date (or value date) column.
	 *
	 * @param  array $cols    Columns
	 * @param  array $mapping Field => column index
	 * @return bool
	 */
	protected function startsMovement($cols, $mapping)
	{
		foreach (array('date', 'value_date') as $field) {
			if (isset($mapping[$field]) && isset($cols[$mapping[$field]])) {
				$value = trim((string) $cols[$mapping[$field]]);
				if (strlen($value) <= 30 && preg_match('/^(\d{1,4}[\/.\- ](\d{1,2}|\pL{3,10}\.?)[\/.\- ]\d{2,4}|\d{8})/u', $value) && $this->parseDate($value) !== null) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Do these columns hold a movement: a date, a pure number as amount and, when mapped and filled, as balance.
	 *
	 * @param  array $cols    Columns
	 * @param  array $mapping Field => column index
	 * @return bool
	 */
	protected function isReadable($cols, $mapping)
	{
		$number = '/^(EUR|€)?\s*[+\-(]?\s*(EUR|€)?\s*\d[\d.,\'\s\x{A0}\x{202F}]*[)+\-]?\s*(EUR|€)?$/iu';
		if (!$this->startsMovement($cols, $mapping) || !isset($cols[$mapping['amount']]) || !preg_match($number, trim((string) $cols[$mapping['amount']]))) {
			return false;
		}
		$balance = (isset($mapping['balance']) && isset($cols[$mapping['balance']])) ? trim((string) $cols[$mapping['balance']]) : '';
		return ($balance === '' || preg_match($number, $balance));
	}

	/**
	 * Columns of a movement, also when the text holds the column separator or a loose quote. Null when it cannot be read.
	 *
	 * @param  string $row      Row (or several rows joined)
	 * @param  array  $mapping  Field => column index
	 * @param  int    $expected Usual number of columns
	 * @return array|null
	 */
	protected function readRow($row, $mapping, $expected)
	{
		$plain = array_map(function ($c) {
			$c = trim($c);
			return (strlen($c) > 1 && $c[0] === '"' && substr($c, -1) === '"') ? str_replace('""', '"', substr($c, 1, -1)) : $c;
		}, explode($this->delimiter, $row));

		foreach (array($this->splitRow($row), $plain) as $cols) {
			$extra = count($cols) - $expected;
			if ($extra > 0 && isset($mapping['description']) && $mapping['description'] < $expected) {
				// Too many columns: the separator is in the text, put the text together again
				$pos = $mapping['description'];
				$glued = $cols;
				array_splice($glued, $pos, $extra + 1, array(implode(' ', array_slice($cols, $pos, $extra + 1))));
				if ($this->isReadable($glued, $mapping)) {
					return $glued;
				}
			}
			if ($this->isReadable($cols, $mapping)) {
				return $cols;
			}
		}
		return null;
	}

	/**
	 * Normalized line of a row.
	 *
	 * @param  array  $cols    Columns
	 * @param  array  $mapping Field => column index
	 * @param  string $row     Text of the row
	 * @return array
	 */
	protected function buildLine($cols, $mapping, $row)
	{
		$line = array(
			'date_op' => null,
			'value_date' => null,
			'amount' => null,
			'description' => '',
			'reference' => '',
			'movement_type' => '',
			'counterparty_name' => '',
			'counterparty_account' => '',
			'balance' => null,
			'raw_line' => mb_substr($row, 0, 2000, 'UTF-8'),
		);
		foreach ($mapping as $field => $idx) {
			if (!isset($cols[$idx])) {
				continue;
			}
			$value = trim((string) $cols[$idx]);
			if ($field == 'date') {
				$line['date_op'] = $this->parseDate($value);
			} elseif ($field == 'value_date') {
				$line['value_date'] = $this->parseDate($value);
				if (empty($line['date_op'])) {
					$line['date_op'] = $line['value_date'];
				}
			} elseif ($field == 'amount' || $field == 'balance') {
				$line[$field] = $this->parseAmount($value);
			} else {
				$line[$field] = $value;
			}
		}
		return $line;
	}

	/**
	 * Versions before 2.10.5 stored "?" for accents and could cut off long texts. Give a line that is already
	 * there the better text of the file. Only texts change: status, match and booking stay.
	 *
	 * @param  string $hash Hash of the stored line
	 * @param  array  $line Line of the file
	 * @return int          1 when a text was repaired, else 0
	 */
	protected function repairTexts($hash, $line)
	{
		$fields = array('description', 'reference', 'movement_type', 'counterparty_name', 'counterparty_account', 'raw_line');
		$where = " WHERE entity = ".((int) $this->entity)." AND line_hash = '".$this->db->escape($hash)."'";
		$resql = $this->db->query("SELECT ".implode(', ', $fields)." FROM ".MAIN_DB_PREFIX."banksync_line".$where);
		$stored = $resql ? $this->db->fetch_object($resql) : null;
		if (!$stored) {
			return 0;
		}
		$set = array();
		foreach ($fields as $field) {
			$old = (string) $stored->$field;
			$new = (string) $line[$field];
			$less = substr_count($new, '?') - substr_count($old, '?');
			if ($new !== $old && ($less < 0 || ($less == 0 && mb_strlen($new, 'UTF-8') > mb_strlen($old, 'UTF-8')))) {
				$set[] = $field." = '".$this->db->escape($new)."'";
			}
		}
		return ($set && $this->db->query("UPDATE ".MAIN_DB_PREFIX."banksync_line SET ".implode(', ', $set).$where)) ? 1 : 0;
	}

	/**
	 * Where is every movement of a file in BankSync? Nothing is stored.
	 *
	 * @param  array $lines     Parsed lines (parseFile)
	 * @param  int   $fkAccount Dolibarr bank account id
	 * @return array            Same keys as $lines: null when not in BankSync, else the stored line (rowid, status, fk_bank, statement...)
	 */
	public function locateLines($lines, $fkAccount)
	{
		$wanted = array();
		foreach ($lines as $k => $line) {
			$hashes = array_merge(array($line['line_hash'], hash('sha256', $line['line_hash'].'|account'.((int) $fkAccount))), $line['other_hashes']);
			foreach ($hashes as $hash) {
				$wanted[$hash][] = $k;
			}
		}
		$found = array_fill_keys(array_keys($lines), null);
		foreach (array_chunk(array_keys($wanted), 300) as $chunk) {
			$sql = "SELECT l.rowid, l.line_hash, l.fk_import, l.date_op, l.status, l.match_type, l.fk_bank, i.rowid as import_id, i.ref, i.statement_ref, i.fk_bank_account, ba.label as account";
			$sql .= " FROM ".MAIN_DB_PREFIX."banksync_line as l LEFT JOIN ".MAIN_DB_PREFIX."banksync_import as i ON i.rowid = l.fk_import";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = i.fk_bank_account";
			$sql .= " WHERE l.entity = ".((int) $this->entity)." AND l.line_hash IN ('".implode("','", $chunk)."')";
			$resql = $this->db->query($sql);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				foreach ($wanted[$o->line_hash] as $k) {
					// The same text can be on another account too: the line on this account counts
					if ($found[$k] === null || (int) $o->fk_bank_account == (int) $fkAccount) {
						$found[$k] = $o;
					}
				}
			}
		}
		return $found;
	}

	/**
	 * Store parsed lines for an import, skipping duplicates already in the database.
	 *
	 * @param  int   $importId Import rowid
	 * @param  array $lines    Parsed lines
	 * @param  int   $fkAccount Dolibarr bank account id
	 * @return array array('inserted'=>int, 'duplicates'=>int, 'skipped'=>int, 'replaced'=>int, 'repaired'=>int, 'error'=>string)
	 */
	public function storeLines($importId, $lines, $fkAccount = 0)
	{
		$inserted = 0;
		$duplicates = 0;
		$skipped = 0;
		$replaced = 0;
		$repaired = 0;
		$error = '';
		// Longest text each column can hold: MySQL refuses the whole line when one is longer
		$sizes = array('reference' => 255, 'movement_type' => 64, 'counterparty_name' => 255, 'counterparty_account' => 64);
		$now = date('Y-m-d H:i:s');

		foreach ($lines as $line) {
			foreach ($sizes as $field => $size) {
				$line[$field] = mb_substr((string) $line[$field], 0, $size, 'UTF-8');
			}
			// Emoji and the like do not fit in the utf8 tables of many Dolibarr databases
			foreach (array('description', 'reference', 'movement_type', 'counterparty_name', 'counterparty_account', 'raw_line') as $field) {
				$clean = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', (string) $line[$field]);
				$line[$field] = ($clean === null ? '' : $clean);
			}

			// The same text can be on two bank accounts (a fee on both): only a duplicate on this account counts
			$hashOnAccount = hash('sha256', $line['line_hash'].'|account'.((int) $fkAccount));
			$known = '';
			foreach (array_merge(array($line['line_hash'], $hashOnAccount), empty($line['other_hashes']) ? array() : $line['other_hashes']) as $hash) {
				if ($known === '' && $this->hashExists($hash, $fkAccount)) {
					$known = $hash;
				}
			}
			if ($known !== '') {
				$duplicates++;
				$repaired += $this->repairTexts($known, $line);
				continue;
			}
			if ($this->hashExists($line['line_hash'])) {
				$line['line_hash'] = $hashOnAccount;
			}

			$sql = "INSERT INTO ".MAIN_DB_PREFIX."banksync_line";
			$sql .= " (entity, fk_import, fk_bank_account, line_hash, date_op, value_date, amount, description, reference,";
			$sql .= " movement_type, counterparty_name, counterparty_account, balance, raw_line, status, datec)";
			$sql .= " VALUES (".((int) $this->entity).", ".((int) $importId).", ".((int) $fkAccount).",";
			$sql .= " '".$this->db->escape($line['line_hash'])."',";
			$sql .= " ".($line['date_op'] ? "'".$this->db->escape($line['date_op'])."'" : "null").",";
			$sql .= " ".(empty($line['value_date']) ? "null" : "'".$this->db->escape($line['value_date'])."'").",";
			$sql .= " ".((float) $line['amount']).",";
			$sql .= " '".$this->db->escape($line['description'])."',";
			$sql .= " '".$this->db->escape($line['reference'])."',";
			$sql .= " '".$this->db->escape($line['movement_type'])."',";
			$sql .= " '".$this->db->escape($line['counterparty_name'])."',";
			$sql .= " '".$this->db->escape($line['counterparty_account'])."',";
			$sql .= " ".(isset($line['balance']) && $line['balance'] !== null ? ((float) $line['balance']) : "null").",";
			$sql .= " '".$this->db->escape($line['raw_line'])."',";
			$sql .= " 'pending', '".$now."')";

			$resql = $this->db->query($sql);
			if ($resql) {
				$inserted++;
				if (!empty($line['wrong_hash']) && $fkAccount > 0) {
					// An older version stored this movement with a wrong amount: remove that line, unless it is booked
					$sql = "DELETE FROM ".MAIN_DB_PREFIX."banksync_line WHERE entity = ".((int) $this->entity)." AND line_hash = '".$this->db->escape($line['wrong_hash'])."' AND (fk_bank IS NULL OR fk_bank = 0)";
					$sql .= " AND fk_import IN (SELECT i.rowid FROM ".MAIN_DB_PREFIX."banksync_import as i WHERE i.fk_bank_account = ".((int) $fkAccount).")";
					$resql = $this->db->query($sql);
					$replaced += $resql ? (int) $this->db->affected_rows($resql) : 0;
				}
			} else {
				$skipped++;
				$error = $this->db->lasterror();
			}
		}

		return array('inserted' => $inserted, 'duplicates' => $duplicates, 'skipped' => $skipped, 'replaced' => $replaced, 'repaired' => $repaired, 'error' => $error);
	}
}
