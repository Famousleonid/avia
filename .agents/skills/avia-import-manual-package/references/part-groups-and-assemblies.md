# AVIA Part Groups and assembly composition

Read this reference when a manual-package task includes new Part Groups, assembly hierarchy, alternate P/N, Original/Oversize bushings, or SQL that creates these relationships.

## Component rows

- The PDF/IPL is canonical for IPL, P/N, name, quantity, indentation, and assembly membership.
- Keep every real orderable IPL row as a `components` row, including an ASSY row used as the selectable assembly option. Exclude only headings and configuration/title lines that are not orderable rows.
- Preserve existing component IDs. Restore a matching soft-deleted row instead of creating a replacement ID. Never silently replace a conflicting P/N.
- Import the numeric IPL quantity; a blank or letter-coded quantity (including `AR`/`RF`) becomes `1`, following `source-and-database-mapping.md`. Preserve the printed token in audit evidence. Do not infer quantity from how many times a part is referenced by parent assemblies.

## Whole-leg boundary

For a landing-gear package, do not create an ASSY group whose selectable assembly is the complete leg, and do not give that leg automatic coverage of its package Parts. The leg remains the main Unit in the manual Components tab (`units`); retain its ID and WO/history links. A root configuration/title row does not become a new Part merely to construct a whole-leg group. If an orderable top-level Part already exists or has another justified purpose, preserving that row does not authorize creating its whole-leg composition.

This restriction does not prohibit internal ASSY groups with a clearly established PDF composition. Apply normal applicability, quantities and ambiguity checks to them. Do not delete or dismantle existing whole-leg groups automatically: report them and prepare a separately reviewed change if needed.

## Reading the printed assembly hierarchy

- Use the PDF's printed indentation dots as hierarchy levels: a two-dot row belongs under the nearest preceding valid one-dot parent assembly; a one-dot row belongs under the appropriate enclosing assembly. Apply the same rule recursively for deeper levels.
- When indentation returns to a shallower level, close the previous deeper branch. Continue across page boundaries only when the figure/table continuation supports it.
- Establish the parent using the actual ASSY row, orderable P/N, table layout, and applicability/notes, not dots or OCR whitespace alone. Do not promote a plain detail into an ASSY merely because another row appears more indented.
- Keep alternate configurations and applicability branches distinct. Ambiguous dots, missing parents, or conflicting quantities require visual verification and, if still unresolved, a question to the user.
- Build lower-level ASSY and bushing/alternative families first, then nest them in the higher-level ASSY. Include every applicable composition item without duplicating nested children as direct parent members.

## Group types

### Alternative P/N

Ordinary letter variants of the same IPL position (`5-70`, `5-70A`, `5-70B`, `5-70C`) already form an automatic family within one manual. Do not create a separate `alternative_pn` group solely for those suffixes. For ASSY procurement coverage, add one representative component with the position's quantity; the coverage resolver covers all ordinary letter variants, including inside nested ASSY. Do not list each variant as an additional physical quantity. All `is_bush=1` components are excluded from automatic letter-family expansion by the current resolver (verified23/Oct/2026). For PDF-confirmed ordinary bushing alternatives, use an explicit `alternative_pn` group and nest it with the shared quantity; do not label ordinary alternatives as Original/Oversize without repair-size evidence. Bushing Original/Oversize remains a separate explicit family.

User rejected per-row **IPL family / Exact part only** controls on22/Sep/2026. Keep the editor simple: select the ASSY and its members/quantities, without a per-member coverage-mode choice. Do not reintroduce that control or its request field. Existing `manual_part_group_coverages.expand_ipl_family=0` links are retained as compatibility data for already-imported PDF-specific restrictions (37 links confirmed on production); ordinary links default to1. Group editing must preserve these existing values. Do not drop the column or remove resolver support before a reviewed replacement/data migration, because doing so broadens existing coverage to inapplicable letters. A replacement must derive applicability from reviewed PDF/configuration data, not guess from suffixes or burden users with technical switches. Verify direct/nested PRL/STD quantities and Log Card membership remain restricted. Unknown WO SB state remains unresolved, and complete Original/Oversize nesting and explicit multi-option subset groups must be preserved.

Exception: an explicit Alternative P/N group containing only a subset of an IPL family can encode a configuration restriction (for example A/B versus C/D). Preserve that boundary; suffixes alone do not prove interchangeability across subsets. The bundle resolver disables automatic family expansion for such a position and uses the explicitly nested group's members. A subset disables automatic expansion for that IPL family across the loaded manual groups. If another parent permits the full family, nest an explicit complete Alternative P/N group there; a single direct representative would now omit its other permitted variants. Verify both the restricted parent and the full-family parent through the real coverage resolver. Audit before retiring existing groups: compare both procurement coverage and Work Scope quantities, retain history/Log Card/WO references, and exclude nontrivial internal option coverages. Never remove partial-family groups merely because their numeric IPL matches.

Retiring a redundant full-family group also requires verifying Log Card/mobile composition membership, not just cross-outs. Direct family representatives must resolve to the same member IDs as the former nested group, without admitting another configuration or bushings. Check TDR orders for multiple selected variants of one retiring family (explicit choose-one and automatic coverage differ in that case); retain/block such groups until reviewed. Include these checks in the guarded SQL and test the whole raw file, repeat, and rollback on an isolated local database. Deploy both coverage and composition resolvers before the cleanup SQL; database SQL alone cannot establish deployed PHP behavior.

Use `alternative_pn` when different base IPL positions (for example `5-70`, `5-71`, `5-72`) are confirmed by the PDF as variants of the same functional detail. Adjacent numbering alone is not evidence of interchangeability. Each variant is one option. Selecting one option covers the other variants for the configured forms.

Do not use an Alternative P/N group to represent a physical assembly composition or an Original/Oversize bushing family.

### Bushing Original/Oversize

Classify ordinary BUSH/BUSHING details as `is_bush=1` even without this group; follow the classification and NDT/CAD exclusion in [source mapping](source-and-database-mapping.md). Group membership is not the only reason to mark a bushing. All classified bushings must have `ndt_list=0` and `cad_list=0`.

Use one `oversize` group for the original bushing and every oversize P/N of that physical detail.

- Set `is_bush=1` on every family member.
- Set `bush_ipl_num` on every member to the original bushing IPL; the original points to itself.
- Mark the original option as `original` and the remaining options as `oversize`.
- The family quantity comes from the original IPL row.
- Mixed selection is valid: for a required quantity of two, one original and one oversize may be ordered. The sum of all selected sizes must not exceed the required family quantity.

When an ASSY contains this bushing family, nest the complete bushing group through its original/default option with the required quantity. Do not add only one concrete bushing as an unrelated direct member. The composition resolver must cover the complete family, while the workorder may choose a permitted mixture of sizes.

### ASSY

Use `assy` for an orderable assembly P/N and its composition.

- The ASSY option points to the actual assembly component row from the PDF.
- Add every part that belongs directly to that ASSY at its indentation level, with the PDF quantity.
- Nest a lower ASSY, Alternative P/N family, or Bushing Original/Oversize family through the appropriate default option instead of flattening it into an unrelated concrete part.
- An ASSY may contain another ASSY and that child may contain a bushing group. Resolve the composition transitively.
- Do not duplicate a child group's internal members as direct parent coverages unless the PDF explicitly lists the same parts directly at the parent level.
- Verify the actual coverage resolver for nested ASSY heads as well as children. As of23/Oct/2026, nested edges recurse through child coverages without synthesizing the child ASSY component. When the child group has no explicit own-head coverage, add its head as a direct parent coverage at the nested quantity (exact configuration where required), alongside the nested group. This is not duplication of internal children. Test real procurement quantities and composition boundaries; do not add another head if already covered by the nested group.
- Reject self-reference and every direct or indirect cycle.

If two complete ASSY P/Ns are alternatives, keep one ASSY group for each distinct composition. Create a separate `alternative_pn` only when needed to link different base IPL positions, not merely letter suffixes. Automatic letter coverage does not traverse another variant ASSY's different composition: nest the applicable child ASSY explicitly.

### Composition from another CMM

- Confirm the parent IPL, P/N and applicability against the parent IPL reference and the corresponding child CMM. The same IPL can identify different parts in the two manuals.
- Keep the orderable ASSY head in the parent manual. If the child CMM lists the complete unit as an RF heading and a Unit, use the actual child Parts and nested groups as coverage targets. Where the child already has a matching orderable ASSY option, reference that verified option instead.
- Add the child under Additional Manuals for the parent CMM. The child manual must be USED on the workorder for its parts and groups to participate in coverage.
- In the ASSY editor, use the shared CMM field next to Members / alternatives. It offers the current CMM and its active Additional Manuals, and controls both Add (Parts) and Add group (nested groups). Opening either picker collapses the other, while preserving the shared source and any checked parts. The Parts picker uses numeric FIG/item order with the standard IPL sort key, keeping letter variants together. The ASSY head belongs to the current CMM, and selected members retain their existing component or group-option IDs. Both catalog selections are drafts until Save group. Cycle validation follows nested links across CMMs. Existing saved links remain editable after a CMM is detached, while new links require it to be attached. For bulk cross-manual composition, use the reviewed SQL import and read-only verification.

## Ordering and cross-outs

- Selecting an ASSY must cover its ASSY component and every direct and nested member, preventing duplicate ordering of the assembly and its included parts.
- Ordinary direct IPL-family members share the member quantity, multiplied by the ordered and nested ASSY quantities. Existing directly listed letter variants in the same option are not added together (the resolver uses the largest listed quantity); new imports must use one representative, and conflicting source quantities require review. Distinct occurrences in separate nested branches remain additive. Existing explicit groups and incoming links must not be deleted without a separate reviewed migration.
- Apply coverage to PRL and the configured STD forms: NDT, CAD, Stress, and Paint. Narrow the forms only when the source explicitly requires it.
- Alternative P/N is normally choose-one. The bushing Original/Oversize family is the exception that permits mixed quantities up to the required total.
- A concrete bushing already belonging to an Original/Oversize family must not be added alone to an ASSY; direct the editor to add the complete family.

## Existing legacy relationships

- Audit existing `component_assemblies` and old Assy fields before creating groups.
- Preserve legacy rows and component IDs needed by current TDR/Log Card history. When an exact legacy composition row corresponds to a new coverage, retain its reference in `legacy_component_assembly_id`.
- Do not use legacy data as authority when it contradicts the PDF. Report the conflict.
- Completed workorders do not require behavioral migration testing, but their historical references must remain valid.

## Mandatory SQL group-conflict gate

Apply this gate to every Deploy Manual / manual SQL review that changes Parts, groups, options or composition, including an externally supplied package. Direct SQL bypasses `ManualPartGroupController` and `PartVariantGroupWriteGuard`; passing the package's own count/hash checks does not establish structural validity.

### Conflict identity and scope

- Compare active `manual_part_groups` of type `alternative_pn` or `oversize`, with active `manual_part_group_options`. Ignore soft-deleted groups/options; include restored records in the proposed final state. Compare resolved component IDs within the target manual, not P/N text alone: the same P/N at different IPLs is not automatically the same component.
- A component must not belong to two different variant groups with intersecting **effective** scopes. Include groups already in the target DB, unmanaged groups that the import preserves, and every proposed insert/update/restore. Check both new-versus-existing and new-versus-new; changing type, scope or option membership can introduce a conflict without adding a group.
- Match `PartVariantGrouping::effectiveScopes`: empty/null legacy `applies_to` means PRL, NDT, CAD, Stress and Paint; each `oversize` group additionally applies to `bushing` regardless of its form scopes; an `alternative_pn` group applies to `bushing` when PRL is enabled. Two oversize groups can therefore conflict even with disjoint form checkboxes. Read the actual deployed resolver if versions differ; never assume deploying the form guard also protects SQL imports.
- Distinct effective scopes are allowed. An ASSY/KIT reusing a component through composition is not this variant-identity conflict; retain the separate nesting, cycle, quantity and applicability checks. Different parent ASSY/configuration names do not exempt overlapping variant groups: the current variant resolver has no parent-ASSY discriminator.
- Report manual ID/number, component ID, P/N, IPL, both group IDs/codes/names, common effective scopes and whether each membership is existing or proposed. Also report duplicate options inside one group, wrong-manual/missing component or nested-option references, and direct/indirect composition cycles as structural failures.

### Required evidence and stop condition

1. Read the actual SQL, including generated/encoded statements, and snapshot the affected target manual's Parts, groups, options, coverages and relevant saved WO selections. Resolve proposed component identities before comparing memberships. Flag existing conflicts separately from newly introduced ones.
2. In an isolated local DB seeded from that snapshot, execute the **actual delivered SQL bytes** and inspect the final structure independently of the package's own expected rows. Run `PartVariantGrouping::explicitKeys` for `prl`, `ndt`, `cad`, `stress`, `paint`, and `bushing`, plus applicable KIT/PRL/STD and nested composition checks. Local simulation does not authorize a production write.
3. Put equivalent SELECT-only diagnostics into the preflight and verification files. The import must lock the target manual row for its transaction, enforce the same invariant against its final state **before COMMIT**, and roll back the entire import on conflict. A printed warning, an unchanged success counter, or skipping later statements after earlier writes is not a rollback. Preflight-only checking cannot protect against changed target data at application time.
4. Test rejection and atomic rollback on the isolated DB by introducing an existing-versus-new overlap, a new-versus-new overlap, a scope expansion, and an Original/Oversize bushing-only overlap. Verify no partial Parts/groups/options/coverage writes remain. Also verify legitimate disjoint scopes, ASSY/KIT composition reuse and deleted groups/options do not falsely fail; run the normal repeat-import test after success.
5. With any unresolved conflict, mark the package **blocked / not ready for import**, provide the conflict rows and a proposed repair, and do not issue SUCCESS or mark Deploy Manual complete. Do not silently delete a group, drop a member, narrow scopes, broaden IPL-family applicability, or bypass resolver validation. Before an authorized repair, inspect incoming nested coverages, saved WO selections and historical references so the correction preserves intended composition.
6. After the user imports the reviewed SQL, repeat the independent SELECT-only diagnostics on production and record the outcome. Preserve historical package-conformance evidence but distinguish it from this structural check.

Regression example: manual93 / 32-11-35 contained a singleton `49312-3 / 5-40A` group and another group containing `49312-1 / 5-40` plus that same `49312-3 / 5-40A`, both in all form scopes. The package and its verification agreed, yet KIT/PRL validation stopped Process Vendor refresh. Such a package must fail this gate. The singleton also had incoming ASSY links, so deleting it blindly would be an unsafe repair.

## Deterministic SQL handoff

### One-file import into a partially populated catalogue (04/Dec/2026)

When the user explicitly asks for a file they can import with existing Parts, provide a new version that reconciles the live baseline inside its transaction before any writes. A local reference that only permits zero or the complete expected Part count does not support a partial catalogue. Resolve a unique active manual by exact CMM and Library, guard the resolved ID/identity, lock the relevant scope, compare managed source fields and normalized IPL duplicates, reuse existing IDs and insert only missing records. Preserve existing-only Parts, unrelated groups, historical fields and stages declared N/A. A difference, retired source row, competing ASSY or unresolved legacy composition must block the whole package with source/old-value diagnostics for agreement; do not silently update or revive it. Verify the final source identities/composition before COMMIT, with full rollback otherwise. Explicitly describe any separately scoped Unit/config prerequisites. This is a user-executed conditional import, not evidence that production was inspected or verified. Test the exact delivered bytes against empty/partial/full catalogues, different target IDs, repeat imports, conflict no-ops and a failure after DML. Keep the production-agent read-only boundary.

For a large shared catalogue, resolve component/group/option IDs once into session variables and refresh them after their insertion stages. Avoid deeply nested scalar ID lookups in predicates over the global coverage table: a missing target group can cause repeated scans of unrelated rows. A fixture containing only the scoped manual will miss this performance failure. Include unrelated groups/options and realistic coverage volume in validation. Confirmed04/Dec/2026, Library59: cached-ID SQL passed a 25000-unrelated-coverage fixture in9.875seconds; the first uncached preflight was explicitly canceled before any row modifications, and its rollback was verified against the full before snapshot.

- Production inspection is read-only. Generate SQL for the user to run.
- Use one transaction, an exact manual-number/ID guard, duplicate-IPL checks, P/N and quantity reconciliation, and deterministic group codes.
- Make the script repeatable: update or reuse the same managed records instead of creating duplicates.
- Do not delete or rebuild unrelated groups. Prefer no temporary tables when the same guarded result remains readable and verifiable.
- If PDFs are supplied without the standard process workbook, do not change LLP/Log Card, NDT, CAD, Paint, PRL/KIT, or SB data.
- Finish with postflight queries for component counts, group/option/direct/nested counts, missing expected relationships, and a clear `SUCCESS` or no-op/abort result.
- For MySQL/MariaDB handoff SQL, write line comments as `-- text` with whitespace after the second hyphen. `--text` is not a comment. Validate the actual delivered bytes, including comments, through the local SQL engine in an isolated database. A test runner that removes every `--...` line can hide syntax errors and is not sufficient handoff validation. If a driver uses single-statement prepares, use an explicitly multi-statement test connection or the native client for this raw-file check; never test this by executing writes on production.

- Preserve the distinction between legacy empty strings and NULL in SQL guards. An empty hex literal written as `0x` is invalid MySQL SQL; use a valid empty string literal (with compatible charset/collation) or `X''`. Include legacy empty-string fields in actual raw-SQL tests. The bushing exclusion concerns ordinary NDT/CAD only; it must not remove an independently source-supported Paint row during import or repeat guards.
