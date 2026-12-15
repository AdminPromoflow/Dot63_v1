# Product Excel tab

The **Excel** tab beside **Variations** edits the complete product in one worksheet. It is separate from the existing variation-only and price-only Excel views.

Product Details appear at the top, including name, description, descriptive tagline, category, group and status. Categories and groups come from the existing catalog; groups follow the selected category. Publication status still follows the existing approval workflow.

The left columns use the actual variation type names (for example Default, Material, Width and Clips). Parent labels appear once across their descendant blocks. Items, Images, Quantities and Promotions are independent lists on the right: their rows do **not** associate an item with the adjacent image or quantity. Each block belongs to its identified variation, including records owned directly by Default or an intermediate parent. The longest visible list determines the block height. Item names and descriptions are both editable.

- **Filters** selects options by hierarchy column; search also matches list contents. **Only variations**, section checkboxes and **Collapse/Expand tree** change visibility without changing data.
- Clicking a variation opens its hierarchy editor. Change its name/type, parent, sibling order, price type, artwork, image or delivery options. The editor can add list records owned by that variation. Default cannot be renamed, moved or deleted. Moving a parent carries its descendants; cycles and foreign-product parents are rejected.
- Saved sibling order is used by the customer and supplier previews. Existing free-option selection and signed-extra pricing rules remain in place.
- **Save changes** validates and saves all sections in one transaction. Errors leave the draft intact. Undo/redo includes pending uploads. Leaving with changes prompts before discarding them.
- Editing a shared promotion creates a variation-specific copy with a distinct code, displayed in the draft. Other variations retain the original promotion. Removing a promotion only removes that variation's link.

## Download and import

**Download Excel** exports the current draft as `.xlsx`, including pending uploads. The file contains Summary, Variations, Items, Images, Quantities and Promotions sheets, plus a hidden options sheet. Product details are editable in Summary; each list is editable in its own sheet. Each entity sheet starts with 50 prepared rows for additions, dropdowns, filters and stable references. This is not an import limit: remove the password-free sheet protection to append more rows, up to 5,000 total product records. Existing IDs, SKUs, references and file paths must stay unchanged.

For an appended row, enter a unique **Reference** such as `n:lanyard-51` or `n:price-1750`, and leave **ID** and **SKU** empty. The reference is `n:` followed by 1–72 letters, digits, underscores or hyphens. References must be unique within each sheet, including when compared without letter case. It does not have to be issued by the export. Keep it unchanged on subsequent imports so the same record is updated instead of added again. Reference is required; blank references and duplicates are rejected. To connect new rows, enter the variation reference in **Parent** or **Variation** (either `n:lanyard-51` or `Printed strap [n:lanyard-51]`). New rows can refer to variations later in the sheet. Existing exported workbooks also support these additions after the importer is updated.

### Delivery options and bulk updates

Both **Variations** and **Quantities** accept a JSON list in **Delivery options**. For 10 working days at +20% and 6 working days at +45%, use:

```json
[{"days":10,"value":20,"type":"percentage"},{"days":6,"value":45,"type":"percentage"}]
```

Use `20` for 20%, not `0.20` or `20%`. `amount` is a fixed GBP surcharge; `percentage` applies to the product and extras subtotal. Include the actual standard lead time as another option with `value: 0` if the product also offers standard delivery. For Copse Pop's single 25-working-day option at £0, use:

```json
[{"days":25,"value":0,"type":"amount"}]
```

Copy this cell down the required rows on **Variations** and **Quantities**, upload, review, then **Save changes**. A changed list replaces that row's previous options and synchronizes its individual delivery fields. The preview retains the configured working days, including free options. With **Delivery options** blank, the individual **Delivery days**, **Delivery surcharge** and **Surcharge type** columns define a single option (for example `25`, `0`, `Amount`). To remove a row's delivery configuration, clear **Delivery options**, **Delivery days** and **Delivery surcharge** together. `[]` explicitly clears an options list.

Only delivery days common to all configured selected variations and applicable quantity tiers are offered. Surcharges from those rows are added together. Put express surcharges on the print method once; other selected rows should have no delivery configuration or offer the same days at zero surcharge. A root containing only 25 days restricts the product to that standard option. Negative product extras such as a `-0.04` **Extra per unit** and `20` **Extra per design** remain in **Price**, separate from delivery surcharges.

Use **Delete = Yes** to remove a record. Omitted rows are preserved. Deleting a variation branch requires marking its descendants and dependent records too; the web hierarchy editor does this together. Existing ordered variations cannot be deleted. Do not rename sheets or their column headings. Workbooks must originate from the same product; unrelated spreadsheets, formulas, macros and external image relationships are rejected.

For images, either enter an HTTP(S) image URL or use Excel's **Change Picture** on the image object in that row. Saved images are exported as small previews (up to 256 pixels and 64 KB each, with an 8 MB preview budget); unavailable previews use placeholders. Their original file links remain in the workbook, and importing an unchanged preview preserves the original image. Pending uploads retain their original bytes. Keep each object's name so the importer can identify its owner even after rows or pictures move. For a new image, choose the variation in one of the prepared rows and replace that row's placeholder. Arbitrarily pasted, unlinked pictures are rejected. Variation artwork/image uploads are also retained when downloading a draft, but these files are replaced through the web editor.

**Upload Excel** only loads a draft. It does not write product changes. Field-by-field comparison preserves newer server data when the workbook did not edit it and shows conflicts when both changed. Locally unsaved changes are also preserved or presented for review. Reimported additions reuse their IDs. Resolve conflicts, review the draft and click **Save changes**. If another session edits the product after loading, Save refuses to overwrite it; download the draft, reload, then import it to compare changes.

Limits: 5,000 total product records; 32 MB per workbook, subject to the PHP upload/post limits; 96 MB expanded workbook data and 1,500 ZIP parts; 8 MB and 25 megapixels per image. Large image collections should use links. Item names and descriptions retain the database's existing 50-character limit. Dates use `YYYY-MM-DD HH:MM:SS` or Excel date cells.

## Installation and checks

Run `php controller/config/migrations/install_product_excel.php` using the application's PHP executable. It adds missing delivery prerequisites, the image display flag and three additive tables: `product_excel_positions`, `product_excel_keys` and `product_excel_workbooks`. Existing commercial records are not rewritten. The fallback presentation order remains variation ID when no saved position exists.

`php tests/product_excel_integration.php` creates and removes its own temporary database. It tests atomic validation, ownership, hierarchy, shared promotions, approval requests without sending email, concurrency, Excel identity/conflict handling, embedded images and authenticated HTTP uploads/downloads. Use `--serve` to keep its isolated browser fixture running; Enter cleans it up.

`node tests/product_excel_ui.cjs` checks hierarchy layout and draft merging. With Playwright available, append the fixture URL to test the real browser's filters, hierarchy controls, editing, save errors, undo/redo, file download/import and mobile overflow. Existing pricing and supplier-sheet regression tests remain applicable.
