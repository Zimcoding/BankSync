# BankSync — Dolibarr bank statement reconciliation module

BankSync is a Dolibarr custom module that imports external bank statements
(CSV/TSV, e.g. Belgian KBC/Belfius exports like `example.csv`), matches them
against **open invoices**, **recorded payments** and **bank movements**,
detects **internal transfers** via a keyword library ("Transfer Library") and
lets you verify everything from one dashboard with a one-click **Update
Payment** action.

## Requirements

- Dolibarr 11 or higher (tested structure follows 14–20 module standards)
- Enabled modules: Banks & Cash; optional: Invoices, Supplier Invoices
- PHP 7.4+

## Installation

1. Copy the `banksync` folder to your Dolibarr custom directory:

   ```
   cp -r banksync /path/to/dolibarr/htdocs/custom/banksync
   ```

2. Log in as admin → **Home > Setup > Modules/Applications** → find
   **BankSync** in the *Financial* family → **Enable**.
   The database tables `llx_banksync_import` and `llx_banksync_line` are
   created automatically on activation.

3. Grant the new permissions to user groups:
   - *Read bank statement imports*
   - *Create/update bank statement imports*
   - *Delete bank statement imports*

4. Open the menu **Banks > BankSync > BankSync settings** and configure:
   - **Transfer Library keywords** (default: `Wero, SumUp, Storting`)
   - **Date tolerance** in days for automatic matching (default: 3)
   - **Default bank account** used for the "Update Payment" action

## Usage

1. **Import**: Banks > BankSync > *New import*. Upload the CSV/TSV file.
   BankSync auto-detects the delimiter (tab, `;`, `,`, `|`) and pre-maps the
   columns (Dutch/German/French/English header names recognized — the bundled
   `example.csv` maps automatically). Adjust the mapping, choose the target
   bank account and click **Import and analyze**.
2. **Analyze**: every line is classified automatically:
   - `Verified` — matches an existing bank movement, payment or invoice
   - `Suggested` — probable match, needs confirmation
   - `Discrepancy` — no counterpart found in Dolibarr
   - `Transfer` — Transfer Library keyword found; in/out movements are paired
   - Duplicate lines (same date, amount, counterparty, description) are
     skipped by hash, so a file can be re-imported safely.
3. **Verify**: open the **Sync dashboard**:
   - Ignore *Verified* lines (read-only).
   - Review *Suggested* and click **Update Payment** to create the payment and
     link it to the invoice (wrapped in a DB transaction).
   - Resolve *Discrepancies* by picking the invoice manually, or mark them as
     bank fees.
   - Check the *Payments not on statement* tab for Dolibarr payments missing
     from the statement (orphans).

## Testing with example.csv

`example.csv` in the repository root is a real-shaped Belgian TSV export
(`Uitvoeringsdatum`, `Mededeling`, `Bedrag`, …). Upload it as-is: the mapping
step will show the auto-detected columns; just pick the bank account.

## Structure

```
banksync/
├── admin/setup.php              Configuration page
├── class/banksyncparser.class.php   CSV/TSV parsing, mapping, dedup hashes
├── class/banksyncmatcher.class.php  Matching engine + orphan detection
├── core/modules/modBankSync.class.php  Module descriptor
├── css/banksync.css
├── import.php                   Upload + column mapping wizard
├── index.php                    List of imports
├── dashboard.php                Sync dashboard (verify / update / ignore)
├── img/                         Module icons
├── langs/                       en_US, nl_NL, de_DE, fr_FR
└── sql/                         Table definitions (also auto-created at activation)
```

## License

GPL-3.0-or-later, same as Dolibarr.
