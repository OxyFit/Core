<?php
// OxyFit - global record search and role home dashboard APIs.

require_once __DIR__ . '/../../includes/services/global_search.php';
require_once __DIR__ . '/../../includes/services/role_home.php';

function handleWorkspaceRoutes($path, $method) {
    if ($path !== '/search' && $path !== '/dashboard/home') return;
    if ($method !== 'GET') jsonError('Method not allowed.', 405);
    $user = requireAuth();
    $db = getDB();
    if (!$db) jsonError('Database unavailable.', 503);

    if ($path === '/search') {
        if (isMemberPortalRole($user['role'] ?? '')) {
            jsonError('Record search is not available in the member portal.', 403);
        }
        if (!checkRateLimit('search:' . ($user['id'] ?? getClientIp()), 120, 60)) {
            jsonError('Too many searches. Please wait a moment.', 429);
        }
        $q = (string)($_GET['q'] ?? '');
        $types = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['types'] ?? '')))));
        $limit = (int)($_GET['limit'] ?? 5);
        $offset = (int)($_GET['offset'] ?? 0);
        try {
            jsonResponse(['success' => true] + oxyfitGlobalSearch($db, $user, $q, $types, $limit, $offset));
        } catch (Throwable $e) {
            error_log('[Global search] ' . $e->getMessage());
            jsonError('Search could not be completed. Please try again.', 500);
        }
    }

    if (isMemberPortalRole($user['role'] ?? '')) {
        jsonError('Members use the member portal dashboard.', 403);
    }
    if (!checkRateLimit('home:' . ($user['id'] ?? getClientIp()), 60, 60)) {
        jsonError('Too many requests. Please wait a moment.', 429);
    }
    if (isRootUser($user)) {
        require_once __DIR__ . '/../../includes/services/platform_home.php';
        try {
            jsonResponse(['success' => true, 'home' => oxyfitPlatformHome($db, $user)]);
        } catch (Throwable $e) {
            error_log('[Platform home] ' . $e->getMessage());
            jsonError('The platform dashboard could not be loaded. Please try again.', 500);
        }
    }
    $branch = trim((string)($_GET['branch'] ?? 'all'));
    try {
        jsonResponse(['success' => true, 'home' => oxyfitRoleHome($db, $user, $branch === '' ? 'all' : $branch)]);
    } catch (Throwable $e) {
        error_log('[Role home] ' . $e->getMessage());
        jsonError('The dashboard could not be loaded. Please try again.', 500);
    }
}
