<?php
/**
 * Central feature registry and configuration resolution for the category-driven platform.
 *
 * A feature is available to a request only when every layer allows it, in this order:
 *   1. platform      feature exists, has shipped, and is not switched off by the platform operator
 *   2. category      the tenant's business category is compatible
 *   3. subscription  the tenant is active and its SaaS plan includes the feature
 *   4. tenant        the organisation has not disabled it (module list or feature list)
 *   5. branch        the active branch has not disabled it
 *   6. dependency    every feature it depends on is available
 *   7. role          the user holds the feature's permission (ROOT passes this layer only)
 * A lower layer can only narrow what a higher layer allows. User preferences never enable a feature.
 */

require_once __DIR__ . '/../business_categories.php';

const OXYFIT_FEATURE_LAYERS = ['platform', 'category', 'subscription', 'tenant', 'branch', 'dependency', 'role'];
const OXYFIT_FEATURE_LIVE_STATUSES = ['implemented', 'functionally_verified', 'security_verified', 'production_verified', 'externally_blocked'];
const OXYFIT_FEATURE_STATUSES = ['planned', 'specified', 'in_development', 'implemented', 'functionally_verified', 'security_verified', 'production_verified', 'externally_blocked'];

/** SaaS plans. A null limit means the institution's own maxBranches / maxStudents column applies. */
function oxyfitSaasPlans(): array {
    return [
        'starter' => ['id' => 'starter', 'name' => 'Starter', 'rank' => 1, 'limits' => ['branches' => 1, 'users' => 10, 'members' => 500]],
        'pro' => ['id' => 'pro', 'name' => 'Pro', 'rank' => 2, 'limits' => ['branches' => 5, 'users' => 50, 'members' => 5000]],
        'enterprise' => ['id' => 'enterprise', 'name' => 'Enterprise', 'rank' => 3, 'limits' => ['branches' => null, 'users' => null, 'members' => null]],
    ];
}

/** Plan key for a stored value. Empty values take the schema default (enterprise). */
function oxyfitNormalizePlan($plan): string {
    $p = strtolower(trim((string)$plan));
    return isset(oxyfitSaasPlans()[$p]) ? $p : 'enterprise';
}

function oxyfitFeatureDef(string $id, string $name, string $module, array $o = []): array {
    return [
        'id' => $id,
        'name' => $name,
        'description' => $o['description'] ?? '',
        'module' => $module,
        'categories' => $o['categories'] ?? '*',
        'dependencies' => $o['dependencies'] ?? [],
        'permission' => $o['permission'] ?? null,
        'entitlement' => $o['entitlement'] ?? 'starter',
        'entitlementByCategory' => $o['entitlementByCategory'] ?? [],
        'gateModule' => $o['gateModule'] ?? null,
        'status' => $o['status'] ?? 'implemented',
        'api' => $o['api'] ?? [],
        'tables' => $o['tables'] ?? [],
        'records' => $o['records'] ?? [],
        'view' => $o['view'] ?? null,
        'tests' => $o['tests'] ?? [],
    ];
}

function oxyfitFeatureRegistry(): array {
    static $registry = null;
    if ($registry !== null) return $registry;
    $martial = ['martial_arts'];
    $defs = [
        // ---- Members, attendance, scheduling ----
        oxyfitFeatureDef('members.directory', 'Member registration and profiles', 'members', ['permission' => ['students', 'view'], 'gateModule' => 'members', 'status' => 'functionally_verified', 'api' => ['/students'], 'tables' => ['students'], 'view' => 'directory', 'tests' => ['run_tests.php', 'test_release_gates.php']]),
        oxyfitFeatureDef('members.memberships', 'Membership renewal, freeze and reactivation', 'members', ['dependencies' => ['members.directory'], 'permission' => ['students', 'view'], 'gateModule' => 'memberships', 'status' => 'functionally_verified', 'api' => ['/memberships'], 'tables' => ['membership_events'], 'tests' => ['test_memberships.php']]),
        oxyfitFeatureDef('attendance.checkin', 'Attendance and check-in', 'attendance', ['permission' => ['attendance', 'view'], 'gateModule' => 'attendance', 'status' => 'functionally_verified', 'api' => ['/attendance'], 'tables' => ['attendance'], 'view' => 'attendance', 'tests' => ['run_tests.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('schedules.timetable', 'Class and session timetable', 'schedules', ['permission' => ['schedules', 'view'], 'gateModule' => 'schedules', 'status' => 'functionally_verified', 'api' => ['/schedules'], 'tables' => ['training_schedules'], 'view' => 'schedule', 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('booking.sessions', 'Bookable sessions and capacity', 'schedules', ['description' => 'Published sessions with server-enforced capacity, staff and member booking and cancellation.', 'permission' => ['schedules', 'view'], 'gateModule' => 'schedules', 'status' => 'functionally_verified', 'api' => ['/booking/sessions', '/booking/bookings'], 'tables' => ['bookable_sessions', 'session_bookings'], 'tests' => ['test_booking.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('booking.waitlist', 'Ordered waitlist and promotion', 'schedules', ['description' => 'A full session keeps an ordered waitlist; a cancellation promotes the next member and notifies them.', 'dependencies' => ['booking.sessions'], 'permission' => ['schedules', 'view'], 'gateModule' => 'schedules', 'status' => 'functionally_verified', 'api' => ['/booking/waitlist'], 'tables' => ['booking_waitlist'], 'tests' => ['test_booking.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('booking.packs', 'Class packs and prepaid credits', 'schedules', ['description' => 'Prepaid class packs sold to members, credits consumed on booking and returned with a ledger on cancellation or refund.', 'dependencies' => ['booking.sessions'], 'permission' => ['schedules', 'view'], 'entitlement' => 'pro', 'gateModule' => 'schedules', 'status' => 'functionally_verified', 'api' => ['/booking/packs', '/booking/member-packs'], 'tables' => ['class_packs', 'member_class_packs', 'class_pack_ledger'], 'tests' => ['test_booking.php']]),
        oxyfitFeatureDef('booking.resources', 'Bookable resources with conflict checks', 'schedules', ['description' => 'Courts, pitches, lanes, nets and rooms booked by time slot with hourly pricing and overlap refusal.', 'permission' => ['schedules', 'view'], 'entitlement' => 'pro', 'gateModule' => 'schedules', 'status' => 'functionally_verified', 'api' => ['/booking/resources', '/booking/resource-bookings'], 'tables' => ['booking_resources', 'resource_bookings'], 'tests' => ['test_booking.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('batches.management', 'Coaching batches and batch members', 'batches', ['description' => 'Age and skill batches with coach, schedule, capacity and soft member assignment history.', 'categories' => ['cricket_sports', 'football_basketball', 'swimming'], 'dependencies' => ['members.directory'], 'permission' => ['batches', 'view'], 'gateModule' => 'batches', 'status' => 'functionally_verified', 'api' => ['/booking/batches'], 'tables' => ['training_batches', 'batch_members'], 'tests' => ['test_booking.php']]),
        oxyfitFeatureDef('staff.directory', 'Staff accounts and roles', 'staff', ['permission' => ['users', 'view'], 'gateModule' => 'staff', 'status' => 'functionally_verified', 'api' => ['/users'], 'tables' => ['users'], 'view' => 'manager-users', 'tests' => ['run_tests.php', 'test_role_matrix.php']]),
        oxyfitFeatureDef('staff.attendance', 'Staff attendance', 'staff', ['dependencies' => ['staff.directory'], 'permission' => ['attendance', 'view'], 'gateModule' => 'staff', 'api' => ['/staff-attendance'], 'tables' => ['staff_attendance'], 'view' => 'staff-attendance', 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('branches.management', 'Branch management', 'branches', ['permission' => ['branches', 'view'], 'gateModule' => 'branches', 'status' => 'functionally_verified', 'api' => ['/branches'], 'tables' => ['branches'], 'view' => 'branches', 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('support.tickets', 'Support tickets', 'support', ['permission' => ['support', 'view'], 'gateModule' => 'support', 'status' => 'functionally_verified', 'api' => ['/support-tickets'], 'tables' => ['support_tickets'], 'view' => 'support', 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('forms.builder', 'Form builder and public forms', 'forms', ['permission' => ['forms', 'view'], 'status' => 'functionally_verified', 'api' => ['/forms'], 'tables' => ['dynamic_forms', 'dynamic_form_submissions'], 'view' => 'forms', 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('members.id_cards', 'Member ID cards', 'members', ['dependencies' => ['members.directory'], 'permission' => ['idcards', 'view'], 'gateModule' => 'idcards']),
        oxyfitFeatureDef('fitness.bmi', 'Body measurements and BMI tracking', 'fitness', ['permission' => ['bmi', 'view'], 'status' => 'functionally_verified', 'api' => ['/bmi'], 'tables' => ['member_bmi_records', 'member_bmi_goals'], 'view' => 'bmi', 'tests' => ['run_tests.php']]),

        // ---- Finance ----
        oxyfitFeatureDef('finance.fees', 'Payments and receipts', 'finance', ['permission' => ['financials', 'view'], 'gateModule' => 'financials', 'status' => 'functionally_verified', 'api' => ['/financials'], 'tables' => ['financials'], 'view' => 'financials', 'tests' => ['run_tests.php', 'test_release_gates.php']]),
        oxyfitFeatureDef('finance.expenses', 'Expenses and vendors', 'finance', ['permission' => ['expenses', 'view'], 'gateModule' => 'expenses', 'status' => 'functionally_verified', 'api' => ['/expenses'], 'tables' => ['expenses'], 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('finance.invoices_gst', 'GST invoices and credit notes', 'finance', ['dependencies' => ['finance.fees'], 'permission' => ['customer_invoices', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/invoices'], 'tables' => ['customer_invoices'], 'tests' => ['test_gst.php', 'test_enterprise.php']]),
        oxyfitFeatureDef('finance.refunds', 'Refunds and reconciliation', 'finance', ['dependencies' => ['finance.fees'], 'permission' => ['financials', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/refunds'], 'tables' => ['payment_refunds'], 'tests' => ['test_refunds.php']]),
        oxyfitFeatureDef('finance.online_payments', 'Online payment gateways', 'finance', ['description' => 'Stripe, Razorpay, Cashfree, BillDesk and Paytm adapters; verified with stubbed provider responses only.', 'dependencies' => ['finance.fees'], 'permission' => ['financials', 'view'], 'entitlement' => 'pro', 'status' => 'externally_blocked', 'api' => ['/public/payment-webhook'], 'tables' => ['payment_orders'], 'tests' => ['test_refunds.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('finance.coupons', 'Coupons at checkout', 'finance', ['dependencies' => ['finance.fees'], 'permission' => ['financials', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/coupons'], 'tables' => ['coupons'], 'tests' => ['test_enterprise.php', 'test_concurrency.php']]),
        oxyfitFeatureDef('finance.referrals', 'Referral programme', 'finance', ['dependencies' => ['members.directory'], 'permission' => ['financials', 'view'], 'entitlement' => 'pro', 'api' => ['/referrals'], 'tables' => ['referrals'], 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('finance.ledger', 'Ledger', 'finance', ['dependencies' => ['finance.fees'], 'permission' => ['ledger', 'view'], 'gateModule' => 'ledger', 'entitlement' => 'pro', 'api' => ['/ledger'], 'tables' => ['financial_ledger']]),
        oxyfitFeatureDef('payroll.payslips', 'Payroll and payslips', 'payroll', ['dependencies' => ['staff.directory'], 'permission' => ['payroll', 'view'], 'gateModule' => 'payroll', 'entitlement' => 'enterprise', 'status' => 'functionally_verified', 'tables' => ['staff_salaries'], 'tests' => ['test_enterprise.php', 'test_release_gates.php']]),

        // ---- CRM and communication ----
        oxyfitFeatureDef('crm.leads', 'Leads and enquiries', 'crm', ['permission' => ['enquiries', 'view'], 'gateModule' => 'enquiries', 'status' => 'functionally_verified', 'api' => ['/enquiries'], 'tables' => ['enquiries'], 'view' => 'enquiries', 'tests' => ['run_tests.php', 'test_core_platform.php']]),
        oxyfitFeatureDef('crm.pipeline', 'Sales pipeline board', 'crm', ['dependencies' => ['crm.leads'], 'permission' => ['enquiries', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/crm/board'], 'tables' => ['crm_pipeline_stages'], 'tests' => ['test_core_platform.php']]),
        oxyfitFeatureDef('crm.teams', 'Sales teams, ownership and handover', 'crm', ['dependencies' => ['crm.leads'], 'permission' => ['enquiries', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/crm/teams'], 'tables' => ['crm_teams', 'crm_handovers', 'crm_lead_ownership'], 'tests' => ['test_enterprise.php']]),
        oxyfitFeatureDef('crm.automation', 'CRM automation rules', 'crm', ['dependencies' => ['crm.leads'], 'permission' => ['enquiries', 'view'], 'entitlement' => 'pro', 'api' => ['/enterprise/crm/automation'], 'tables' => ['crm_automation_rules', 'crm_automation_runs'], 'tests' => ['test_enterprise.php']]),
        oxyfitFeatureDef('comms.email', 'Email and SMTP', 'communications', ['permission' => ['communications', 'view'], 'gateModule' => 'communications', 'status' => 'externally_blocked', 'tables' => ['email_logs']]),
        oxyfitFeatureDef('comms.whatsapp', 'WhatsApp messaging', 'communications', ['permission' => ['communications', 'view'], 'gateModule' => 'communications', 'entitlement' => 'pro', 'status' => 'externally_blocked', 'tables' => ['whatsapp_logs']]),
        oxyfitFeatureDef('workflows.automation', 'Automation workflows', 'workflows', ['permission' => ['workflows', 'view'], 'gateModule' => 'workflows', 'entitlement' => 'pro', 'api' => ['/workflows'], 'tables' => ['automation_workflows', 'workflow_execution_logs'], 'tests' => ['run_tests.php']]),

        // ---- Operations ----
        oxyfitFeatureDef('inventory.stock', 'Inventory, stock and retail sales', 'inventory', ['permission' => ['inventory', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/inventory'], 'tables' => ['inventory_products', 'inventory_sales'], 'tests' => ['test_operations.php']]),
        oxyfitFeatureDef('inventory.equipment', 'Equipment assets and maintenance', 'inventory', ['permission' => ['equipment', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/equipment'], 'tables' => ['equipment_assets', 'equipment_maintenance'], 'tests' => ['test_operations.php']]),
        oxyfitFeatureDef('reports.analytics', 'Business analytics dashboard', 'reports', ['permission' => ['dashboard', 'view'], 'status' => 'functionally_verified', 'api' => ['/enterprise/analytics'], 'tests' => ['test_core_platform.php']]),
        oxyfitFeatureDef('reports.export_centre', 'Data export centre', 'reports', ['permission' => ['reports', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/exports'], 'tables' => ['data_export_jobs'], 'tests' => ['test_operations.php', 'test_release_gates.php']]),
        oxyfitFeatureDef('audit.logs', 'Audit log', 'audit', ['permission' => ['audit_logs', 'view'], 'gateModule' => 'audit_logs', 'status' => 'functionally_verified', 'tables' => ['audit_logs'], 'tests' => ['run_tests.php']]),
        oxyfitFeatureDef('rbac.custom_roles', 'Custom roles with permission ceilings', 'rbac', ['permission' => ['custom_roles', 'view'], 'entitlement' => 'enterprise', 'status' => 'security_verified', 'api' => ['/rbac-policy/custom-role'], 'tables' => ['custom_roles'], 'tests' => ['test_role_matrix.php', 'test_release_gates.php']]),
        oxyfitFeatureDef('geo.signin_restrictions', 'Location-restricted sign-in for salespeople', 'security', ['permission' => ['settings', 'view'], 'entitlement' => 'enterprise', 'tables' => ['geo_locations'], 'tests' => ['test_enterprise_vapt.php']]),

        // ---- Personal training (shared PT capability, available to every category) ----
        oxyfitFeatureDef('pt.sessions', 'Personal training sessions', 'pt', ['permission' => ['pt', 'view'], 'entitlement' => 'pro', 'entitlementByCategory' => ['personal_training' => 'starter'], 'status' => 'functionally_verified', 'api' => ['/pt/sessions'], 'tables' => ['pt_sessions'], 'view' => 'pt', 'tests' => ['test_enterprise.php']]),
        oxyfitFeatureDef('pt.packages', 'PT packages and client invoices', 'pt', ['dependencies' => ['pt.sessions'], 'permission' => ['pt', 'view'], 'entitlement' => 'pro', 'entitlementByCategory' => ['personal_training' => 'starter'], 'status' => 'functionally_verified', 'api' => ['/enterprise/pt/packages'], 'tables' => ['pt_packages', 'pt_client_invoices'], 'tests' => ['test_enterprise.php']]),
        oxyfitFeatureDef('pt.settlements', 'Trainer settlements', 'pt', ['dependencies' => ['pt.packages'], 'permission' => ['pt', 'view'], 'entitlement' => 'pro', 'status' => 'functionally_verified', 'api' => ['/enterprise/pt/settlements'], 'tables' => ['pt_trainer_settlements'], 'tests' => ['test_enterprise.php']]),
        oxyfitFeatureDef('pt.programmes', 'Workout and diet plans', 'pt', ['dependencies' => ['pt.sessions'], 'permission' => ['pt', 'view'], 'entitlement' => 'pro', 'api' => ['/pt/diet-plans', '/pt/workout-plans'], 'tables' => ['pt_diet_plans', 'pt_workout_plans']]),

        // ---- Martial arts only ----
        oxyfitFeatureDef('martial.belt_ranks', 'Belt ranks (kyu and dan)', 'martial_arts', ['categories' => $martial, 'dependencies' => ['members.directory'], 'permission' => ['students', 'view'], 'status' => 'functionally_verified', 'api' => ['/students'], 'tables' => ['students'], 'tests' => ['test_fitness_platform.php']]),
        oxyfitFeatureDef('martial.belt_exams', 'Belt grading examinations', 'martial_arts', ['categories' => $martial, 'dependencies' => ['martial.belt_ranks'], 'permission' => ['exams', 'view'], 'gateModule' => 'exams', 'status' => 'functionally_verified', 'api' => ['/belt-exams', '/public/belt-exam'], 'tables' => ['belt_exams'], 'records' => [['table' => 'belt_exams', 'label' => 'belt examination records']], 'view' => 'belt-exam', 'tests' => ['run_tests.php', 'test_fitness_platform.php']]),
        oxyfitFeatureDef('martial.admissions', 'Admission intake and approval', 'martial_arts', ['categories' => $martial, 'dependencies' => ['members.directory'], 'permission' => ['applications', 'view'], 'gateModule' => 'admissions', 'status' => 'functionally_verified', 'api' => ['/admissions/pending', '/public/admissions'], 'tests' => ['run_tests.php', 'test_fitness_platform.php']]),
        oxyfitFeatureDef('martial.mat_hours', 'Mat hours from attendance', 'martial_arts', ['categories' => $martial, 'dependencies' => ['martial.belt_ranks', 'attendance.checkin'], 'permission' => ['attendance', 'view'], 'api' => ['/attendance'], 'tables' => ['students']]),
    ];
    $registry = [];
    foreach ($defs as $d) $registry[$d['id']] = $d;
    return $registry;
}

function oxyfitDecodeIdList($raw): array {
    $list = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($list)) return [];
    return array_values(array_unique(array_filter(array_map(fn($v) => strtolower(trim((string)$v)), $list), fn($v) => $v !== '')));
}

/** Everything the resolver needs for one tenant and branch, read once per request. */
function oxyfitFeatureContext(PDO $db, string $institutionId, ?string $branchId = null): array {
    $inst = [];
    try {
        $st = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
        $st->execute([$institutionId]);
        $inst = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` IN ('businessCategory', 'enabledModules', 'platformDisabledFeatures')")->fetchAll(PDO::FETCH_ASSOC) as $r) $cfg[$r['key']] = $r['value'];
    } catch (Throwable $e) {}
    $category = normalizeBusinessCategoryId($inst['businessCategory'] ?? ($cfg['businessCategory'] ?? 'martial_arts'));
    $branchDisabled = [];
    $resolvedBranch = null;
    if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
        try {
            $st = $db->prepare("SELECT id, code, disabledFeaturesJson FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
            $st->execute([$institutionId, $branchId, $branchId]);
            if ($b = $st->fetch(PDO::FETCH_ASSOC)) {
                $resolvedBranch = $b['id'];
                $branchDisabled = oxyfitDecodeIdList($b['disabledFeaturesJson'] ?? null);
            }
        } catch (Throwable $e) {}
    }
    return [
        'institutionId' => $institutionId,
        'institutionFound' => !empty($inst),
        'branchId' => $resolvedBranch,
        'category' => $category,
        'plan' => oxyfitNormalizePlan($inst['plan'] ?? ''),
        'tenantStatus' => strtolower((string)($inst['status'] ?? 'active')) ?: 'active',
        'enabledModules' => resolveInstitutionEnabledModules($inst ?: null, $cfg),
        'tenantDisabled' => oxyfitDecodeIdList($inst['disabledFeaturesJson'] ?? null),
        'branchDisabled' => $branchDisabled,
        'platformDisabled' => oxyfitDecodeIdList($cfg['platformDisabledFeatures'] ?? null),
        'maxBranches' => isset($inst['maxBranches']) ? (int)$inst['maxBranches'] : null,
        'maxStudents' => isset($inst['maxStudents']) ? (int)$inst['maxStudents'] : null,
    ];
}

/**
 * Evaluate one feature. Returns ['featureId', 'enabled', 'layer' => failing layer or null, 'reason', 'trace'].
 * Pass $user to include the role layer; omit it for organisation-level availability.
 */
/** Lowest plan that includes a feature for a category; a category's core workflow can sit on a lower plan. */
function oxyfitFeatureEntitlement(array $def, string $category): string {
    return $def['entitlementByCategory'][$category] ?? $def['entitlement'];
}

function oxyfitFeatureEvaluate(array $ctx, string $featureId, ?array $user = null, array $stack = []): array {
    $registry = oxyfitFeatureRegistry();
    $trace = array_fill_keys(OXYFIT_FEATURE_LAYERS, 'not_checked');
    $fail = function (string $layer, string $reason) use ($featureId, &$trace): array {
        $trace[$layer] = 'fail';
        return ['featureId' => $featureId, 'enabled' => false, 'layer' => $layer, 'reason' => $reason, 'trace' => $trace];
    };
    $def = $registry[$featureId] ?? null;
    if (!$def) return $fail('platform', 'Unknown feature.');
    if (!in_array($def['status'], OXYFIT_FEATURE_LIVE_STATUSES, true)) return $fail('platform', "{$def['name']} is not available yet.");
    if (in_array($featureId, $ctx['platformDisabled'], true)) return $fail('platform', "{$def['name']} has been switched off by the platform operator.");
    $trace['platform'] = 'pass';

    if ($def['categories'] !== '*' && !in_array($ctx['category'], (array)$def['categories'], true)) {
        return $fail('category', "{$def['name']} is not available for this type of business.");
    }
    $trace['category'] = 'pass';

    if (!$ctx['institutionFound']) return $fail('subscription', 'Organisation not found.');
    if (in_array($ctx['tenantStatus'], ['suspended', 'closed', 'inactive'], true)) return $fail('subscription', 'This organisation is not active.');
    $plans = oxyfitSaasPlans();
    $needs = oxyfitFeatureEntitlement($def, $ctx['category']);
    if (($plans[$ctx['plan']]['rank'] ?? 0) < ($plans[$needs]['rank'] ?? 99)) {
        return $fail('subscription', "{$def['name']} needs the {$plans[$needs]['name']} plan or higher.");
    }
    $trace['subscription'] = 'pass';

    if ($def['gateModule'] !== null && !in_array($def['gateModule'], $ctx['enabledModules'], true)) {
        return $fail('tenant', "The {$def['gateModule']} module is switched off for this organisation.");
    }
    if (in_array($featureId, $ctx['tenantDisabled'], true)) return $fail('tenant', "{$def['name']} is switched off for this organisation.");
    $trace['tenant'] = 'pass';

    if (in_array($featureId, $ctx['branchDisabled'], true)) return $fail('branch', "{$def['name']} is switched off for this branch.");
    $trace['branch'] = 'pass';

    foreach ($def['dependencies'] as $dep) {
        if (in_array($dep, $stack, true)) return $fail('dependency', 'Circular feature dependency.');
        $d = oxyfitFeatureEvaluate($ctx, $dep, null, array_merge($stack, [$featureId]));
        if (!$d['enabled']) return $fail('dependency', "{$def['name']} needs " . ($registry[$dep]['name'] ?? $dep) . ': ' . $d['reason']);
    }
    $trace['dependency'] = 'pass';

    if ($user !== null) {
        if ($def['permission'] !== null && !hasPermission($user, $def['permission'][0], $def['permission'][1])) {
            return $fail('role', "Your role does not include {$def['name']}.");
        }
        $trace['role'] = 'pass';
    }
    return ['featureId' => $featureId, 'enabled' => true, 'layer' => null, 'reason' => null, 'trace' => $trace];
}

function oxyfitFeatureResolveAll(array $ctx, ?array $user = null): array {
    $out = [];
    foreach (array_keys(oxyfitFeatureRegistry()) as $id) {
        $r = oxyfitFeatureEvaluate($ctx, $id, $user);
        $out[$id] = ['enabled' => $r['enabled'], 'layer' => $r['layer'], 'reason' => $r['reason']];
    }
    return $out;
}

function oxyfitFeatureContextForUser(PDO $db, array $user): array {
    return oxyfitFeatureContext($db, (string)($user['institutionId'] ?? 'inst_default'), (string)($user['activeBranchId'] ?? ($user['branchId'] ?? '')));
}

/**
 * Reject the request (403 feature_unavailable) unless every layer allows the feature for this user.
 * With $includeRole false only the organisation layers are checked and the route keeps its own permission checks.
 */
function oxyfitRequireFeature(PDO $db, array $user, string $featureId, bool $includeRole = true): void {
    $r = oxyfitFeatureEvaluate(oxyfitFeatureContextForUser($db, $user), $featureId, $includeRole ? $user : null);
    if ($r['enabled']) return;
    if ($r['layer'] === 'role' && function_exists('logAudit')) {
        logAudit('rbac', 'permission_denied', 'feature', $featureId, "Denied feature '{$featureId}' for {$user['username']} ({$user['role']}).", ['layer' => 'role'], $user);
    }
    jsonError($r['reason'], 403, ['code' => 'feature_unavailable', 'feature' => $featureId, 'layer' => $r['layer']]);
}

/** Effective limits: the plan limit, further capped by the institution's own columns. */
function oxyfitPlanLimits(array $ctx): array {
    $plan = oxyfitSaasPlans()[$ctx['plan']];
    $cap = static function ($planLimit, $column) {
        $vals = array_filter([$planLimit, ($column !== null && $column > 0) ? $column : null], fn($v) => $v !== null);
        return $vals ? min($vals) : null;
    };
    return [
        'branches' => $cap($plan['limits']['branches'], $ctx['maxBranches']),
        'members' => $cap($plan['limits']['members'], $ctx['maxStudents']),
        'users' => $plan['limits']['users'],
    ];
}

/** Reject (403 plan_limit_reached) when adding one more item would exceed the effective limit. */
function oxyfitEnforcePlanLimit(PDO $db, string $institutionId, string $limitKey, int $currentCount): void {
    $ctx = oxyfitFeatureContext($db, $institutionId);
    $limit = oxyfitPlanLimits($ctx)[$limitKey] ?? null;
    if ($limit !== null && $currentCount >= $limit) {
        $planName = oxyfitSaasPlans()[$ctx['plan']]['name'];
        jsonError("This organisation has reached its limit of {$limit} {$limitKey} on the {$planName} plan.", 403, ['code' => 'plan_limit_reached', 'limit' => $limitKey, 'max' => $limit]);
    }
}

/**
 * What switching the tenant to another category would change. Nothing is deleted by a switch:
 * records of features that become unavailable are kept and reappear if the category is switched back.
 */
function oxyfitCategorySwitchPreview(PDO $db, string $institutionId, string $toCategoryRaw): array {
    $ctx = oxyfitFeatureContext($db, $institutionId);
    $from = $ctx['category'];
    $to = normalizeBusinessCategoryId($toCategoryRaw);
    $toCtx = $ctx;
    $toCtx['category'] = $to;
    $toCtx['enabledModules'] = array_values(array_filter(getDefaultModulesForCategory($to), fn($m) => oxyfitCategorySupportsModule($to, $m)));
    $registry = oxyfitFeatureRegistry();
    $gained = [];
    $lost = [];
    $records = [];
    foreach ($registry as $id => $def) {
        $before = oxyfitFeatureEvaluate($ctx, $id)['enabled'];
        $after = oxyfitFeatureEvaluate($toCtx, $id)['enabled'];
        if ($before === $after) continue;
        if ($after) { $gained[] = ['id' => $id, 'name' => $def['name']]; continue; }
        $lost[] = ['id' => $id, 'name' => $def['name']];
        foreach ($def['records'] as $rec) {
            try {
                $st = $db->prepare("SELECT COUNT(*) FROM {$rec['table']} WHERE institutionId = ?");
                $st->execute([$institutionId]);
                $n = (int)$st->fetchColumn();
            } catch (Throwable $e) {
                $n = 0;
            }
            if ($n > 0) $records[] = ['feature' => $id, 'table' => $rec['table'], 'label' => $rec['label'], 'count' => $n];
        }
    }
    $fromTerms = getDefaultTerminologyForCategory($from);
    $toTerms = getDefaultTerminologyForCategory($to);
    $terms = [];
    foreach (['member_plural', 'staff_plural', 'branch_plural', 'class_plural', 'level', 'admission'] as $k) {
        if (($fromTerms[$k] ?? '') !== ($toTerms[$k] ?? '')) $terms[] = ['key' => $k, 'from' => $fromTerms[$k] ?? '', 'to' => $toTerms[$k] ?? ''];
    }
    $catalog = getBusinessCategoryCatalog();
    return [
        'institutionId' => $institutionId,
        'from' => ['id' => $from, 'name' => $catalog[$from]['name']],
        'to' => ['id' => $to, 'name' => $catalog[$to]['name']],
        'changes' => $from !== $to,
        'featuresGained' => $gained,
        'featuresLost' => $lost,
        'recordsHidden' => $records,
        'terminology' => $terms,
        'requiresConfirmation' => $from !== $to && !empty($lost),
        'dataPolicy' => 'No records are deleted or converted. Members, payments, invoices, attendance, documents and audit history are kept. Records of features that become unavailable are hidden and return if the category is switched back.',
    ];
}
