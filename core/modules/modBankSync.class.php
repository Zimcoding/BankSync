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

		$this->version = '1.0.1';

		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'banksync@banksync';

		$this->module_parts = array(
			'triggers' => 0,
			'hooks' => array('bank', 'main'),
			'models' => 0,
			'css' => array('/banksync/css/banksync.css'),
		);

		$this->dirs = array("/banksync/temp");

		$this->config_page_url = array("setup.php@banksync");

		$this->hidden = false;

		$this->langfiles = array("banksync");

		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->phpmin = array(5, 6);
		$this->need_dolibarr_version = array(11, -3);
		$this->lintjs = false;
		$this->isdbtransmanaged = 0;
		$this->warning_activation = false;

		$this->const = array(
			1 => array('BANKSYNC_TRANSFER_KEYWORDS', 'chaine', 'Wero, SumUp, Storting', 'Keywords identifying internal transfers', 0, 'current'),
			2 => array('BANKSYNC_DATE_TOLERANCE', 'chaine', '3', 'Days of tolerance when matching dates', 0, 'current'),
			3 => array('BANKSYNC_DEFAULT_ACCOUNT', 'chaine', '', 'Default Dolibarr bank account for new payments', 0, 'current'),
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

		$this->menu = 1;
		$this->menu_handler = 'auguria';
		$this->menus = array();
		$m = 0;

		$this->menus[$m++] = array(
			'type' => 'top',
			'titre' => 'MenuBankSync',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth"'),
			'menus' => 'all',
			'fk_menu' => '',
			'url' => '/custom/banksync/index.php',
			'target' => '',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync',
			'user' => 0,
			'perms' => '$user->rights->banksync->import->read',
			'enabled' => 'isModEnabled("banksync")',
			'position' => 100,
			'langs' => 'banksync',
		);

		// Left menu parent: required for the child entries below to be visible
		$this->menus[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSync',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync',
			'url' => '/custom/banksync/index.php',
			'langs' => 'banksync',
			'position' => 100,
			'perms' => '$user->rights->banksync->import->read',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank',
		);

		$this->menus[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncImports',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync',
			'url' => '/custom/banksync/index.php',
			'langs' => 'banksync',
			'position' => 101,
			'perms' => '$user->rights->banksync->import->read',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menus[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncImport',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_import',
			'url' => '/custom/banksync/import.php',
			'langs' => 'banksync',
			'position' => 102,
			'perms' => '$user->rights->banksync->import->write',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menus[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncDashboard',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_dashboard',
			'url' => '/custom/banksync/dashboard.php',
			'langs' => 'banksync',
			'position' => 103,
			'perms' => '$user->rights->banksync->import->read',
			'enabled' => 'isModEnabled("banksync")',
			'user' => 0,
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=banksync',
		);

		$this->menus[$m++] = array(
			'type' => 'left',
			'titre' => 'MenuBankSyncSetup',
			'mainmenu' => 'bank',
			'leftmenu' => 'banksync_setup',
			'url' => '/custom/banksync/admin/setup.php',
			'langs' => 'banksync',
			'position' => 104,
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

		$sql[] = "CREATE TABLE IF NOT EXISTS llx_banksync_import (
			rowid integer AUTO_INCREMENT PRIMARY KEY,
			ref varchar(30) NOT NULL,
			entity integer DEFAULT 1 NOT NULL,
			fk_bank_account integer,
			filename varchar(255),
			nb_lines integer DEFAULT 0,
			nb_verified integer DEFAULT 0,
			nb_suggested integer DEFAULT 0,
			nb_discrepancy integer DEFAULT 0,
			nb_transfer integer DEFAULT 0,
			nb_ignored integer DEFAULT 0,
			status varchar(16) DEFAULT 'draft',
			mapping text,
			date_import datetime,
			fk_user_creat integer,
			datec datetime,
			tms timestamp
		)ENGINE=innodb;";

		$sql[] = "CREATE TABLE IF NOT EXISTS llx_banksync_line (
			rowid integer AUTO_INCREMENT PRIMARY KEY,
			entity integer DEFAULT 1 NOT NULL,
			fk_import integer NOT NULL,
			fk_bank_account integer,
			line_hash varchar(64) NOT NULL,
			date_op date,
			value_date date,
			amount double(24,8) DEFAULT 0,
			currency varchar(3),
			description text,
			reference varchar(255),
			movement_type varchar(64),
			counterparty_name varchar(255),
			counterparty_account varchar(64),
			raw_line text,
			status varchar(16) DEFAULT 'pending',
			match_type varchar(16),
			match_id integer,
			match_label varchar(255),
			match_score real DEFAULT 0,
			transfer_pair integer,
			datec datetime,
			tms timestamp
		)ENGINE=innodb;";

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
