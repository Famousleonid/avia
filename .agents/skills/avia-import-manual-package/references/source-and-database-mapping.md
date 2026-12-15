# AVIA manual package source and database mapping

## Required inputs

- A source directory.
- One exact AVIA manual identifier beginning with `NN-NN-NN`; it may include a variant/manufacturer suffix such as `32-21-04 Goodrich`.
- Numbered scanned IPL PDFs: `1.pdf`, `2.pdf`, .... Use the FIG printed in the table; the numeric filename is only the package ordering key and may omit a suffix such as `A`.
- One standard process workbook in `.xls` or `.xlsx` format.

Generated per-FIG CSVs use:

```text
ipl_num,part_number,assy_part_number,name,assy_ipl_num,units_assy
```

The CSV/PDF result is canonical for the basic component identity. The workbook supplies process membership and service bulletins; it does not silently replace a conflicting Parts PN.

## PDF/IPL interpretation

- A FIG PDF may contain duplicate scans of the same printed page. Identify duplicates from the printed page number and table content, not merely from the PDF page index. If exactly one duplicate is visibly crossed out, exclude that entire crossed-out copy and extract only the uncrossed copy. Record the ignored PDF page in the audit. If both copies are uncrossed, both are crossed out, or their active content differs, treat the duplicate as unresolved and ask the user which version is authoritative.
- `ipl_num = <FIG>-<ITEM>`; keep suffix letters (`1-30A`, `10-91A`).
- Normalize Unicode dash/minus characters to ASCII `-`.
- Required fields are `ipl_num`, `part_number`, and `name`.
- Always populate `units_assy` using the quantity normalization rule below, not the raw letter code.
- Ignore column headings, page metadata, applicability text, SB pre/post notes, supersession notes, `ATTACHING PARTS`, and `ITEM NOT ILLUSTRATED` markers.
- The leading rows in each FIG commonly describe the complete assembly/configuration variants and are not detail Parts. In the known template the detail list normally starts at item 10. Verify visually rather than applying a numeric-only rule.
- Watermarks cross cells and make OCR substitutions likely. All uncertain PN/item/quantity tokens need visual confirmation.

### Temporary revision overlays and repeated NDT numbers (03/Dec/2026)

- When base IPL and temporary revisions change the same IPL identity, obtain the package-specific revision priority explicitly. Overlay only the rows actually listed in the approved newer revision; retain untouched base rows. Record source page/revision for each canonical row, exclude visibly crossed-out copies, and never duplicate an IPL merely because it appears in several revisions. A priority approved for one manual is not a universal priority for other packages.
- Numbered NDT sheets can assign the same process number to different specifications for the same component. A matching number alone does not establish process identity. Audit this collision before import and obtain an explicit specification decision; never silently combine, substitute or renumber it. The current STD unique key is `(manual_id, component_id, std)`; multiple source rows do not authorize duplicate STD rows.

### Compact unit EFF codes (confirmed 04/Dec/2026)

When an explicit PDF unit-configuration table defines single-letter codes A–H, a compact applicability cell such as `AE` means codes A and E. Preserve the raw cell in evidence and store a delimiter-separated value such as `A, E` for the existing runtime EFF matcher. Verify every unit configuration through both FIG branch resolution and EFF matching. Do not split arbitrary multi-character codes: numeric/parent codes such as `10A` have a different meaning. Keep any missing existing Unit EFF correction separate, explicitly approved and guarded against its previous value, preserving the Unit ID.

## IPL quantity normalization (confirmed 17/Sep/2026)

- Read the quantity for each IPL row. Retain numeric quantities (for example `2` → `2`, `12` → `12`); do not default all rows to one.
- A blank value or a value containing letters, including `AR`, `RF`, `REF`, becomes `1` in imported Parts and generated SQL. This supersedes the former instruction to store `AR`/`RF` literally.
- Keep the original token in the extraction/audit evidence. Visually resolve uncertain OCR before normalization; punctuation-only or ambiguous numeric expressions are review issues, not guessed quantities.
- `scripts/ipl_quantity.php` implements normalization for the analyzer. Decimal comma is normalized to a dot. The same rule applies to source quantities used for direct/nested ASSY members, without confusing per-parent quantities with workorder totals.
- Include `units_assy` in new-row SQL and in the reviewed quantity-update plan for matching existing IPL/P/N rows, preserving component IDs. Verify expected quantities in the post-import SELECT audit. This rule does not authorize a retroactive bulk change or rewriting previous handoff SQL.

## Workbook mapping

### Bushing classification and flag exclusion (20/Oct/2026)

- Classify Parts before mapping process flags. Set `is_bush=1` for a detail explicitly identified as BUSH/BUSHING in the reviewed PDF, even without oversize variants. Record page, IPL, P/N and nomenclature evidence. Also mark every member of a confirmed bushing Original/Oversize family.
- Do not infer a bushing from shape, P/N pattern, adjacent rows or a BUSH worksheet alone. Bearing, sleeve, spacer, insert and parent ASSY require explicit PDF evidence or a confirmed bushing-family relationship; ambiguous terminology needs review.
- For Original/Oversize families, `bush_ipl_num` points to the original IPL on every member, including the original. Do not invent a repair family/original reference for a standalone bushing.
- User rule: `is_bush=1` requires **`ndt_list=0` and `cad_list=0`**, including when the XLS lists that part on NDT/CAD/BUSH sheets. Preserve the source process evidence; this flag exclusion does not mean the physical treatment is unnecessary.
- In the scoped import/reconciliation, clear conflicting existing NDT/CAD flags with guarded old-value checks and report affected IDs/IPLs. This explicit exclusion overrides additive flag preservation. Do not bulk-rewrite unrelated manuals or overwrite a previously delivered SQL version.
- Required pre/postflight invariant: zero components with `is_bush=1 AND (ndt_list=1 OR cad_list=1)`.

### Required STD NDT / STD CAD stage (20/Oct/2026)

- Import the actual XLS/XLSX processes into the manual's **STD NDT and STD CAD**, not merely component checkboxes. Include relevant NDT/CAD variants and BUSH sheets in source review.
- Reuse approved IPL/P/N mappings and exclusions. Retain sheet, row, raw process cell, resolved process and target IPL evidence. Read legends, merged ranges and section boundaries; inherit a shared process only within its evidenced range. Never carry a value through unrelated sections or default a missing process to `1`.
- NDT retains the source process number(s) and the header specification associated with each number. CAD retains the source process/specification text and meaningful line breaks. Do not substitute a convenient existing process.
- Reconcile `process_names`, `processes` and `manual_processes` links against current application picklists. Reuse exact matching definitions and add missing source-supported definitions/links in the guarded plan. Preserve unrelated definitions; do not change a shared process merely to fit this manual.
- Shared catalogue processes may have duplicate exact name/text definitions with different historical IDs. Preserve a manual's existing association by its actual joined definition; do not declare it missing merely because it does not reference `MIN(processes.id)`. Reuse existing supported links and never rewrite global definitions to consolidate them during a package import.
- Map `std_processes` by manual/component and `std='ndt'` or `std='cad'`. The `process` field stores the selected **number/text, not `processes.id`**. Validate against `StdProcess::processPicklistValuesForManual()` and current controller/service behavior.
- Check source text length through the complete storage/edit/WO path. Never truncate a long specification to fit a column. For deployments still using VARCHAR255, manual32-10-15 required `2026_10_20_150000_expand_std_process_values.php` (STD and WO process VARCHAR1000; catalogue TEXT) and input validation max1000. Hand off widening separately from transactional data SQL because DDL commits independently; verify the actual deployed schema.
- Confirmed20/Oct/2026: exclude `is_bush=1` from both component NDT/CAD flags **and STD NDT/CAD rows**. Keep the XLS source process evidence for the separate BUSH workflow; do not create ordinary STD rows that the application's flag synchronization would remove. A BUSH sheet alone does not classify every listed detail as a bushing: a PDF Sleeve with `is_bush=0` remains eligible.
- Read STD quantity/applicability from the workbook and reconcile with IPL quantities. Audit material differences rather than copying sample quantities blindly. Exclude sample WO identity, results, signatures and stamps.
- Snapshot existing definitions, links and STD rows read-only; preserve IDs/unrelated rows and guard conflicts. Make the import repeatable without duplicate definitions, links or rows. Include STD rows and process definitions/links in production SQL and SELECT-only verification.
- Completion requires exact source-to-STD process/quantity/applicability checks, bushing flag exclusion, local raw-SQL/repeat tests, and verification of the manual STD NDT/CAD controller output. Flag totals alone do not prove this stage complete.

If the user explicitly leaves one STD unfinished rather than renumbering conflicting NDT specifications, retain the original number/specification in a separate deferred artifact and keep the manual `partial`; deferred is not N/A or completed. `StdProcess::syncFromComponentFlagsForManualStd()` automatically creates a default STD for a true component flag, including when opening the STD tab. Therefore preserve an existing false flag (or use false for a new Part) for that explicitly deferred operation so it cannot appear assigned by lazy synchronization. Do not clear an existing true flag or delete an existing STD implicitly: an unexpected target flag/row must block the conditional import for reconciliation. Test the actual sync/controller path and keep the other approved stages importable. Confirmed04/Dec/2026, Library59/5-115A/17014-7, user rejected NDT-2 and deferred source NDT-1 with AMS2442.

Sheet matching is case-insensitive after trimming whitespace.

| Workbook source | Match rule | AVIA target |
|---|---|---|
| `LLP` | normalized PN plus compatible part name | `components.log_card = true` |
| `NDT`, `NDT (n)`, `NDT BUSHINGS` | IPL, confirm PN and bushing classification | `components.ndt_list = true` only for non-bushings; STD NDT as above |
| `CAD`, `CAD BUSHINGS`/legacy typo `CAD BUHSINGS`, `CAD AIRCO`, and relevant numbered CAD variants | IPL, confirm PN and bushing classification | `components.cad_list = true` only for non-bushings; STD CAD as above |
| `PAINT (2)` or `PAINT` | IPL, then confirm PN | `components.paint_list = true` |
| `PRL`, `PRL<n>` containing the requested base manual | FIG + ITEM, confirm PN, and CODE exactly `KIT` | `components.kit = true` |
| `SB` | one bulletin row | `manual_service_bulletins` |
| `IN PROCESS CHECK SHEET` | reviewed manual-specific tasks, stages, references and blank stamp slots | `manual_in_process_check_sheets` — see [in-process-check-sheet.md](in-process-check-sheet.md) |

Do not set KIT for PRL `RECOMMENDED` rows without CODE `KIT`. Do not use PRL section membership alone.

### PRL KIT explicit-cell rule (confirmed 21/Sep/2026)

- Set a new `components.kit = true` only when that PRL row's actual CODE cell explicitly contains `KIT` (trim whitespace and compare case-insensitively).
- A blank CODE, including the commonly blank cells at the end of PRL, means no KIT assignment from this row. Any other code also gives no KIT assignment. Never carry `KIT` down from a previous row; only FIG has the carry-down behavior described below.
- Never invent `KIT` in intermediate extracts, remapping decisions or generated SQL based on a part's name, position in PRL, a neighboring row, customary replacement practice, or membership in an ASSY/KIT group. An approved IPL/P/N remap does not change the source CODE.
- Retain the actual CODE cell/sheet/row as audit evidence for every newly enabled KIT flag. New Parts with blank CODE remain unchecked unless another correctly matched source PRL row explicitly supplies `KIT` for that same part.
- Existing true flags remain subject to the preserve-existing rule: report any existing KIT mark not supported by the current PRL separately, not as a new source-supported mark. Clearing old flags requires a scoped reconciliation decision; this rule update alone does not authorize retroactive database or handoff-SQL changes.

The standard NDT/CAD/Paint rows use IPL in column A, PN in column C, and description in column G (older variants may use I). Cells may contain newline-separated IPLs/PNs. Numeric slash-separated IPL lists such as `1-20/21` expand to `1-20` and `1-21` before FIG carry-down and P/N pairing; do not silently skip that source row (confirmed03/Dec/2026, Library43 NDT row25). One declared base IPL with several P/N values is valid when the P/N values uniquely resolve to letter-suffixed alternatives of that base item. Otherwise counts must be either one PN shared by all IPLs or one PN per IPL; report any remaining structural conflict. A blank FIG carries down from the most recent explicit FIG. If a secondary process sheet starts with bare item numbers, resolve them only when item + PN uniquely identify a component. Do not treat an internal subcomponent sheet such as `NDT (Shimmy)` as the requested manual's Parts mapping unless it explicitly identifies the requested manual and its rows resolve to that manual's IPL components.

The standard PRL rows use FIG in A, ITEM in B, description in C, PN in D, quantity in E, and CODE in F. FIG carries down through blank cells. Pair newline-separated values by position. Ignore `ALT` helper rows as standalone IPLs. If counts cannot be paired unambiguously, report a conflict.

Library59 confirmed04/Dec/2026: `LLPL` is a recognized spelling of the LLP/Log Card sheet; if both LLP and LLPL exist, audit the ambiguity instead of choosing one. Stop extracting primary-member rows at the NOTES footer, whose manufacturer/SB prose is not a P/N list. In a process sheet consisting of bare item numbers, an inferred FIG from one item+P/N does not establish a carry-down context for later bare rows: resolve each independently unless the sheet explicitly supplies a FIG. The Library59 CAD list alternates115→FIG5,5→FIG6,100→FIG4,20A→FIG2. For multiline shorthand such as `17014-3/-7`, the reviewed Paint/LLPL plan must include both exact P/N variants; preserve a literal slash inside genuine P/Ns such as `M85052/2-6`.

The standard SB sheet uses columns:

1. Year Introduced
2. AC MFG Service Bulletin No.
3. OEM Service Bulletin No.
4. AWD No.
5. Identification Method
6. Description
7-9. reserved/template columns
10. Optional marker
11. Recommended marker
12. Mandatory marker

Requirement priority is Mandatory, Recommended, then Optional when more than one marker is present. Verify the actual workbook header before interpreting marker columns: 32-10-04 ELEB uses J=Rec., K=Opt., L=Mand (20/Oct/2026), reversing J/K from the common template. Map by the observed labels; record any generic analyzer positional mismatch and correct the reviewed SB artifact before SQL generation.

For SB identity, blank/placeholder AC values such as `N/A` do not identify a bulletin. Use the explicit OEM bulletin number as the fallback key, retain the source AC value, and audit duplicate/ambiguous OEM keys. For example, Library75 source SB rows6–17 contain12 distinct bulletins even though10 AC cells read `N/A`; never collapse them into one record.

## Matching and conflict rules

Normalize PN only for comparison: uppercase, collapse/remove whitespace, normalize dashes. Keep the original source PN for storage.

Normalize names only for matching: uppercase, collapse punctuation/space, and expand obvious template abbreviations (`ASSY` -> `ASSEMBLY`, `LWR` -> `LOWER`, `UPR` -> `UPPER`). Do not rewrite stored names based on fuzzy matching.

- Same IPL + same normalized PN: preserve the existing ID and unrelated basic fields; reconcile quantity against the normalized IPL quantity in the reviewed SQL plan.
- Same IPL + different normalized PN: user decision required.
- Same PN at another IPL: show as a move candidate, never move automatically.
- Workbook PN differs from canonical CSV PN: report both and use neither silently.
- Workbook-only IPL: user decision required (add, remap, or skip).
- Existing-only IPL: preserve unless the user explicitly approves a correction/removal.
- If correcting an existing IPL/PN, update the existing record rather than delete/recreate it.
- Never clear a true process flag because a new workbook omits it.

When the user requires approval of every difference in an already populated target (Library75/76,26/Nov/2026), first deliver a SELECT-only comparison of all managed Part fields, including existing IDs and old/source values. Identical existing Parts require no UPDATE or delete/recreate. Keep differences, retired/duplicate IPLs and existing-only rows unresolved until explicit decisions; do not treat a source-only or empty-local baseline as production approval. If production access is deferred, hold generation of the new target-specific importer until the actual target comparison is reviewed. Preserve prior versioned files as historical artifacts, clearly marking their target readiness.

## Production boundary

The saved production SSH identity is diagnostic/read-only. Allowed production comparison operations are read-only `SELECT`/metadata inspection. Do not execute imports, DB writes, Artisan mutations, file uploads, or deployment through SSH. Produce reviewed local results and handoff artifacts for the user.

Use `scripts/snapshot_manual.php` to serialize only the target manual's component and SB fields needed for reconciliation. Feed that snapshot to `scripts/analyze_sources.php --target-json=...`. Never copy `.env`, connection credentials, tokens, or unrelated rows into the snapshot.

## Landing-gear side codes

The main component shown in a manual's Components tab is a `units` row; individual Parts are `components` rows. Assign confirmed left/right applicability to `units.eff_code` and `components.eff_code` using exactly `L` and `R`. For Parts applicable to both sides, leave `eff_code` empty (use the schema/application empty representation, normally NULL). Do not store `L/R`, `LR`, `LH`, `RH` or raw IPL applicability lists as the new side value.

Determine the side from reviewed PDF LH/RH designations and applicability to known left/right parent configurations. Follow explicit parent applicability for internal details. Keep the original PDF EFF tokens in audit evidence separately. Blank or unclear applicability is not proof of a side: resolve it through the source or ask about a real ambiguity. Do not infer a side from a workbook filename, membership in an LH/RH package, or a dash-number parity convention from another manual. The odd/even final-dash rule approved for 32-10-01 ELEB is manual-specific unless independently established elsewhere.

Guard updates by the existing ID/P/N, preserve Units/Parts IDs and WO/history links, and limit side changes to reviewed rows. Verify both resulting WO views: a left Unit sees L and common Parts; a right Unit sees R and common Parts, including the linked-manual scope. A database value check alone does not establish that the deployed WO filter works.
