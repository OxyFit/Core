# Changelog

All four OxyFit projects are versioned independently and grouped by a shared ecosystem release identifier.
Compatibility details are published at https://docs.oxyfit.org/release-compatibility.

## [2.1.0] — 2026-12-27 — Ecosystem release 2026.12.27

### Features
- Restored the verified historical public pricing presentation (Monthly ₹1,799, 3 months ₹5,099, 6 months ₹9,699, Yearly ₹17,990) with every product feature included in every billing cycle.
- Added a server-validated branch pricing calculator with included branch, additional branch charges, configurable branch packages (3-branch 10% discount tier), tax breakdown and Enterprise enquiry handling.
- Added authorised platform pricing management for root, tenant administrators and configured pricing managers, including pricing version history and audit logging.
- Added immutable subscription pricing snapshots; issued subscriptions and invoices are not silently changed by later pricing configuration updates.
- Added shared ecosystem release metadata, compatibility matrix and per-project version/changelog files, with Core, Public, Docs and Legal site software versions aligned at `2.1.0` (legal policy set aligned at `2.1.0`, still a draft pending legal review).
- Restored the Public header navigation with Product and Services mega menus, Pricing, a Company dropdown listing About, FAQ, Contact and Bug Tracker in that order, and a Contact Us header button linking to https://www.oxyfit.org/contact, plus the Product, Features, Services, Demo and FAQ pages.

- Added professional customer invoice and payment receipt generation, with optional tax settings that render a GST-inclusive tax breakdown, GSTIN, payment details and amount in words when enabled.
- Added professional staff payslips with admin/root payroll access, salary transaction records, duplicate/invalid guards and branded payslip email layout.
- Added referral tracking with referral codes, referrer details, configurable bonus settings (percentage or fixed, tenant-scoped) and qualifying/payout lifecycle, plus salesperson attribution on students, admissions and enquiries.
- Replaced all OxyFit brand assets across Core, Public, Docs and Legal with the supplied Brandkit and bundled every official asset: light/dark logo marks (SVG and PNG), transparent icon, 1024px app icon, favicon PNG/ICO, refreshed dark social share card, brand background artwork (`bg.png`), default avatar (`user.jpg`), all four official photography backgrounds (Gym Wall, Strength Story, Strength, Studio), reference logo preview, Excel invoice/payslip templates, PowerPoint presentation template and Word proposal/letterhead templates.
- Added a downloadable **Brand kit** page at `/branding` on the Public website and linked it from the footer Resources column and Docs branding guide; Core login defaults to the official OxyFit Studio background and brand ink `#0F172B` is aligned across Core, Public, Docs and Legal.

### Improvements
- Rebuilt the Public website header, footer and design tokens; footer logos enlarged approximately 40% with Documentation link, CONZEX copyright wording and CIN.
- Unified Docs and Legal headers, footers, typography and components with the Public design language; Docs and Legal header CTA renamed to Contact Us and all Contact links made absolute.
- Removed installation wizard and backend setup-guide references from documentation and public pages.
- Aligned the displayed Legal site/policy version with Core, Public and Docs at `2.1.0` while preserving draft legal-review notices.
- Updated restored Public marketing pages to the shared design, central contact details and current legal URLs; duplicate Public legal pages remain on legal.oxyfit.org.
- Removed mobile-app promotional store badges from the Public footer while keeping Core mobile infrastructure intact.

### Fixes
- Fixed `400 — Unrecognized host` on freshly installed deployments: setup now requires an explicit production FQDN (validated server-side by `oxyfitValidateSetupHost()`), rejects `demo.oxyfit.app`, reserved public/docs/legal/app hosts, localhost/IPs and non-production suffixes, persists and dynamically uses that FQDN for site/cron links, and binds the default organisation only to it — never to `HTTP_HOST`.
- Removed the obsolete `demo.oxyfit.app` default-tenant fallback: `demo.oxyfit.app` is reserved exclusively for the live demo workspace with sample data, resolves only to the provisioned `demo` organisation managed by `scripts/setup_demo_tenant.php`, returns `400` until provisioned, and displays the exact demo sign-in note.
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
- Additive database schema migration only: tax settings and tax-inclusive fee breakdown snapshots, referral tables/settings and salesperson attribution fields on students, pending admissions and enquiries.
- Existing schema, subscriptions, invoices, payments, students and staff records remain compatible.
- Platform pricing configuration is normalised with branchPackages, pricingManagers, fixed cycle prices and version history defaults.

## [2.0.0] — 2026-12-25 — Ecosystem release 2026.12.25
- Guided setup, strict domain separation, public website rebuild, docs portal, Central branding, module gating and earlier platform hardening. See `config/release_notes.json` history and Docs version history for the full 2.0.0 record.
