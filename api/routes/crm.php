<?php
/**
 * CRM Enquiries / Leads / Follow-ups API routes.
 */

require_once __DIR__ . '/../../includes/services/crm.php';
require_once __DIR__ . '/../../includes/business_categories.php';

function handleCrmRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    // GET /enquiries/pipeline — dashboard summary
    if ($path === '/enquiries/pipeline' && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($_GET['branch'] ?? 'all'));
        $scopedBranchIds = null;
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            if ($branchId !== 'all') {
                assertBranchAccess($user, $branchId);
            } else {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $scopedBranchIds = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (count($scopedBranchIds) === 1) $branchId = $scopedBranchIds[0];
                }
            }
        }
        jsonResponse([
            'success' => true,
            'pipeline' => enquiryPipelineSummary($db, $instId, $branchId, $scopedBranchIds),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // GET /enquiries
    if ($path === '/enquiries' && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($_GET['branch'] ?? 'all'));
        $scopedBranchIds = null;
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            if ($branchId !== 'all') {
                assertBranchAccess($user, $branchId);
            } else {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $scopedBranchIds = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (empty($scopedBranchIds)) $scopedBranchIds = ['__none__'];
                }
            }
        }
        $filters = [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'branchIds' => $scopedBranchIds,
            'status' => $_GET['status'] ?? null,
            'assignedTo' => $_GET['assignedTo'] ?? null,
            'q' => $_GET['q'] ?? null,
            'dueFollowUps' => !empty($_GET['due']),
            'limit' => (int)($_GET['limit'] ?? 200)
        ];
        jsonResponse([
            'success' => true,
            'enquiries' => listEnquiries($db, $filters),
            'pipeline' => enquiryPipelineSummary($db, $instId, $branchId, $scopedBranchIds),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // GET /enquiries/{id}
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $enq = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$enq) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $enq['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        jsonResponse([
            'success' => true,
            'enquiry' => $enq,
            'activities' => listEnquiryActivities($db, $enq['id']),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // POST /enquiries
    if ($path === '/enquiries' && $method === 'POST') {
        $user = requirePermission('enquiries', 'create');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $branchId = trim((string)($body['branchId'] ?? ($user['activeBranchId'] ?? $user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)))) ?: oxyfitResolveDefaultBranchId($db, $instId);
        assertBranchAccess($user, $branchId);
        $body['institutionId'] = $instId;
        $body['branchId'] = $branchId;
        try {
            $enq = createEnquiry($db, $body, $user);
            logAudit('enquiries', 'created', 'enquiry', $enq['id'], "Enquiry {$enq['enquiryId']} created for {$enq['name']}.", $body, $user);
            jsonResponse(['success' => true, 'enquiry' => $enq], 201);
        } catch (EnquiryDuplicateException $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage(), 'duplicate' => true, 'duplicates' => $e->duplicates], 409);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (Throwable $e) {
            error_log('[CRM create] ' . $e->getMessage());
            jsonError('Could not register the enquiry. Please try again.', 500);
        }
    }

    // POST /enquiries/{id}/update  | PATCH /enquiries/{id}
    if ((preg_match('#^/enquiries/([A-Za-z0-9_-]+)/update$#', $path, $m) && $method === 'POST')
        || (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PATCH', 'PUT'], true))) {
        $user = requirePermission('enquiries', 'edit');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        if (!empty($body['branchId'])) assertBranchAccess($user, $body['branchId']);
        try {
            $enq = updateEnquiry($db, $existing['id'], $body, $user);
            logAudit('enquiries', 'updated', 'enquiry', $enq['id'], "Enquiry {$enq['enquiryId']} updated.", $body, $user);
            jsonResponse(['success' => true, 'enquiry' => $enq, 'activities' => listEnquiryActivities($db, $enq['id'])]);
        } catch (Throwable $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // POST /enquiries/{id}/follow-up
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/follow-up$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'edit');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $nextStatus = normalizeEnquiryStatus($body['status'] ?? ($existing['status'] === 'new' ? 'follow_up' : $existing['status']));
        $patch = [
            'status' => $nextStatus,
            'nextFollowUpAt' => $body['nextFollowUpAt'] ?? null,
            'activityNote' => $body['note'] ?? 'Follow-up recorded.',
            'activityType' => 'follow_up',
            'channel' => $body['channel'] ?? 'call',
            'markContacted' => true
        ];
        if (!empty($body['assignedTo'])) $patch['assignedTo'] = $body['assignedTo'];
        try {
            $enq = updateEnquiry($db, $existing['id'], $patch, $user);
        } catch (Throwable $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
        jsonResponse(['success' => true, 'enquiry' => $enq, 'activities' => listEnquiryActivities($db, $enq['id'])]);
    }

    // POST /enquiries/{id}/convert
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/convert$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'approve');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        oxyfitRequireModuleEnabled($db, 'admissions', (string)($existing['institutionId'] ?? $instId));
        try {
            $result = convertEnquiryToAdmission($db, $existing['id'], $user, $body);
            if (empty($result['alreadyConverted'])) {
                logAudit('enquiries', 'converted', 'enquiry', $existing['id'], "Enquiry converted to admission {$result['admissionId']}.", ['admissionId' => $result['admissionId'] ?? null], $user);
            }
            jsonResponse(['success' => true] + $result);
        } catch (Throwable $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // POST /enquiries/{id}/lose
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/lose$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'reject');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $enq = updateEnquiry($db, $existing['id'], [
            'status' => 'lost',
            'lostReason' => $body['reason'] ?? ($body['lostReason'] ?? 'Not interested'),
            'activityNote' => $body['note'] ?? ('Marked lost: ' . ($body['reason'] ?? 'Not interested')),
            'activityType' => 'lost'
        ], $user);
        logAudit('enquiries', 'lost', 'enquiry', $existing['id'], 'Enquiry marked lost.', ['reason' => (string)($enq['lostReason'] ?? '')], $user);
        jsonResponse(['success' => true, 'enquiry' => $enq]);
    }

    // DELETE /enquiries/{id}
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requirePermission('enquiries', 'delete');
        $instId = $user['institutionId'] ?? 'inst_default';
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        // Leads are archived, never hard-deleted, so ownership, activity and commission history survive.
        $now = date('c');
        $db->prepare("UPDATE enquiries SET status = 'archived', archivedAt = COALESCE(archivedAt, ?), updatedAt = ? WHERE id = ?")->execute([$now, $now, $existing['id']]);
        addEnquiryActivity($db, ['enquiryId' => $existing['id'], 'institutionId' => $existing['institutionId'], 'branchId' => $existing['branchId'] ?? 'HQ', 'activityType' => 'archived', 'statusFrom' => $existing['status'] ?? null, 'statusTo' => 'archived', 'note' => 'Enquiry archived.'], $user);
        logAudit('enquiries', 'archived', 'enquiry', $existing['id'], "Enquiry {$existing['enquiryId']} archived.", ['previousStatus' => $existing['status'] ?? null], $user);
        jsonResponse(['success' => true, 'archived' => true]);
    }
}
