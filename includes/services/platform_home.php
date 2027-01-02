<?php
/**
 * ROOT platform console home: platform health across every tenant, in the same payload shape as
 * oxyfitRoleHome() so the browser renders it with the shared dashboard cards. ROOT only.
 */

require_once __DIR__ . '/role_dashboards.php';
require_once __DIR__ . '/../versioning.php';

function oxyfitPlatformHomeAge(?string $iso): ?int {
    if ($iso === null || $iso === '') return null;
    $t = strtotime($iso);
    return $t === false ? null : max(0, (int)floor((time() - $t) / 86400));
}

function oxyfitPlatformHome(PDO $db, array $user): array {
    $p = oxyfitDashPlatform($db);
    $ver = oxyfitVersionStatus($db);
    $backupAge = oxyfitPlatformHomeAge($p['backup']['createdAt'] ?? null);
    $backupOk = $p['backup'] !== null && strtolower((string)($p['backup']['status'] ?? '')) !== 'failed';
    $deliveryFailures = (int)$p['errors24h']['emailFailures'] + (int)$p['errors24h']['whatsappFailures'] + (int)$p['errors24h']['workflowFailures'];
    $t = $p['tenants'];

    $kpis = [
        ['key' => 'tenants_active', 'label' => 'Active tenants', 'icon' => 'domain', 'format' => 'number', 'value' => $t['active'],
            'hint' => $t['total'] . ' total · ' . $t['suspended'] . ' suspended', 'tone' => 'default', 'link' => ['kind' => 'admin', 'sec' => 'subscription']],
        ['key' => 'members_all', 'label' => 'Members on the platform', 'icon' => 'groups', 'format' => 'number', 'value' => $p['usage']['members'],
            'hint' => $p['usage']['branches'] . ' branches across all tenants.', 'tone' => 'default'],
        ['key' => 'staff_all', 'label' => 'Tenant user accounts', 'icon' => 'badge', 'format' => 'number', 'value' => $p['usage']['users'],
            'hint' => 'Sign-in accounts excluding ROOT.', 'tone' => 'default', 'link' => ['kind' => 'admin', 'sec' => 'users']],
        ['key' => 'checkins_24h', 'label' => 'Check-ins (24 h)', 'icon' => 'how_to_reg', 'format' => 'number', 'value' => $p['usage']['checkIns24h'],
            'hint' => 'Attendance recorded across all tenants.', 'tone' => 'default'],
        ['key' => 'version', 'label' => 'Running version', 'icon' => 'deployed_code', 'format' => 'text', 'value' => 'v' . $ver['appVersion'],
            'hint' => $ver['message'], 'tone' => $ver['compatible'] ? ($ver['state'] === 'current' ? 'default' : 'warning') : 'danger',
            'attention' => !$ver['compatible'] || $ver['state'] !== 'current', 'link' => ['kind' => 'admin', 'sec' => 'deployment']],
        ['key' => 'backup', 'label' => 'Last backup', 'icon' => 'backup', 'format' => 'text',
            'value' => $p['backup'] === null ? 'None recorded' : ($backupAge === 0 ? 'Today' : $backupAge . ($backupAge === 1 ? ' day ago' : ' days ago')),
            'hint' => $p['backup'] === null ? 'Take a verified backup before the next upgrade.' : ucfirst((string)($p['backup']['backupType'] ?? 'backup')) . ' · ' . ((string)($p['backup']['status'] ?? '') ?: 'recorded') . (!empty($p['backup']['verifiedAt']) ? ' · verified' : ''),
            'tone' => (!$backupOk || $backupAge === null || $backupAge > 7) ? 'warning' : 'default',
            'attention' => !$backupOk || $backupAge === null || $backupAge > 7, 'link' => ['kind' => 'admin', 'sec' => 'deployment']],
        ['key' => 'jobs_failed', 'label' => 'Failed background jobs', 'icon' => 'sync_problem', 'format' => 'number', 'value' => $p['jobs']['failed'],
            'hint' => $p['jobs']['failed24h'] . ' in the last 24 h · ' . $p['jobs']['pending'] . ' pending.', 'tone' => $p['jobs']['failed'] > 0 ? 'danger' : 'default',
            'link' => ['kind' => 'admin', 'sec' => 'alerts']],
        ['key' => 'delivery_failures', 'label' => 'Delivery failures (24 h)', 'icon' => 'mark_email_unread', 'format' => 'number', 'value' => $deliveryFailures,
            'hint' => 'Email ' . $p['errors24h']['emailFailures'] . ' · WhatsApp ' . $p['errors24h']['whatsappFailures'] . ' · workflows ' . $p['errors24h']['workflowFailures'] . '.',
            'tone' => $deliveryFailures > 0 ? 'warning' : 'default', 'link' => ['kind' => 'admin', 'sec' => 'alerts']],
        ['key' => 'failed_logins', 'label' => 'Failed sign-ins (24 h)', 'icon' => 'gpp_maybe', 'format' => 'number', 'value' => $p['security24h']['failedLogins'],
            'hint' => $p['security24h']['permissionDenied'] . ' permission denials · ' . $p['security24h']['rootActions'] . ' ROOT actions.',
            'tone' => $p['security24h']['failedLogins'] >= 10 ? 'warning' : 'default', 'link' => ['kind' => 'admin', 'sec' => 'security']],
        ['key' => 'demo_tenants', 'label' => 'Tenants with demo data', 'icon' => 'science', 'format' => 'number', 'value' => $p['demo']['tenantsWithDemoData'],
            'hint' => 'Marked demo records, isolated from customer data.', 'tone' => 'default', 'link' => ['kind' => 'admin', 'sec' => 'demo-data']],
        ['key' => 'integrations', 'label' => 'Tenants with email', 'icon' => 'alternate_email', 'format' => 'number', 'value' => $p['integrations']['smtpConfigured'],
            'hint' => 'WhatsApp ' . $p['integrations']['whatsappConfigured'] . ' · validated gateways ' . $p['integrations']['paymentGatewaysValidated'] . '.', 'tone' => 'default',
            'link' => ['kind' => 'admin', 'sec' => 'smtp']],
    ];

    $tenants = oxyfitDashRows($db, "SELECT id, name, code, status, plan, createdAt FROM institutions ORDER BY createdAt DESC LIMIT 6", []);
    $jobs = oxyfitDashRows($db, "SELECT jobType, attempts, createdAt, completedAt FROM job_queue WHERE status = 'failed' ORDER BY createdAt DESC LIMIT 6", []);
    $upgrades = array_slice(oxyfitVersionUpgradeHistory($db, 6), 0, 6);

    $lists = [
        ['key' => 'tenants', 'title' => 'Newest tenants', 'icon' => 'domain', 'empty' => 'No tenants yet.', 'link' => ['kind' => 'admin', 'sec' => 'subscription'],
            'items' => array_map(static fn($r) => ['title' => (string)($r['name'] ?? $r['id']), 'meta' => trim(((string)($r['code'] ?? '')) . ' · ' . ucfirst((string)($r['plan'] ?? '')) . ' · since ' . substr((string)($r['createdAt'] ?? ''), 0, 10), ' ·'), 'status' => (string)($r['status'] ?? 'active')], $tenants)],
        ['key' => 'failed_jobs', 'title' => 'Failed background jobs', 'icon' => 'sync_problem', 'empty' => 'No failed jobs.', 'link' => ['kind' => 'admin', 'sec' => 'alerts'],
            'items' => array_map(static fn($r) => ['title' => (string)$r['jobType'], 'meta' => 'Queued ' . substr((string)$r['createdAt'], 0, 16) . ' · ' . (int)$r['attempts'] . ' attempts', 'status' => 'failed'], $jobs)],
        ['key' => 'upgrades', 'title' => 'Version history', 'icon' => 'history', 'empty' => 'No upgrades recorded yet.', 'link' => ['kind' => 'admin', 'sec' => 'deployment'],
            'items' => array_map(static fn($r) => ['title' => trim(((string)($r['fromVersion'] ?? '') !== '' ? 'v' . $r['fromVersion'] . ' → ' : '') . 'v' . (string)($r['toVersion'] ?? '')), 'meta' => ucfirst(str_replace('_', ' ', (string)($r['method'] ?? ''))) . ' · ' . substr((string)($r['recordedAt'] ?? ''), 0, 16), 'status' => (string)($r['status'] ?? '')], $upgrades)],
    ];

    return [
        'profile' => ['key' => 'root', 'label' => 'Platform administrator', 'description' => 'Platform health across every tenant: releases, jobs, delivery, security and backups.'],
        'user' => ['name' => trim((string)(($user['name'] ?? '') ?: ($user['username'] ?? ''))), 'branchId' => ''],
        'terms' => ['member' => 'Member', 'memberPlural' => 'Members'],
        'scope' => ['branch' => 'all', 'label' => 'All tenants', 'visibility' => 'platform'],
        'kpis' => $kpis,
        'actions' => [
            ['key' => 'open_tenants', 'label' => 'Tenants & plans', 'icon' => 'domain'],
            ['key' => 'open_deployment', 'label' => 'Deployment & backups', 'icon' => 'deployed_code'],
            ['key' => 'open_alerts', 'label' => 'Notifications & alerts', 'icon' => 'notifications_active'],
            ['key' => 'open_security', 'label' => 'Security policy', 'icon' => 'shield_lock'],
            ['key' => 'open_bug_tracker', 'label' => 'Bug tracker', 'icon' => 'bug_report'],
        ],
        'lists' => $lists,
        'trend' => null,
        'branches' => [],
        'generatedAt' => date('c'),
    ];
}
