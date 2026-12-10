# Disassembly and Assembly: faithful print-only workbook forms

These are two independent manual-level forms, opened in TDR after WO Box Title and WO Process Sheet. They do not create processes, modify work orders or replace the In-Process Check Sheet. The left group is WO Box Title, WO Process Sheet, Disassembly, Assembly, In-Process Check Sheet, followed by a gray divider and the remaining forms. WO Documents/PDF stays in Main.

## Discover and review

1. Locate the exact Disassembly and Assembly worksheets in the supplied XLS/XLSX. Names may vary: verify their headings and manual applicability, not a substring alone. If a workbook covers multiple manuals, select only the confirmed manual section. Record the source file SHA-256, exact sheet names and print ranges. Report missing/ambiguous sheets and wait for source/clarification only for that stage.
2. Preserve source files. Review merged cells, column widths, row heights, fonts, borders, wrapping, pictures, formulas/displayed values, hidden rows/columns, print areas, page breaks, repeated headings, margins, orientation, paper size and headers/footers.
3. Export only the selected worksheet/range to PDF using Excel's print export when available. Use a temporary workbook copy for export settings. Never save over the source. A LibreOffice or other renderer is acceptable only after visual comparison with the original print layout. Do not rebuild the table with generic HTML, CSV, Markdown or guessed dimensions.
4. Render and inspect **every** exported PDF page. Compare against the source print layout, including page count, row/column endings, borders, merged cells, all text and images. Reject clipped text, extra blank pages, altered pagination and missing glyphs. A successful conversion command is not sufficient evidence of fidelity.
5. Forms are reusable blank print templates. Do not silently copy a sample WO/S/N, completed results or signatures into a shared manual form; resolve those cells with the user before deployment. Do not invent current-WO overlays or editable fields. The application serves the approved PDF bytes unchanged; changing a WO does not fill this static PDF.

## Prepare and install locally

The `manual:import-print-form` Artisan command accepts an already reviewed PDF, **not** an unreviewed automatic XLS conversion. It checks the exact source sheet, fingerprints the workbook/PDF and verifies the target manual number/library. It is blocked in the production environment. Run dry-run first:

```text
php artisan manual:import-print-form <manual-id> disassembly "<reviewed.pdf>" --workbook="<source.xls>" --sheet="<exact worksheet>" --manual-number="<exact AVIA number>" --lib="<library>"
```

After the review passes, repeat with `--apply`. Repeat separately using `assembly`. A changed existing form requires explicit reviewed `--replace`; an identical import is idempotent. Do not infer identity from P/N or neighboring manuals.

Exports live privately under `resources/manual-print-forms/<manual-id>/<kind>/`: content-addressed PDF revisions plus `current.json`. The manifest records version, manual ID/number/library, kind, PDF hash, workbook filename/hash and sheet. Previous PDF files remain intact; the current manifest selects the active manual template for all WOs using that manual. This is not a WO-specific frozen revision. If a WO must retain a historical print, use its existing Documents archive.

Never put these private PDFs or source workbooks in Git. The folder is ignored. Include `/resources` in the user's manual deployment and preserve existing exports for other manuals. No schema SQL is needed. Confirm matching manual IDs, numbers and library values on the target before handoff. Do not run an import or upload through production SSH.

## Verify and record

- Open both TDR paper buttons on a WO with the confirmed primary manual. Compare response PDF hashes with the reviewed exports and inspect pages in print preview at actual size. User printer scaling can still change physical size; do not claim a physical printer was tested if it was not.
- A missing export, changed identity, missing file or checksum mismatch must never fall back to a different manual. The application shows that the form is unavailable.
- Verify the neighboring WO forms and Main Documents remain accessible. On narrow screens the paper strip scrolls horizontally; no WO papers are hidden.
- Record each kind separately in the package report/ledger: source file/sheet/range, source and PDF hashes, page count, visual comparison, manual identity, local install and post-deployment read-only verification. Until source sheets have been supplied and checked, mark this stage pending. Preserve historical completion evidence for older packages; do not retroactively claim their print forms were imported.
