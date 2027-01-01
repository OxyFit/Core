# OxyFit Existing Feature Matrix (before the SaaS transformation)

Status of each capability area as found at the start of the transformation. "Full" means implemented with server-side enforcement and automated tests; "partial" means some of the workflow exists; "absent" means there is no implementation. The live, per-feature status after Phase 1 is in `CATEGORY_FEATURE_IMPLEMENTATION_MATRIX.md` (generated from the registry).

| Capability | Status | Evidence | Gap for the SaaS target |
|---|---|---|---|
| Tenants and branches | Full | `institutions`, `branches`, session-derived tenant scope | None for isolation; branch limits were not enforced (now enforced). |
| Business categories | Partial | `business_categories.php`: terminology, default modules, martial-only admissions and exams | No registry, precedence, switch preview or history (now added). |
| Subscription plans | Partial | `institutions.plan`, `maxBranches`, `maxStudents` | Not enforced (now enforced for features and branches); no SaaS billing. |
| Members and memberships | Full | `/students`, `/memberships` renew, change-plan, freeze, unfreeze | No family or corporate memberships. |
| Attendance and check-in | Full | `/attendance`, kiosk, staff attendance | No access-control hardware integration. |
| Scheduling | Partial | `schedules` timetable | No booking, capacity enforcement or waitlist. |
| Batches | Absent | `training_batches` table, unused | Needed for cricket, football, basketball and swimming. |
| Finance and fees | Full | `financials`, ledger, refunds, partial payments, coupons, referrals | Online payments need gateway credentials (externally blocked). |
| GST invoices | Full | `/enterprise/invoices`, GST report | Statutory compliance not legally reviewed. |
| Payroll | Full | `/enterprise/payroll`, payslips | Statutory deductions not legally reviewed. |
| CRM | Full | leads, pipeline board, teams, handovers, automation, reports | — |
| Communications | Partial | email, WhatsApp, consent | Delivery needs provider credentials (externally blocked). |
| Workflows | Full | `workflows` service | — |
| Inventory and equipment | Full | `/inventory`, `/equipment` | Equipment maintenance schedules absent. |
| Support | Full | support tickets | — |
| Reporting and exports | Full | `/enterprise/analytics`, export centre | — |
| RBAC | Full | role matrix, custom roles, protected ROOT | — |
| Audit | Full | `audit_logs`, `logAudit()` | — |
| Member portal | Full | member overview, payments, PT, forms | Guardian access for minors absent. |
| Dynamic forms | Full | forms builder, public forms | — |
| BMI | Full | `/bmi` | Body measurements and progress photos absent. |
| Personal training | Full | sessions, packages, settlements, rates, diet and workout plans, availability | Exercise library and workout logging absent. |
| Martial arts | Full | belt ranks, exams, admissions, mat hours | Syllabus, tournaments and sparring records absent. |
| Yoga, dance, cricket, football and basketball, swimming | Labels only | terminology and level labels | Every category-specific workflow is planned. |
| Booking and waitlist | Absent | — | Core need for yoga, dance, gym classes, nets, courts and lanes. |
