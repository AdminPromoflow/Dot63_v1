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

**Download Excel** exports the current draft as `.xlsx`, including pending uploads. The file contains Summary, Variations, Items, Images, Quantities and Promotions sheets, plus a hidden options sheet. Product details are editable in Summary; each list is editable in its own sheet. Each entity sheet has 50 prepared rows for additions, dropdowns, filters and stable references. IDs, SKUs, references and file paths are protected. To sort a sheet in desktop Excel, its password-free sheet protection may need to be removed; keep the reference columns intact.

Use **Delete = Yes** to remove a record. Omitted rows are preserved. Deleting a variation branch requires marking its descendants and dependent records too; the web hierarchy editor does this together. Existing ordered variations cannot be deleted. Do not rename sheets or their column headings. Workbooks must originate from the same product; unrelated spreadsheets, formulas, macros and external image relationships are rejected.

For images, either enter an HTTP(S) image URL or use Excel's **Change Picture** on the image object in that row. Saved images are exported as small previews (up to 256 pixels and 64 KB each, with an 8 MB preview budget); unavailable previews use placeholders. Their original file links remain in the workbook, and importing an unchanged preview preserves the original image. Pending uploads retain their original bytes. Keep each object's name so the importer can identify its owner even after rows or pictures move. For a new image, choose the variation in one of the prepared rows and replace that row's placeholder. Arbitrarily pasted, unlinked pictures are rejected. Variation artwork/image uploads are also retained when downloading a draft, but these files are replaced through the web editor.

**Upload Excel** only loads a draft. It does not write product changes. Field-by-field comparison preserves newer server data when the workbook did not edit it and shows conflicts when both changed. Locally unsaved changes are also preserved or presented for review. Reimported additions reuse their IDs. Resolve conflicts, review the draft and click **Save changes**. If another session edits the product after loading, Save refuses to overwrite it; download the draft, reload, then import it to compare changes.

Limits: 5,000 total product records; 32 MB per workbook, subject to the PHP upload/post limits; 96 MB expanded workbook data and 1,500 ZIP parts; 8 MB and 25 megapixels per image. Large image collections should use links. Item names and descriptions retain the database's existing 50-character limit. Dates use `YYYY-MM-DD HH:MM:SS` or Excel date cells.

## Installation and checks

Run `php controller/config/migrations/install_product_excel.php` using the application's PHP executable. It adds missing delivery prerequisites, the image display flag and three additive tables: `product_excel_positions`, `product_excel_keys` and `product_excel_workbooks`. Existing commercial records are not rewritten. The fallback presentation order remains variation ID when no saved position exists.

`php tests/product_excel_integration.php` creates and removes its own temporary database. It tests atomic validation, ownership, hierarchy, shared promotions, approval requests without sending email, concurrency, Excel identity/conflict handling, embedded images and authenticated HTTP uploads/downloads. Use `--serve` to keep its isolated browser fixture running; Enter cleans it up.

`node tests/product_excel_ui.cjs` checks hierarchy layout and draft merging. With Playwright available, append the fixture URL to test the real browser's filters, hierarchy controls, editing, save errors, undo/redo, file download/import and mobile overflow. Existing pricing and supplier-sheet regression tests remain applicable.
