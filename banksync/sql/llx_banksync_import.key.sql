-- Copyright (C) 2026 Zimcoding
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

ALTER TABLE llx_banksync_import ADD UNIQUE INDEX uk_banksync_import_ref (ref, entity);
ALTER TABLE llx_banksync_import ADD INDEX idx_banksync_import_account (fk_bank_account);
ALTER TABLE llx_banksync_import ADD INDEX idx_banksync_import_user (fk_user_creat);
