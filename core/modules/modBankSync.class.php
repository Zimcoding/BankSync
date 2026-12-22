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
 */

/**
 *  \file       htdocs/custom/banksync/core/modules/modBankSync.class.php
 *  \ingroup    banksync
 *  \brief      Description and activation file for module BankSync
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 *  Description and activation class for module BankSync
 */
class modBankSync extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;
		$this->numero = 503310;

		$this->family = "financial";
		$this->module_position = '60';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "BankSyncBankSyncDescription";
		$this->descriptionlong = "BankSyncBankSyncDescriptionLong";

		$this->editor_name = 'Zimcoding';
		$this->editor_url = 'https://github.com/Zimcoding';

		$this->version = '2.11.5';

		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'banksync@banksync';

		$this->module_parts = array(
			'triggers' => 0,
			'hooks' => array('bank', 'main', 'banktransactionlist', 'emailcollectorcard', 'emailcollector', 'bankline', 'paymentcard'),
			'models' => 0,
			'css' => array('/banksync/css/banksync.css'),
		);

		$this->dirs = array("/banksync/temp");

		$this->config_page_url = array("setup.php@banksync");

		$this->hidden = false;

		$this->langfiles = array("banksync@banksync");

		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->phpmin = array(7, 1);
		$this->need_dolibarr_version = array(20, 0);	// hasRight(), GETPOSTINT(); tested for 22, written for 23-25 too
		$this->lintjs = false;
		$this->isdbtransmanaged = 0;
		$this->warning_activation = false;

		$this->const = array(
			1 => array('BANKSYNC_TRANSFER_KEYWORDS', 'chaine', 'Wero, SumUp, Storting', 'Keywords identifying internal transfers', 0, 'current'),
			2 => array('BANKSYNC_DATE_TOLERANCE', 'chaine', '3', 'Days of tolerance when matching dates', 0, 'current'),
			3 => array('BANKSYNC_DEFAULT_ACCOUNT', 'chaine', '', 'Default Dolibarr bank account for new payments', 0, 'current'),
			4 => array('BANKSYNC_PAYMENT_MODE', 'chaine', 'VIR', 'Payment mode code used for payments created by BankSync (VIR, CHQ, CB, ...)', 0, 'current'),
		);

		if (!isset($conf->banksync) || !isset($conf->banksync->enabled)) {
			$conf->banksync = new stdClass();
			$conf->banksync->enabled = 0;
		}

		$this->tabs = array();

		$this->dictionaries = array();

		$this->boxes = array();

		$this->cronjobs = array();

		$this->rights_class = 'banksync';

		$this->rights = array();
		$r = 0;

		$this->rights[$r][0] = 503311;
		$this->rights[$r][1] = 'Read bank statement imports (BankSync)';
		$this->rights[$r][4] = 'import';
		$this->rights[$r][5] = 'read';
		$r++;

		$this->rights[$r][0] = 503312;
		$this->rights[$r][1] = 'Create/update bank statement imports (BankSync)';
		$this->rights[$r][4] = 'import';
		$this->rights[$r][5] = 'write';
		$r++;

		$this->rights[$r][0] = 503313;
		$this->rights[$r][1] = 'Delete bank statement imports (BankSync)';
		$this->rights[$r][4] = 'import';
		$this->rights[$r][5] = 'delete';
		$r++;

		$this->menu = array();	// List of menus to add (read by insert_menus() at module activation)
		$m = 0;

		// Left menu parent (no top-menu tab is added on purpose)
		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSync',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync',
			'url' => '/banksync/index.php',
			'langs' => 'banksync@banksync',
			'position' => 100,
			'perms' => '$user->hasRight("banksync", "import", "read")',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank',
		);

		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncImports',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync',
			'url' => '/banksync/index.php',
			'langs' => 'banksync@banksync',
			'position' => 101,
			'perms' => '$user->hasRight("banksync", "import", "read")',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'BankSyncCompareTitle',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_compare',
			'url' => '/banksync/compare.php',
			'langs' => 'banksync@banksync',
			'position' => 102,
			'perms' => '$user->hasRight("banksync", "import", "read")',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncImport',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_import',
			'url' => '/banksync/import.php',
			'langs' => 'banksync@banksync',
			'position' => 103,
			'perms' => '$user->hasRight("banksync", "import", "write")',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncDashboard',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_dashboard',
			'url' => '/banksync/dashboard.php',
			'langs' => 'banksync@banksync',
			'position' => 104,
			'perms' => '$user->hasRight("banksync", "import", "read")',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menu[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncSetup',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_setup',
			'url' => '/banksync/admin/setup.php',
			'langs' => 'banksync@banksync',
			'position' => 105,
			'perms' => '$user->admin',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->exports = array();
		$this->import = array();
		$this->hooks = array('main');
	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param string $options Options when enabling module
	 * @return int
	 */
	public function init($options = '')
	{
		global $conf;

		$sql = array();
		include_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

		// Tables and keys from sql/ (errors "already exists" are ignored on upgrade)
		$result = $this->_load_tables('/banksync/sql/');
		if ($result < 0) {
			return -1;
		}

		// Upgrade of installs before 1.8.0 (ignoreerror: the column may already exist)
		$sql[] = array('sql' => "ALTER TABLE ".MAIN_DB_PREFIX."banksync_import ADD COLUMN statement_ref varchar(50)", 'ignoreerror' => 1);
		$sql[] = array('sql' => "ALTER TABLE ".MAIN_DB_PREFIX."banksync_line ADD COLUMN fk_bank integer DEFAULT 0", 'ignoreerror' => 1);
		$sql[] = array('sql' => "ALTER TABLE ".MAIN_DB_PREFIX."banksync_line ADD COLUMN fk_account_transfer integer", 'ignoreerror' => 1);
		$sql[] = array('sql' => "ALTER TABLE ".MAIN_DB_PREFIX."banksync_line ADD COLUMN balance double(24,8)", 'ignoreerror' => 1);
		$sql[] = array('sql' => "ALTER TABLE ".MAIN_DB_PREFIX."banksync_line ADD INDEX idx_banksync_line_fk_bank (fk_bank)", 'ignoreerror' => 1);
		$sql[] = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET fk_bank = 0 WHERE fk_bank IS NULL";
		// Supplier invoices got their own match type (the ids of customer and supplier invoices overlap)
		$sql[] = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET match_type = 'invoice_supplier' WHERE match_type = 'invoice' AND match_label LIKE 'supplier\\_%'";
		// Lines paid by an older version: block a second payment (the bank line was not stored then)
		$sql[] = "UPDATE ".MAIN_DB_PREFIX."banksync_line SET fk_bank = -1 WHERE fk_bank = 0 AND status = 'verified' AND match_type = 'invoice' AND match_label LIKE 'payment\\_%'";

		// 2.0.0 saved the email collector operation as "banksync_coda", which the collector never runs (2.0.1)
		$sql[] = array('sql' => "UPDATE ".MAIN_DB_PREFIX."emailcollector_emailcollectoraction SET type = 'hookBankSyncCoda' WHERE type = 'banksync_coda'", 'ignoreerror' => 1);	// table missing when the Email Collector module was never enabled
		return $this->_init($sql, $options);
	}

	/**
	 * Function called when module is disabled.
	 *
	 * @param string $options Options when disabling module
	 * @return int
	 */
	public function remove($options = '')
	{
		$sql = array();

		return $this->_remove($sql, $options);
	}
}
