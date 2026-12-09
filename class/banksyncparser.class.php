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

	const MAP_FIELDS = array('date', 'value_date', 'amount', 'description', 'reference', 'counterparty_name', 'counterparty_account', 'movement_type');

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
					if ($header === $keyword) {
						$found = $idx;
						break 2;
					}
				}
			}
			if ($found < 0) {
				foreach ($keywords as $keyword) {
					foreach ($this->headers as $idx => $header) {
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
	 * @param  string $hash Line hash
	 * @return bool
	 */
	public function hashExists($hash)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."banksync_line";
		$sql .= " WHERE entity = ".((int) $this->entity)." AND line_hash = '".$this->db->escape($hash)."'";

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
		$this->analyze($content);
		if (is_array($mapping) && !empty($mapping)) {
			$this->mapping = $mapping;
		}

		$lines = preg_split("/\r\n|\n|\r/", $content);
		$result = array();

		foreach ($lines as $i => $rawline) {
			if (trim($rawline) === '') {
				continue;
			}
			if ($i <= $this->headerLineIndex) {
				continue;	// Skip preamble lines and the header row itself
			}

			$cols = str_getcsv($rawline, $this->delimiter);

			$line = array(
				'date_op' => null,
				'value_date' => null,
				'amount' => null,
				'description' => '',
				'reference' => '',
				'movement_type' => '',
				'counterparty_name' => '',
				'counterparty_account' => '',
				'raw_line' => mb_substr($rawline, 0, 2000),
			);

			foreach ($mapping as $field => $idx) {
				if (!isset($cols[$idx])) {
					continue;
				}
				$value = trim((string) $cols[$idx]);
				switch ($field) {
					case 'date':
						$line['date_op'] = $this->parseDate($value);
						break;
					case 'value_date':
						$line['value_date'] = $this->parseDate($value);
						if (empty($line['date_op'])) {
							$line['date_op'] = $line['value_date'];
						}
						break;
					case 'amount':
						$line['amount'] = $this->parseAmount($value);
						break;
					case 'description':
						$line['description'] = $value;
						break;
					case 'reference':
						$line['reference'] = $value;
						break;
					case 'movement_type':
						$line['movement_type'] = $value;
						break;
					case 'counterparty_name':
						$line['counterparty_name'] = $value;
						break;
					case 'counterparty_account':
						$line['counterparty_account'] = $value;
						break;
				}
			}

			if (empty($line['date_op']) || $line['amount'] === null) {
				continue;
			}

			$line['line_hash'] = $this->hashLine($line);
			$result[] = $line;
		}

		return $result;
	}

	/**
	 * Store parsed lines for an import, skipping duplicates already in the database.
	 *
	 * @param  int   $importId Import rowid
	 * @param  array $lines    Parsed lines
	 * @param  int   $fkAccount Dolibarr bank account id
	 * @return array array('inserted'=>int, 'duplicates'=>int, 'skipped'=>int)
	 */
	public function storeLines($importId, $lines, $fkAccount = 0)
	{
		$inserted = 0;
		$duplicates = 0;
		$skipped = 0;
		$now = date('Y-m-d H:i:s');

		foreach ($lines as $line) {
			if ($this->hashExists($line['line_hash'])) {
				$duplicates++;
				continue;
			}

			$sql = "INSERT INTO ".MAIN_DB_PREFIX."banksync_line";
			$sql .= " (entity, fk_import, fk_bank_account, line_hash, date_op, value_date, amount, description, reference,";
			$sql .= " movement_type, counterparty_name, counterparty_account, raw_line, status, datec)";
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
			$sql .= " '".$this->db->escape($line['raw_line'])."',";
			$sql .= " 'pending', '".$now."')";

			$resql = $this->db->query($sql);
			if ($resql) {
				$inserted++;
			} else {
				$skipped++;
			}
		}

		return array('inserted' => $inserted, 'duplicates' => $duplicates, 'skipped' => $skipped);
	}
}
