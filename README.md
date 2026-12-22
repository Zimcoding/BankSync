# BankSync — Dolibarr bank statement reconciliation module

BankSync is a Dolibarr custom module that imports external bank statements
(CSV/TSV, e.g. Belgian KBC/Belfius exports), matches them against **open
invoices**, **recorded payments** and **bank movements**, detects **internal
transfers** via a keyword library ("Transfer Library") and lets you verify
everything from one dashboard with a one-click **Update Payment** action.

The repository root **is** the module directory — this whole repository is
meant to live at `htdocs/custom/banksync` inside a Dolibarr installation.

## Requirements

- Dolibarr 11 or higher (tested structure follows 14–20 module standards)
- Enabled modules: Banks & Cash; optional: Invoices, Supplier Invoices
- PHP 7.4+

## Installation

1. Place this repository in your Dolibarr custom directory:

   ```
   git clone https://github.com/Zimcoding/BankSync /path/to/dolibarr/htdocs/custom/banksync
   ```

   **If you download the ZIP from GitHub**: it extracts to a folder named
   `BankSync-main`. Rename that folder to exactly `banksync` (lowercase) and
   place it in `htdocs/custom/` — the module directory name must be
   lowercase `banksync` for URLs and paths to work.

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
   - **Payment mode for created payments** (default: `VIR` = bank transfer;
     other codes such as `CHQ`, `CB`, `LIQ` — must exist under
     *Setup > Payment types*, otherwise the payment is not created and a clear
     error is shown)

## Usage

1. **Import**: Banks > BankSync > *New import*. Upload the CSV/TSV file
   exported by your bank. BankSync auto-detects the delimiter (tab, `;`,
   `,`, `|`) and pre-maps the columns (Dutch/German/French/English header
   names recognized — e.g. a Belgian KBC export with *Uitvoeringsdatum*,
   *Mededeling*, *Bedrag*, *Tegenpartij naam* maps automatically). Adjust the
   mapping, choose the target bank account and click **Import and analyze**.

   Preamble lines before the header row (account holder, IBAN, statement
   period, opening balance, ...) are detected and skipped automatically —
   the header is the line that best matches known column labels. Footer
   lines (closing balance, totals) without a valid date + amount are
   ignored. **Multiline fields** (a message/communication that continues on
   the next physical CSV line, inside quotes) are joined back into one
   movement, line breaks preserved.
2. **Analyze**: every line is classified automatically:
   - `Verified` — matches an existing bank movement, payment or invoice
   - `Suggested` — probable match, needs confirmation
   - `Discrepancy` — no counterpart found in Dolibarr
   - `Transfer` — Transfer Library keyword found; in/out movements are paired
   - Duplicate lines (same date, amount, counterparty, description) are
     skipped by hash, so a file can be re-imported safely.
3. **Verify**: open the **Sync dashboard**:
   - *Verified* lines that match an existing **bank movement or payment** need
     no action. Verified lines that match an **open invoice** have no payment
     in Dolibarr yet — click **Update Payment** to create the payment, link
     it to the invoice and mark the invoice **paid** (when the remaining
     amount is covered).
   - Review *Suggested* and click **Update Payment** to create the payment and
     link it to the invoice (wrapped in a DB transaction). Hover a button for
     a tooltip; an info block on top of the dashboard explains every action.
   - **Update Payment** = creates the Dolibarr payment (with the configured
     payment mode), records it on the selected bank account, links it to the
     invoice and marks the invoice **paid** when fully covered. A success
     message shows the payment ref, invoice ref, amount, bank account and
     whether the invoice was set to paid.
   - **Confirm match** = only moves the line to *Verified*; no payment is
     created and the invoice is not changed.
   - Resolve *Discrepancies* by picking the invoice manually, or mark them as
     bank fees.
   - **Transfers** get a dedicated comparison list built with the standard
     Dolibarr list machinery: sortable columns, a filter row (free-text
     search, amount search, paired/unpaired/linked/unlinked), a column
     chooser, pagination and **mass actions** (select lines with the
     checkboxes, then *Verify selected* or *Ignore selected*). The mass
     action select is always visible, and the **column chooser applies
     immediately** (the list reloads as soon as a column is ticked). Paired Out/In
     movements are kept next to each other by the default sort, and next to
     every statement line is the linked Dolibarr document with its **amount**,
     **thirdparty** and **note**. The note column also shows the bank account
     of the movement and the real linked records of the bank line (from
     `llx_bank_url`, e.g. the actual payment), with core labels such as
     `(CustomerInvoicePayment)` translated. Similarities are highlighted
     (shared name tokens are bolded, plus badges for matching amounts, date
     distance and name similarity). Transfers keep the closest Dolibarr
     document link found by the matcher, and you can attach an invoice
     manually for comparison — the invoice picker is a **searchable combobox**
     (type a ref, name or amount to find it, even with hundreds of invoices).
     **Verify transfer** only
     marks the line as reviewed — no payment is created. Every transfer row
     shows a **From → To** summary: the transferred **amount**, where the
     money comes from and where it goes (bank account ↔ counterparty with
     IBAN) and the linked **note** (the Dolibarr document note, or the
     statement communication). The state filter also offers **Verified
     transfers**: an overview of the transfers already verified for the bank
     account, each marked with a green checkmark.
   - The **Open invoices** tab lists every open customer and supplier invoice
     (with its remaining amount) together with the bank lines of this import
     that could pay it: lines whose amount matches the remaining amount are
     shown as candidates with a one-click **Link payment** button (creates
     the payment, links it to the bank account and marks the invoice paid
     when fully covered). If no amount matches, any other line can be linked
     from a dropdown (also a searchable combobox). The tab is a standard
     Dolibarr list too (sorting, filters, column chooser, pagination, records
     per page) with extra filters: customer/supplier, **remaining amount** and
     **only invoices with/without a possible payment**. The tab shows the
     total number of open invoices. It also has a checkbox column with an
     always-visible mass action: select invoices and pick **Link payment** to
     pay each one from its unique matching bank line (invoices without
     exactly one candidate are skipped with a warning).
   - On both lists the **column chooser applies immediately**: the page
     reloads with the new column set (the choice is stored per user and page,
     as in the core lists). The **records-per-page selector** also navigates
     directly (same mechanism as the pagination links), so changing the
     number of elements per page works on both lists.
   - The dashboard tab badges (Verified/Suggested/... counts) are recomputed
     at every page load, so they always reflect the real lines.
   - In the **Possible matches** list (and the Verified/Discrepancy lists),
     the **Match column** contains a quick verification overview: **From →
     To** (bank account with its IBAN ↔ counterparty), the transferred
     **amount** and the **note**, so every match can be checked at a glance.
     When the line is matched to a Dolibarr document, the overview shows
     **exclusively Dolibarr data**: the third party of the invoice/payment
     (or the account of a matched bank movement), the **document amount**
     and the **document note** (payment note, invoice reference or bank
     label). There is **no CSV fallback**: unmatched lines simply show no
     overview, so the bank data stays on the left (Tegenpartij column) and
     the Dolibarr data on the right, ready to be compared.
   - **Re-analyze keeps your decisions**: lines you verified manually are
     never re-classified or demoted by a re-analysis. Clear name matches
     against an invoice (identical counterparty name) now score high enough
     (≥ 85%) to be auto-verified even when the payment date falls outside
     the tight date window. Bank movements created by BankSync itself
     ("BankSync <ref>" labels) are never used as match candidates, so they
     cannot shadow real matches.
   - In the standard Dolibarr **transaction list** (Mutatieoverzicht) a
     **BankSync column** shows a green checkmark on every bank entry that was
     verified through BankSync.
   - Bank menu labels are always translated correctly on BankSync pages (the
     core `banks` language file is loaded directly).
   - Check the *Payments not on statement* tab for Dolibarr payments missing
     from the statement (orphans). Cash payments are excluded: they never
     touch a bank account, so they are neither orphans of a statement nor
     match candidates for bank lines.
   - All dashboard tabs, action handlers (verify, update payment, link
     payment, ignore, re-analyze) and the column chooser work again: the
     white pages reported on 2.11.4 were caused by helper functions that
     were only declared conditionally (`function_exists` guards) *after*
     their first call, so PHP hit a fatal "Call to undefined function" on
     every dashboard load. The declarations are unconditional again.
   - The *To link* tab works again: `unmatched.php` is part of the module
     now. It lists the lines of the statement (or of all statements when
     opened from the menu) that are not booked or ignored yet, with a line
     detail view to link an existing Dolibarr bank entry (and reconcile it),
     confirm the suggestion, book an internal transfer or ignore.
   - The Match column of *Possible matches* shows the document number(s)
     behind the match: the invoice of a matched payment and, for a match on
     an existing bank movement, the invoice number and third party resolved
     through that movement's payment link (instead of just "#rowid").

## Structure

```
/                           module directory (htdocs/custom/banksync)
├── admin/setup.php         Configuration page
├── class/banksyncparser.class.php   CSV/TSV parsing, mapping, dedup hashes
├── class/banksyncmatcher.class.php  Matching engine + orphan detection
├── core/modules/modBankSync.class.php  Module descriptor
├── css/banksync.css
├── import.php              Upload + column mapping wizard
├── index.php               List of imports
├── dashboard.php           Sync dashboard (verify / update / ignore)
├── unmatched.php           To link: unbooked lines + link to existing entries
├── img/                    Module icons
├── langs/                  en_US, nl_NL, de_DE, fr_FR
└── sql/                    Table definitions (also auto-created at activation)
```

## License

GPL-3.0-or-later, same as Dolibarr.
