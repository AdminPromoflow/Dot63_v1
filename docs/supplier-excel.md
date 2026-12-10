# Supplier Excel views

For the separate product-wide **Excel** tab with all lists in one worksheet, see [Product Excel](product-excel.md).

Variations and Prices have two main tabs: **Current view** and **Excel**. Both edit the same in-memory draft. The interface, validation messages and workbook headings use British English. Existing supplier-entered names are kept as entered.

## Using the worksheet

- Edit cells, select whole rows, copy and paste tab-separated blocks, add rows, clear editable cells, and undo or redo pending changes. Shift-click selects a cell range; Tab and Enter move between cells.
- **Type**, **Parent**, **Price type** and **Surcharge type** have dropdowns. Parent choices exclude the current variation and its descendants.
- **Download Excel** exports the current draft as a protected `.xlsx` workbook. Use its 200 prepared empty rows for additions, then **Upload Excel** to review the result. The worksheet supports up to 5,000 rows and files up to 8 MB. Arbitrary workbooks, macros and formulas are unsupported.
- Uploading only changes the draft. Existing records are matched by protected references; repeated imports of new rows recognise their saved IDs. Records omitted from the workbook are preserved.
- Errors appear in **Errors and corrections** within Excel. Review the received value and proposal, edit it if needed, and accept the correction. Every issue must be resolved before **Save**.
- Deleting a variation previews all affected descendants and associated records. Confirmed deletions remain pending until **Save**. Default and variations used in orders cannot be deleted.
- **Save** validates again and commits the entire draft in one transaction, then reloads the page. Navigation with pending changes offers **Keep editing**, **Discard and continue**, or **Save and continue**.

## Protected and preserved data

IDs, SKUs, product/supplier ownership, file paths and workbook references are protected. Default also has a protected name, type and parent. File replacement continues through the existing form; auxiliary delivery options are preserved, with confirmation when editing the first option affects them. Files are not physically deleted by worksheet row deletion.

The server checks ownership, CSRF, protected values, valid types, parent cycles, numeric limits and concurrent edits. Workbook protection is a user aid; server validation also rejects tampered files. A stale draft cannot overwrite a newer save. Unchanged legacy rows, including blank prices, are preserved without rewriting them.

## Option prices and Pantone matching

**Price type** distinguishes the base price from additional charges. Set it in the Prices form or Excel tab, in **Settings!B2** of a downloaded Prices workbook, or in the **Price type** column of a Variations workbook. Importing a workbook keeps changes in the draft until **Save**. Previously downloaded templates remain importable and retain the current price type when that setting is absent.

| Option | Price type | Price (GBP) | Charge |
| --- | --- | --- | --- |
| Lanyard quantity tier | Base price per unit | 6.05 | Per lanyard |
| Safety Break (included) | Extra per unit | 0.00 | Included by default |
| Safety Break removal | Extra per unit | -0.04 | Deducted per lanyard |
| Pantone matching | Extra per design | 20.00 | Once per design/order line |

Use numeric prices without a currency symbol. Extras accept negative amounts with up to two decimal places; base prices remain non-negative. A negative option cannot be switched to a base price until its prices have been corrected. Delivery surcharges retain their existing rules.

For Pantone, create a Colour matching option group beneath each applicable material (for example, **Ribbed Polyester**), with a free Standard colour option and a Pantone matching option. Choose **Extra per design** for Pantone and enter one price row with minimum quantity **1**, a blank maximum and price **20.00**. Repeat the same fee beneath the other applicable materials. The configurator shows only the selected material's options and clears that branch's extras when the material changes. A per-design option never replaces the lanyard's base price.

One order line represents one design. For separate designs, add separate lines; changing the number of lanyards in a line does not multiply the fee. A free included option is preferred to a discount when choosing defaults.

The existing extras summary shows unit/design rates, their quantities and the combined extras subtotal. PDF estimates, cart quantities and checkout use the same distinction. For 100 lanyards at £6.05 with Safety Break removal and Pantone, the subtotal is **£621.00**: £605.00 − £4.00 + £20.00. At 200 units it is **£1,222.00**. These examples exclude delivery and promotions.

No database migration is required for the new price type with the repository's existing signed price column and `VARCHAR` price-display mode. Deploy the PHP models/controllers and shared JavaScript/templates together. Existing Pantone rows must be configured as **Extra per design**; old rows are not automatically reclassified by name.

## Installation

Run once for each deployment database:

```sh
/Applications/XAMPP/xamppfiles/bin/php controller/config/migrations/install_supplier_excel.php
```

The installer adds missing delivery columns and creates `supplier_sheet_keys` and `supplier_sheet_workbooks`. It is repeatable and keeps existing data. The tables retain the references needed for future reimports; do not purge them without defining a workbook expiry policy. PHP requires PDO MySQL, ZipArchive, DOM and mbstring.

The shared client is in `view/global/supplier_sheet/`. The authenticated controller is `controller/products/supplier_sheet.php`; batch validation and XLSX interchange are in `model/supplier_sheet.php` and `model/supplier_workbook.php`. The legacy price endpoint also preserves IDs rather than replacing all rows.

## Verification

```sh
node tests/supplier_excel_ui.cjs
node tests/delivery_price_ui.cjs
/Applications/XAMPP/xamppfiles/bin/php tests/supplier_excel_integration.php
/Applications/XAMPP/xamppfiles/bin/php tests/option_pricing_integration.php
node tests/option_pricing_math.mjs
node tests/option_pricing_ui.cjs
```

The integration test creates and removes its own temporary database; it requires local test database creation privileges. `--serve` keeps an authenticated local fixture running for browser checks until Enter is pressed. Never use that fixture router as an application deployment route.

Verified: shared form/grid editing, parent/type dropdowns, selection, block paste, undo/redo with attachments, navigation, error approval, protected XLSX download and upload, manual save/reload, repeat import, ownership/CSRF, transactional validation, stable IDs, concurrency checks and cascading deletion. The generated workbook was also read independently with openpyxl.
