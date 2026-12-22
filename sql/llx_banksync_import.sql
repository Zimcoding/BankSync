-- Copyright (C) 2026 Zimcoding
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

create table llx_banksync_import
(
  rowid            integer AUTO_INCREMENT PRIMARY KEY,
  ref              varchar(30) NOT NULL,
  entity           integer DEFAULT 1 NOT NULL,
  fk_bank_account  integer,
  statement_ref    varchar(50),                   -- bank statement number used for the Dolibarr reconciliation
  filename         varchar(255),
  nb_lines         integer DEFAULT 0,
  nb_verified      integer DEFAULT 0,
  nb_suggested     integer DEFAULT 0,
  nb_discrepancy   integer DEFAULT 0,
  nb_transfer      integer DEFAULT 0,
  nb_ignored       integer DEFAULT 0,
  status           varchar(16) DEFAULT 'draft',
  mapping          text,
  date_import      datetime,
  fk_user_creat    integer,
  datec            datetime,
  tms              timestamp
)ENGINE=innodb;
