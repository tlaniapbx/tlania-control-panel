# Provenance

Not legal advice. Records where `tlania-control-panel` comes from so the license chain can be traced. Unknown values are `NOASSERTION`.

| Item | Value |
|---|---|
| Tlania repository | `tlania-control-panel` |
| Upstream project | `IssabelFoundation/panel-issabel5` (confirmed by the git remote `upstream`: `https://github.com/IssabelFoundation/panel-issabel5.git`) |
| Upstream branch | NOASSERTION (no upstream refs fetched; not derivable offline) |
| Fork-point commit | NOASSERTION (history was rewritten once with filter-repo, so no fork point is computable) |
| First local commit | 2024-04-15 (indicative only; 66 local commits at audit time) |
| Original license | By file evidence: files with the PaloSanto Solutions banner say "(GPL) Version 2 (the "License")" with no later-version clause, so GPL-2.0-only. Vendored components keep their own licenses (`THIRD_PARTY.md`). Files with no header: NOASSERTION |
| Tlania license choices | None. Nothing was relicensed; no license was assigned to a file that has none |

Tlania changes: Debian 13 packaging (`debian/`), Spanish translations, jQuery 3 compatibility patches in the bundled scripts, removal of upstream-hosted endpoints, and rename to Tlania. 7 files carry a Tlania modification block under their unchanged original notice.

Evidence and open items: `COPYRIGHT.md`, `REUSE.toml`, `NOTICE`, `THIRD_PARTY.md` and the audit register in `tlania-distro/reports/license-audit/` (`unresolved-licenses.csv`).
