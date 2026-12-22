-- Copyright (C) 2026 Zimcoding
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

create table llx_banksync_line
(
  rowid                integer AUTO_INCREMENT PRIMARY KEY,
  entity               integer DEFAULT 1 NOT NULL,
  fk_import            integer NOT NULL,
  fk_bank_account      integer,
  line_hash            varchar(64) NOT NULL,
  date_op              date,
  value_date           date,
  amount               double(24,8) DEFAULT 0,
  currency             varchar(3),
  description          text,
  reference            varchar(255),
  movement_type        varchar(64),
  counterparty_name    varchar(255),
  counterparty_account varchar(64),
  raw_line             text,
  status               varchar(16) DEFAULT 'pending',
  match_type           varchar(16),
  match_id             integer,
  match_label          varchar(255),
  match_score          real DEFAULT 0,
  transfer_pair        integer,
  fk_bank              integer DEFAULT 0,          -- Dolibarr bank line booked or reconciled for this statement line
  fk_account_transfer  integer,                    -- own bank account detected as counterparty (internal transfer)
  balance              double(24,8),               -- running balance on the statement after this line (if the file has it)
  datec                datetime,
  tms                  timestamp
)ENGINE=innodb;
