# Changelog

All four OxyFit projects are versioned independently and grouped by a shared ecosystem release identifier.
Compatibility details are published at https://docs.oxyfit.org/release-compatibility.

## [2.1.0] — 2026-12-27 — Ecosystem release 2026.12.27

### Features
- Restored the verified historical public pricing presentation (Monthly ₹1,799, 3 months ₹5,099, 6 months ₹9,699, Yearly ₹17,990) with every product feature included in every billing cycle.
- Added a server-validated branch pricing calculator with included branch, additional branch charges, configurable branch packages (3-branch 10% discount tier), tax breakdown and Enterprise enquiry handling.
- Added authorised platform pricing management for root, tenant administrators and configured pricing managers, including pricing version history and audit logging.
- Added immutable subscription pricing snapshots; issued subscriptions and invoices are not silently changed by later pricing configuration updates.
- Added shared ecosystem release metadata, compatibility matrix and per-project version/changelog files, with Core, Public, Docs and Legal site software versions aligned at `2.1.0` (legal policy set remains independently versioned at `1.0`).
- Restored the Public header navigation with Product and Services mega menus, Pricing, direct About/FAQ/Contact/Bug Tracker links and a Live Demo button — with no Company menu or grouping — plus the Product, Features, Services, Demo and FAQ pages.

### Improvements
- Rebuilt the Public website header, footer and design tokens; footer logos enlarged approximately 40% with Documentation link, CONZEX copyright wording and CIN.
- Unified Docs and Legal headers, footers, typography and components with the Public design language.
- Updated restored Public marketing pages to the shared design, central contact details and current legal URLs; duplicate Public legal pages remain on legal.oxyfit.org.
- Removed mobile-app promotional store badges from the Public footer while keeping Core mobile infrastructure intact.

### Fixes
- Fixed stale Public clean-URL tests, obsolete links and pricing FAQ references.
- Fixed stale Docs call-to-action styles and links.
- Removed duplicate ownership/CIN blocks outside the footer copyright section.

### Security
- Public pricing quotes are recalculated server-side; client totals are ignored.
- Platform pricing management is restricted server-side; partial configuration updates preserve omitted keys.
- Pricing config changes are audit logged and pricing snapshots preserve issued amounts.

### Breaking changes
- Legacy Public `/solutions` URL now 301 redirects to canonical `/services`; duplicate Public legal pages (`/privacy`, `/terms`, `/cookie`) and unused `/company` and `/support` routes remain removed.
- Legal header no longer contains policy links; policy navigation remains in the Legal sidebar and Terms/Privacy/Cookies remain in the footer legal section.
- Additional-branch quotes require an authorised pricing manager to configure the per-branch rate first.

### Migration
- No destructive database schema migration. Existing schema, subscriptions, invoices and snapshots remain compatible.
- Platform pricing configuration is normalised with branchPackages, pricingManagers, fixed cycle prices and version history defaults.

## [2.0.0] — 2026-12-25 — Ecosystem release 2026.12.25
- Guided setup, strict domain separation, public website rebuild, docs portal, Central branding, module gating and earlier platform hardening. See `config/release_notes.json` history and Docs version history for the full 2.0.0 record.
