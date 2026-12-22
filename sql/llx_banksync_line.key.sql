-- Copyright (C) 2026 Zimcoding
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.

ALTER TABLE llx_banksync_line ADD UNIQUE INDEX uk_banksync_line_hash (entity, line_hash);
ALTER TABLE llx_banksync_line ADD INDEX idx_banksync_line_import (fk_import);
ALTER TABLE llx_banksync_line ADD INDEX idx_banksync_line_status (status, entity);
ALTER TABLE llx_banksync_line ADD INDEX idx_banksync_line_date (date_op);
ALTER TABLE llx_banksync_line ADD INDEX idx_banksync_line_pair (transfer_pair);
ALTER TABLE llx_banksync_line ADD INDEX idx_banksync_line_fk_bank (fk_bank);
