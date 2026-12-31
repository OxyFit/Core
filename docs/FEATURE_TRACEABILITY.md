# Feature Traceability Matrix

This matrix maps requested capabilities to actual implementation files, primary API routes and tests. All routes are prefixed with `/api` through the router.

## 1. UI/UX and ROOT identity

| Requirement | Implementation | Verification |
|---|---|---|
| Left-aligned titles across roles/pages/modals | `assets/enterprise.css` title/header/modal rules; `assets/enterprise.js` shared render helpers | CSS inspection, `node --check`, headless Chrome dashboard render |
| Modal overflow/double-scroll repair | `assets/enterprise.css` bounded `.modal-box` flex layout and scroll containment | CSS inspection, prior responsive checks |
| Mobile nav/sidebar layering | `assets/enterprise.css`, sidebar injection in `assets/enterprise.js`, `app.js` integration | `node --check`, headless smoke |
| ROOT display label `ROOT`, internal/non-assignable, hidden from public surfaces | `includes/provisioning.php` normalization; `includes/auth.php` `roleDisplayLabel`; `app.js`; RBAC custom-role protection | `tests/test_enterprise_vapt.php`, `tests/test_migration_rbac.php` |
| Login live clock: plain `UTC YYYY-MM-DD HH:MM:SS` text, server-synchronised, no container, no public IP or timezone region | `api/routes/public.php` `/public/system-info` (UTC timestamps only); `index.php` `#login-live-clock`; `assets/enterprise.js` `formatUtcStamp` | `tests/browser_smoke.mjs` |
| Brand Kit preserved (19 files/5 backgrounds) | `assets/brandkit/` source assets; `#DA092D`/`#0F172B` tokens; max 10px radius | Asset count/listing, CSS inspection |

## 2. CRM

| Requirement | Implementation | Verification |
|---|---|---|
| Leads, assignment, sources/campaigns, stages, scoring, qualification, tags/categories, custom fields, duplicates, conversion/outcomes | `includes/services/crm_enterprise.php` (`oxyfitCrmLeadScore`, `oxyfitCrmPatchLead`), `api/routes/enterprise_crm.php` (`/enterprise/crm/leads`, `/duplicates`, `/custom-fields`, `/campaigns`, `/bulk`, `/import`) | `tests/test_enterprise.php`, `tests/test_enterprise_vapt.php` |
| Multiple sales teams/reps | `crm_teams`, `crm_team_members`; `/enterprise/crm/teams` and members routes | `tests/test_enterprise.php` |
| Ownership/handover engine, original/current/temporary/follower/closer, history, modes, approval, auto-return, unavailable-owner handling | `crm_lead_ownership`, `crm_handovers`; `oxyfitCrmEnsureOwnership`, `oxyfitCrmHandover`, `oxyfitCrmApproveHandover`, `oxyfitCrmProcessDueReturns`; `/handover`, `/handovers`, `/approve`, `/returns/process` | Ownership/handover/approval/auto-return tests; VAPT cross-tenant/circular/role tests |
| Follow-up scheduling/calendar/realignment/overdue | `crm_followups`; `oxyfitCrmAddFollowup`, `oxyfitCrmCompleteFollowup`, `oxyfitCrmRealignFollowups`, `oxyfitCrmFollowupList`; `/followups`, `/calendar` | Follow-up realignment/list tests |
| Activities/notes/attachments/WhatsApp gating | `enquiry_activities` + `crm_attachments`; `oxyfitCrmAddActivity`, `oxyfitCrmAddAttachment`; `/activities`, `/attachments` | Activity/WhatsApp/attachment tests |
| Automation conditions/actions/history/disable/idempotency/circular guard | `crm_automation_rules`, `crm_automation_runs`; `oxyfitCrmRunAutomations`, `oxyfitCrmAutomationMatches`, `oxyfitCrmAutomationApply`; `/automation`, `/automation/run`, `/automation/runs` | Automation idempotency/disabled/circular tests |
| Reports by salesperson/team/owner/closer/conversion/workload/source etc. | `oxyfitCrmBuildReports`; `/crm/reports`, `/crm/reports/export` | Report tenant-scope tests |
| Saved views, bulk ops, import/export | `crm_saved_views`; `/saved-views`, `/bulk`, `/import`, `/leads/export`, `/reports/export` | `tests/test_enterprise.php`; CSV safety helpers |

## 3. PT confirmation workflow and finance

| Requirement | Implementation | Verification |
|---|---|---|
| Full session state machine and transitions | `includes/services/pt_finance.php` constants/state functions, `oxyfitPtScheduleSession`, `oxyfitPtSessionTransition`; `/enterprise/pt/sessions/*` | `tests/test_enterprise.php` workflow assertions |
| Client notification/reminders/deadlines/escalation | `oxyfitPtNotifyClient`, `oxyfitPtProcessDeadlines`, `pt_workflow_settings`; `/workflow/settings`, `/workflow/process-deadlines` | Deadline/reminder/escalation tests |
| Trainer availability gate and release policy | `oxyfitPtTrainerPendingGate`, `releaseStatus`, `trainerReleaseMode`; `/trainer-gate` | Trainer gate/release tests |
| Disputes and manager verification/manual completion | `pt_session_disputes`; `/disputes`, `/disputes/{id}/resolve`; manager actions in transition handler | Dispute/manager verification/member-trainer denial tests |
| Client PT packages/invoices/payments/refunds/adjustments/PDF/history | `pt_packages`, `pt_client_invoices`, `pt_invoice_items`, `pt_payments`; `oxyfitPtCreateClientInvoice`, `oxyfitPtRecordPayment`, `oxyfitPtRefundOrAdjust`, `oxyfitPtClientInvoicePdf`, `/enterprise/pt/packages`, `/client-invoices/*` | Finance totals/partial/overpayment/refund/immutability/PDF tests |
| Trainer rates and settlements (statement not tax invoice) | `pt_trainer_rates`, `pt_trainer_settlements`, `pt_settlement_items`; `oxyfitPtGenerateSettlement`, `oxyfitPtSettlementTransition`, `oxyfitPtSettlementPdf`; `/trainer-rates`, `/settlements/*` | Rate override/settlement lifecycle/PDF tests |
| Management PT summary | `oxyfitPtFinanceSummary`; `/enterprise/pt/finance/summary` | Branch summary tests |

## 4. Payroll and payslips

| Requirement | Implementation | Verification |
|---|---|---|
| Profiles/structures/periods/adjustments/history | `includes/services/payroll.php`, `api/routes/enterprise_finance.php` `/enterprise/payroll/*` | Profile validation, adjustment, approval/lock tests |
| Earnings/deductions/incentives/bonuses/attendance-linked/LOP validation | `oxyfitPayrollCalculatePeriod`, `payroll_items` validation JSON | Calculation/blocking missing-attendance tests |
| Approval/lock/payslip generation/bulk PDF/self-service | `oxyfitPayrollApprovePeriod`, `oxyfitPayrollLockPeriod`, `oxyfitPayrollGeneratePayslip`, `oxyfitPayrollGenerateAllPayslips`, `oxyfitPayrollPayslipPdf`, `oxyfitPayrollListPayslips`; `/payroll/me`, `/payslips`, `/payslips/{id}/pdf` | Number format/idempotency/self-only/PDF tests |
| Branded payslip layout and audit | `includes/services/pdf.php` branded renderer; Brand Kit `assets/brandkit/finance/oxyfit-payslip.xlsx` reference; audit calls | PDF output tests |

## 5. Customer invoices

| Requirement | Implementation | Verification |
|---|---|---|
| Invoice generation/customer/branch/items/discount/tax/totals | `includes/services/invoices.php` `oxyfitInvoiceCreate`; `/enterprise/invoices` | Creation/total tests |
| Unique concurrency-safe numbering per tenant/legal entity | `ent_invoice_sequences`, `oxyfitInvoiceNextNo`, transaction/`FOR UPDATE`; unique index | Sequential/legal-entity/per-tenant isolation tests |
| Payments/partials/outstanding/payment history/void | `oxyfitInvoiceRecordPayment`, `oxyfitInvoiceVoidPayment`, `customer_invoice_payments` | Partial/overpayment/payment tests |
| Issued invoice immutability, credit notes/adjustments, authorised cancellation | `oxyfitInvoiceRecordAdjustment`, `oxyfitInvoiceApproveAdjustment`, `oxyfitInvoiceCancel` | Line immutability/cancel guard/adjustment tests |
| PDF/email/search/filter/export/audit | `oxyfitInvoicePdf`, `oxyfitInvoiceEmail`, `oxyfitInvoiceList`; `/invoices/{id}/pdf`, `/email`, `/export` | PDF escaping, SMTP unconfigured, isolation tests |

## 6. RBAC, custom roles, dashboards, geo, audit

| Requirement | Implementation | Verification |
|---|---|---|
| Six roles preserved; tenant/branch/assigned isolation | `includes/auth.php`, `getScopedBranchIds`, service/query scoping | All suites + VAPT boundary tests |
| Custom role CRUD/duplicate/scope/assign/status/history/audit/ceiling | `includes/services/custom_roles.php`, `api/routes/core.php` `/custom-roles*`, enterprise UI section | Functional + VAPT custom-role tests |
| Role-specific live dashboards | `api/routes/enterprise_admin.php` `/enterprise/dashboard`; `assets/enterprise.js` renderer | Headless admin dashboard smoke; role/scope code review |
| 2 km salesperson geofence, consent, replay/stale/accuracy/spoof protections, overrides/logs, non-sales unaffected | `includes/services/geo.php`; login integration in `includes/auth.php`; `/enterprise/geo/*`; frontend geo retry in `app.js`/`enterprise.js` | Geo functional + VAPT tests |
| Enterprise audit logging/filter/export/retention/redaction/injection protection | `logAudit` in `includes/functions.php`; audit columns/tables; `api/routes/comms_admin.php` `/audit-logs*`; `/enterprise/audit/*` aliases | Audit tests + VAPT assertions |

## 7. Core platform pass (analytics, pipeline board, coupons, Danger Zone)

| Requirement | Implementation | Verification |
|---|---|---|
| Admin dashboard analytics with Today/This week/This month/Last month/Quarterly/Yearly/Custom ranges, branch scope, permission-gated finance/CRM figures, recent leads table | `includes/services/analytics.php`; `api/routes/enterprise_growth.php` `/enterprise/analytics`; `assets/enterprise-modules.js` `oxyfitRenderDashboardAnalytics` (Administration Overview and staff dashboard) | `tests/test_core_platform.php`, `tests/browser_smoke.mjs` |
| Kanban pipeline board: drag-and-drop and keyboard/select moves, server validation, revert on failure, configurable stages | `includes/services/crm_pipeline.php`; `/enterprise/crm/board`, `/enterprise/crm/stages`; `assets/enterprise-modules.js` `renderCrmBoard`/`kbMove` | `tests/test_core_platform.php`, `tests/browser_smoke.mjs` |
| Lead codes `OXY-LEAD-YYYY-NNNNNN`, ROOT-configurable, concurrency-safe, never reused | `includes/services/crm_pipeline.php` sequence allocator; `/enterprise/crm/lead-code-format` | `tests/test_core_platform.php` |
| ROOT excluded from CRM assignee/owner/handover lists | `includes/services/crm_enterprise.php` `oxyfitIsCrmAssignableUser`; `app.js` `isCrmAssignableUserJs` | `tests/test_enterprise_vapt.php`, `tests/test_core_platform.php` |
| Coupons: single, bulk (collision-safe), validate, redeem/reverse, CSV export, tenant/branch isolation | `includes/services/coupons.php`; `api/routes/enterprise_growth.php` | `tests/test_core_platform.php`, `tests/browser_smoke.mjs` |
| Form builder submissions create/attach CRM enquiries | `api/routes/platform_modules.php` `oxyfitFormCreateCrmLead`; form setting `createCrmLead` | `tests/test_core_platform.php` |
| Demo data visible on dashboards after import | `includes/demo_data.php` (branch code, current-month dates, lead codes/stages) | `tests/test_core_platform.php` |
| Danger Zone: scoped wipe of business data only, tenant scope, ROOT re-authentication, typed phrase, mandatory verified backup, single transaction, audit retained | `includes/services/danger_zone.php`; `api/routes/comms_admin.php` `/admin/danger-wipe(/preview)` | `tests/test_core_platform.php`, `tests/run_tests.php` |
| Manual bank transfer proof upload (content-type sniffed, 5 MB cap, random file names, access-controlled download, audited) | `includes/services/payments.php` `oxyfitStorePaymentProof`; `api/routes/support_member.php` `/admin/payment-orders/{id}/proof`; `app.js` member pay form + `openPaymentOrderProof` | `tests/test_core_platform.php` |
| Obsolete Institutions and Version & Releases admin pages removed (tenancy infrastructure retained) | `index.php`, `app.js` | `tests/run_tests.php` |

## 7a. Refunds and gateway reconciliation

| Requirement | Implementation | Evidence |
|---|---|---|
| Full and partial refunds, capped at paid minus refunds in flight | `oxyfitRefundRequest` (`includes/services/refunds.php`), row lock on MySQL | `tests/test_refunds.php` §1 |
| Request → approval (maker-checker), rejection with reason, cancellation | `oxyfitRefundDecide`, `oxyfitRefundCancel`; `financials:refund` / `financials:approve` | `tests/test_refunds.php` §2, `tests/run_tests.php` refund block |
| Gateway refund initiation (Razorpay, Stripe with idempotency key, Cashfree) | `oxyfitGatewayRefundCreate` via `oxyfitPaymentHttp` | `tests/test_refunds.php` §3–4 (stubbed HTTP) |
| Refund status, failed refunds, retry, signed refund webhooks | `oxyfitRefundRefresh`, `oxyfitRefundSubmitToGateway`, `oxyfitRefundApplyWebhook`, `/public/payment-webhook/{provider}` | `tests/test_refunds.php` §3–4; forged signature 400 in `tests/run_tests.php` |
| Original records preserved; one ledger debit per refund | `oxyfitRefundMarkSucceeded` (`refund:{id}` reference key) | `tests/test_refunds.php` §2–3 |
| Reconciliation and transaction matching | `oxyfitReconcilePayments` (manual + `api/cron.php` every 15 min), review list for mismatches | `tests/test_refunds.php` §5, browser smoke |
| Net revenue in analytics | `refunds` series/KPI in `includes/services/analytics.php` | `tests/test_refunds.php` §6 |
| UI | Finance → Refunds, Finance → Payment Reconciliation; "Refund Payment" row action in Payments | `tests/browser_smoke.mjs` |

## 7b. Branch-wise GST

| Requirement | Implementation | Evidence |
|---|---|---|
| GSTIN validation (format, state code, check digit) | `oxyfitGstinValid` (`includes/services/tax.php`) | `tests/test_gst.php` §1 |
| Branch GSTIN and state, same PAN as organisation, Administrator-only | `oxyfitValidateBranchGst`; `/branches` POST/PUT in `api/routes/core.php`; branch forms in `app.js` | `tests/test_gst.php` §4, `tests/run_tests.php` GST block |
| CGST/SGST versus IGST by supplier state and place of supply | `oxyfitGstSplit`; invoice form place-of-supply list | `tests/test_gst.php` §2, §5; browser smoke |
| Supplier identity per tenant/branch (operator identity only for the operator) | `oxyfitSupplierIdentity`, `oxyfitInvoiceSupplierBlock` | `tests/test_gst.php` §3, §6 |
| Snapshot on issue (customer and PT invoices) | `oxyfitInvoiceCreate`, `oxyfitPtCreateClientInvoice` | `tests/test_gst.php` §5–6 |
| PDFs: template tax rows kept, split rows added, tenant footer | `oxyfitInvoiceTemplatePdf`, `oxyfitPayslipTemplatePdf` (`includes/services/pdf.php`) | `tests/test_gst.php` §6–7, `tests/test_enterprise.php` template checks |

## 7b. Chunk 2: provisioning, CRM and form builder

| Requirement | Implementation | Verification |
|---|---|---|
| No fixed built-in passwords; random temporary passwords, forced change at first sign-in | `includes/provisioning.php`, `setup.php`, `includes/deployment.php`, `includes/security_policy.php` | `tests/test_setup_recovery.php`, `tests/test_deployment_engine.php`, `tests/test_security_policy.php` |
| Conversion record on won: original owner kept, closer, contributors, value, commission | `oxyfitCrmRecordConversion`, `oxyfitCrmResolveCloser`, `oxyfitCrmContributors`, `oxyfitCrmApplyOutcomeTransition` (`includes/services/crm_enterprise.php`); called from `crm_pipeline.php` and `crm.php`; `/enterprise/crm/conversions` | `tests/test_enterprise.php`, `tests/test_core_platform.php`, `tests/run_tests.php` |
| Invalid closer rejected before any change is saved | `oxyfitCrmAssertValidCloser` | `tests/test_enterprise.php` |
| Reopening a won lead reverses (keeps) the conversion | `oxyfitCrmReverseConversion` | `tests/test_enterprise.php` |
| Commission policy per tenant/team (closer, original owner, split) | `oxyfitCrmCommissionPolicy`, `oxyfitCrmSaveCommissionPolicy`, `oxyfitCrmAllocateCommission`; `/enterprise/crm/commission-policy` | `tests/test_enterprise.php`, `tests/run_tests.php` |
| Won leads not auto-reassigned or auto-returned; manual handover managers only | `oxyfitCrmHandover`, `oxyfitCrmProcessDueReturns`, `assign_owner` automation | `tests/test_enterprise.php` |
| Team distribution rules and targets | `oxyfitCrmTeamSettings`, `oxyfitCrmPickTeamAssignee`; team routes in `api/routes/enterprise_crm.php`; team modal in `assets/enterprise.js` | `tests/test_enterprise.php`, `tests/run_tests.php` |
| Automation triggers incl. first response, no contact, overdue, inactive, leave, won, lost, membership purchase/renewal | `OXYFIT_CRM_AUTOMATION_TRIGGERS`, `oxyfitCrmRunScheduledTriggers`; `api/cron.php`; `/enterprise/crm/automation/scan` | `tests/test_enterprise.php`, `tests/run_tests.php` |
| Reports: branch, lost reasons, forecast, commission, team targets | `oxyfitCrmBuildReports`; report cards in `assets/enterprise.js` | `tests/test_enterprise.php` |
| Pipeline card shows branch and last activity | `assets/enterprise-modules.js` board card | UI audit |
| Form field types incl. date & time, scale, heading, page break, signature (drawn or typed) | `oxyfitFormTypes`, normaliser and validator (`api/routes/platform_modules.php`); `form.php`; builder in `app.js` | `tests/run_tests.php` form-builder checks |
| Pages by page break, conditional sections and pages | `oxyfitFormFieldVisibleInSchema`, normaliser `sectionId`; `form.php` page visibility | `tests/run_tests.php` |
| Form purposes and field mapping (enquiry/CRM, membership registration, feedback, PT assessment, staff onboarding, custom workflow) | `oxyfitFormCleanSettings`, `oxyfitFormMappedValues`, `oxyfitFormApplyPurpose` | `tests/run_tests.php` |
| My Forms page for signed-in users | `/forms/available`; `renderMyForms` in `assets/enterprise-modules.js` | `tests/run_tests.php`, UI audit |

## 7c. Chunk 3: PT, financial documents, memberships, payments and GST

| Requirement | Implementation | Verification |
|---|---|---|
| PT statuses incl. trainer arrived, member confirmed, missed, disputed, pending confirmation | `OXYFIT_PT_DISPLAY_STATUS`, `oxyfitPtDisplayStatus`, `trainer_arrive` action (`includes/services/pt_finance.php`) | `tests/test_enterprise.php` |
| Non-responsive member cannot block the trainer; exceptions audited | escalation sets `releaseStatus = released_pending_review`; gate ignores it; `substitute` action; override reasons in `api/routes/platform_modules.php` | `tests/test_enterprise.php` |
| Trainer leave | `oxyfitPtLeaveRequest`, `oxyfitPtLeaveDecide`; `/enterprise/pt/leave` routes; `renderPtLeave` | `tests/test_enterprise.php`, UI audit |
| PT invoice session balance, cancellation | `oxyfitPtInvoiceSessionBalance`, `oxyfitPtCancelClientInvoice`; `/enterprise/pt/client-invoices/{id}/cancel` | `tests/test_enterprise.php` |
| Receipts, credit notes, refund vouchers on the Brand Kit invoice layout; download, preview, email | `includes/services/documents.php`; `/financials/{id}/receipt-pdf`, `/financials/{id}/receipt-email`, `/enterprise/invoices/{id}/credit-notes/{adj}/pdf`, `/enterprise/refunds/{id}/pdf` | `tests/test_enterprise.php`, `tests/run_tests.php` |
| Email payslips and trainer settlement statements | `/enterprise/payroll/payslips/{id}/email`, `/enterprise/pt/settlements/{id}/email` | manual (needs SMTP) |
| Membership lifecycle and branch access | `includes/services/memberships.php`; `/memberships/*` routes; `renderMemberships` | `tests/test_memberships.php`, `tests/run_tests.php` |
| Check-in methods, access rules, overrides, check-out, reports | `oxyfitAttendanceAccessDecision`, `oxyfitAttendanceReport`; `/attendance`, `/attendance/checkout`, `/attendance/report`, `/attendance/policy` | `tests/test_memberships.php`, `tests/run_tests.php` |
| Gateway adapters, sandbox/live credentials, validation before activation, masking | `includes/services/payment_gateways.php`; `/admin/payment-gateway/validate` | `tests/test_refunds.php`, `tests/run_tests.php` (stubbed provider HTTP) |
| Bank transfer: UTR, transfer date, proof, verify/reject | `oxyfitBankTransferDate` (`api/routes/support_member.php`) | `tests/run_tests.php` |
| Branch legal entity, registered office, invoice address | `oxyfitValidateBranchGst`, `oxyfitSupplierIdentity` (`includes/services/tax.php`) | `tests/test_enterprise.php`, `tests/run_tests.php` |
| Tax-inclusive pricing | `oxyfitInvoiceCreate` `priceMode` | `tests/test_enterprise.php` |
| Historical invoices keep supplier details | `oxyfitSupplierAddressSnapshot`, `oxyfitInvoiceSupplierBlock` | `tests/test_enterprise.php` |
| GST report | `includes/services/gst_report.php`; `/enterprise/tax/gst-report`; `renderGstReport` | `tests/test_enterprise.php`, `tests/run_tests.php` |

## 7d. Chunk 4: business operations

| Requirement | Implementation | Verification |
|---|---|---|
| Coupons applied at checkout (fees, PT, invoices, retail) | `oxyfitCouponClaim`, `oxyfitCouponFinalizeClaim`, `oxyfitCouponReleaseClaim` in `api/routes/finance.php`, `includes/services/pt_finance.php`, `includes/services/invoices.php`, `oxyfitInvSaleCreate` | `tests/run_tests.php`, `tests/test_enterprise.php`, `tests/test_operations.php` |
| Consent before messaging; opt-out; unsubscribe | `includes/services/messaging_consent.php`; checks in `dispatchWhatsAppMessage`, `dispatchAutomatedEmail`; `api/routes/messaging.php` | `tests/test_operations.php`, `tests/run_tests.php` |
| Templates, scheduling, delivery status, retries, failure logs, rate limiting | `includes/services/queue.php` (`blocked`, rate-limit requeue), `oxyfitMessagingRateLimited`, seeded templates in `includes/enterprise_schema.php` | `tests/test_operations.php` |
| Expiry → reminder → CRM task → renewal → confirmation | `oxyfitRenewalFollowupEnsure`, `oxyfitMembershipAfterRenewal` (`includes/services/workflows.php`), `oxyfitMembershipRenew` | `tests/test_operations.php` |
| WhatsApp bridge lockfile and audit | `whatsapp-bridge/package.json` engines, `package-lock.json`; STOP relay in `server.js` | `npm audit` (0 vulnerabilities), `npm ls` |
| Role dashboards (ROOT, admin, sales, trainer, member) | `includes/services/role_dashboards.php`; `/enterprise/dashboard`; `renderDashboard` | `tests/test_operations.php`, UI audit |
| Inventory, retail, equipment | `includes/services/inventory.php`; `api/routes/inventory.php`; `assets/enterprise-operations.js` | `tests/test_operations.php`, `tests/run_tests.php` |
| Data export centre | `includes/services/export_centre.php`; `api/routes/exports.php`; export job type in `queue.php`; purge in `api/cron.php` | `tests/test_operations.php`, `tests/run_tests.php` |
| One log experience with before/after, UTC | `renderAudit` view switcher, `auditDetail` (`assets/enterprise.js`); `audit_logs.beforeJson/afterJson`; legacy nav redirect | `tests/test_operations.php`, UI audit |
| Demo data in dashboards, isolated from genuine data | `includes/demo_data.php` (20 categories, marker-scoped cleanup); demo excluded from automations | `tests/test_operations.php`, `tests/run_tests.php` |

## 7e. Chunk 5: security, upgrades, performance and devices

| Requirement | Implementation | Verification |
|---|---|---|
| Security policy defaults kept; changes only by migration | `oxyfitSecurityPolicyEnsureBaseline`, `oxyfitSecurityPolicyRunMigrations` (`includes/security_policy.php`), called from `oxyfitEnterpriseMigrate` | `tests/test_security_policy.php` |
| Scoped Danger Zone resets with legal hold; demo reset | `includes/services/danger_zone.php`; `/admin/danger-wipe` in `api/routes/comms_admin.php`; re-authentication, phrase, verified backup | `tests/test_core_platform.php`, `tests/run_tests.php` |
| Customer-facing version module removed | `POST /admin/versions` returns 410 (`api/routes/core.php`); `/cron/update` read-only (`api/router.php`) | `tests/run_tests.php` |
| ROOT upgrade with maintenance, cache, tenant status, rollback | `includes/maintenance.php`; maintenance gate in `api/router.php`; `oxyfitDeploymentResetCaches`, `oxyfitDeploymentTenantMigrationStatus`, `oxyfitDeploymentRootUploader` (`includes/deployment.php`) | `tests/test_deployment_engine.php`, `tests/run_tests.php` |
| Fewer full refreshes; cron not real-time | Coalesced `loadDatabase`, hidden-tab version poll, maintenance notice (`app.js`); cron skips work during maintenance | Browser smoke, UI audit; residual in Known Limitations 49, 54 |
| Login: no IP, UTC clock, no server details | Login clock (`index.php`), `X-Powered-By` removed (`.htaccess`, `config/app.php`); financial timestamps `gmdate` | `tests/browser_smoke.mjs`, `tests/test_core_platform.php` |
| Devices and versioned API | Responsive shell; `/api/v1` mapping in `api/router.php`; `public/docs/content/api-native-readiness.md` (no native apps claimed) | UI audit (phone, tablet, desktop) |
| No CDN; reproducible Tailwind; audited dependencies | `tools/frontend` (pinned Tailwind 3.4.19, lockfile), `assets/vendor/manifest.json` with SRI; `whatsapp-bridge/package-lock.json` | `tests/test_core_platform.php` (SRI), `npm audit` (0 vulnerabilities in both) |
| Security review | Whitelisted dynamic sorting, public error messages, bulk `POST /api/db` retired | All suites; `tests/test_enterprise_vapt.php`, `tests/test_hardening_regressions.php` |
| Sales sign-in within 2 km with manager exceptions | `includes/services/geo.php` (`oxyfitGeoExceptionRequest*`, coarse coordinates, 90-day purge); `/public/geo/exception-request`; `/enterprise/geo/exception-requests`; login panel (`index.php`, `app.js`), manager card (`assets/enterprise.js`); `Permissions-Policy` allows geolocation | `tests/test_enterprise.php`, `tests/run_tests.php` |

## 7f. Chunk 6: testing, production data protection and delivery

| Requirement | Implementation | Verification |
|---|---|---|
| Isolated test organisations, branches and accounts for every role | `tests/test_role_matrix.php` creates an organisation through the ROOT API with two branches and one account per role; `scripts/setup_demo_tenant.php` provisions the job role accounts for the UI audit | Role matrix (48), UI audit |
| Job roles: Sales Manager, Sales Executive, Trainer, Fitness Coach, Accounts & Finance | `oxyfitRoleTemplates`, `oxyfitSeedRoleTemplates` (`includes/enterprise_schema.php`), seeded on migration and in `POST /institutions` | Role matrix |
| Custom-role record scoping | `oxyfitScopeRoleKey` (`includes/auth.php`) in PT, finance, CRM and platform routes; custom trainers in the trainer list (`api/routes/platform_modules.php`) | Role matrix (PT sessions, payslips) |
| CRM menu for custom sales roles | `crmAccess` in `sanitizeUserDto`; `userHasCrmRole` (`app.js`) | Role matrix (`crmAccess`), UI audit page lists |
| Coupon expiry at checkout | `oxyfitCouponEvaluate` / `oxyfitCouponRedeem` | `tests/test_core_platform.php` |
| Empty, error and loading states | `loadingHtml`, `errorHtml`, `emptyHtml` (`assets/enterprise.js`) | `tests/browser_smoke.mjs` (request held, failed with 500, retried) |
| Backup, integrity and isolated restore of this installation | `scripts/verify_backup_restore.php` on the deployment engine | 15 checks passed |
| Performance baseline | `tests/perf_probe.php` | 13 endpoints, 5,000-member volume |
| Delivery report | `docs/FINAL_DELIVERY_REPORT.md` | — |

## 8. Deployment and test traceability

- Automated suites: `tests/test_enterprise.php`, `tests/test_enterprise_vapt.php`, `tests/run_tests.php`, `tests/test_migration_rbac.php`, `tests/test_security_policy.php`, `tests/test_hardening_regressions.php`, `tests/test_fitness_platform.php`, `tests/test_deployment_engine.php`, `tests/test_deployment_api.php`, `tests/test_setup_recovery.php`, `tests/test_core_platform.php`, `tests/test_refunds.php`, `tests/test_gst.php`, `tests/test_memberships.php`, `tests/test_operations.php`, `tests/test_role_matrix.php`, `tests/browser_smoke.mjs`, `tests/ui_audit.mjs`, `tests/perf_probe.php`; recovery drill `scripts/verify_backup_restore.php`.
- Release artifacts: `scripts/package-release.sh`; combined archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip`.
- Full evidence and residual limits: `docs/TEST_RESULTS.md`, `docs/SECURITY_VAPT_REPORT.md`, `docs/KNOWN_LIMITATIONS.md`, `audit/enterprise/`.
