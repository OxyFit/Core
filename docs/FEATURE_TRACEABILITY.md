# Feature Traceability Matrix

This matrix maps requested capabilities to actual implementation files, primary API routes and tests. All routes are prefixed with `/api` through the router.

## 1. UI/UX and ROOT identity

| Requirement | Implementation | Verification |
|---|---|---|
| Left-aligned titles across roles/pages/modals | `assets/enterprise.css` title/header/modal rules; `assets/enterprise.js` shared render helpers | CSS inspection, `node --check`, headless Chrome dashboard render |
| Modal overflow/double-scroll repair | `assets/enterprise.css` bounded `.modal-box` flex layout and scroll containment | CSS inspection, prior responsive checks |
| Mobile nav/sidebar layering | `assets/enterprise.css`, sidebar injection in `assets/enterprise.js`, `app.js` integration | `node --check`, headless smoke |
| ROOT display label `ROOT`, internal/non-assignable, hidden from public surfaces | `includes/provisioning.php` normalization; `includes/auth.php` `roleDisplayLabel`; `app.js`; RBAC custom-role protection | `tests/test_enterprise_vapt.php`, `tests/test_migration_rbac.php` |
| Login public IP below card + live local clock (timezone auto-detected; no server time/system-info panel) | `api/routes/public.php` `/public/system-info`; `index.php` `#login-public-ip` + `#login-live-clock`; `assets/enterprise.js` clock/geo retry | HTTP probe, headless DOM check |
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

## 7. Deployment and test traceability

- Automated suites: `tests/test_enterprise.php`, `tests/test_enterprise_vapt.php`, `tests/run_tests.php`, `tests/test_migration_rbac.php`, `tests/test_security_policy.php`, `tests/test_hardening_regressions.php`, `tests/test_fitness_platform.php`, `tests/test_deployment_engine.php`, `tests/test_deployment_api.php`.
- Release artifacts: `scripts/package-release.sh`; combined archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip`.
- Full evidence and residual limits: `docs/TEST_RESULTS.md`, `docs/SECURITY_VAPT_REPORT.md`, `docs/KNOWN_LIMITATIONS.md`, `audit/enterprise/`.
