<?php
/**
 * Shared booking routes: bookable sessions, member bookings and waitlist, class packs,
 * bookable resources and coaching batches.
 *
 * Route availability (category, plan, tenant/branch switches, dependencies) is enforced by the
 * platform feature gate before this handler runs. Handlers keep the RBAC permission checks and
 * member self-service ownership checks.
 */

require_once __DIR__ . '/../../includes/services/booking.php';

function oxyfitBookingJsonErrors(callable $fn): void {
    try {
        $fn();
    } catch (OxyfitBookingException $e) {
        jsonError(oxyfitPublicErrorMessage($e), $e->statusCode, array_merge(['code' => $e->errorCode], $e->extra));
    } catch (InvalidArgumentException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 400);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, '403 Forbidden') === 0) jsonError($msg, 403);
        if (stripos($msg, 'not found') !== false) jsonError(oxyfitPublicErrorMessage($e), 404);
        jsonError(oxyfitPublicErrorMessage($e), 400);
    } catch (PDOException $e) {
        if (preg_match('/unique|duplicate/i', $e->getMessage())) {
            jsonError('This record already exists.', 409, ['code' => 'duplicate']);
        }
        throw $e;
    }
}

function handleBookingRoutes($path, $method) {
    if ($path !== '/booking' && strpos($path, '/booking/') !== 0) return;
    $db = getDB();
    if (!$db) return;
    oxyfitBookingJsonErrors(function () use ($db, $path, $method) {
        oxyfitBookingDispatch($db, $path, $method);
    });
}

function oxyfitBookingDispatch(PDO $db, string $path, string $method): void {
    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? getJsonBody() : [];
    $id = '[A-Za-z0-9_.-]+';

    // ---- Bookable sessions ----
    if ($path === '/booking/sessions') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true] + oxyfitBookingSessionList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('schedules', 'create');
            jsonResponse(['success' => true, 'session' => oxyfitBookingSessionSave($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/sessions/({$id})/book$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true, 'booking' => oxyfitBookingBook($db, $user, $m[1], $body)], 201);
    }
    if (preg_match("#^/booking/sessions/({$id})$#", $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            $session = oxyfitBookingLoadSession($db, oxyfitBookingInst($user), $m[1]);
            oxyfitBookingBranchAssert($db, $user, $session['branchId']);
            jsonResponse(['success' => true, 'session' => $session]);
        }
        if ($method === 'PUT') {
            $user = requirePermission('schedules', 'edit');
            jsonResponse(['success' => true, 'session' => oxyfitBookingSessionSave($db, $user, ['id' => $m[1]] + $body)]);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('schedules', 'manage');
            jsonResponse(['success' => true, 'session' => oxyfitBookingSessionDelete($db, $user, $m[1])]);
        }
    }

    // ---- Session bookings ----
    if ($path === '/booking/bookings' && $method === 'GET') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true] + oxyfitBookingList($db, $user, $_GET));
    }
    if (preg_match("#^/booking/bookings/({$id})/cancel$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true] + oxyfitBookingCancel($db, $user, $m[1], (string)($body['reason'] ?? '')));
    }

    // ---- Waitlist ----
    if ($path === '/booking/waitlist') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true] + oxyfitBookingWaitlistList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true, 'waitlist' => oxyfitBookingWaitlistJoin($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/waitlist/({$id})/cancel$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true, 'waitlist' => oxyfitBookingWaitlistCancel($db, $user, $m[1], (string)($body['reason'] ?? ''))]);
    }

    // ---- Class packs ----
    if ($path === '/booking/packs') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true] + oxyfitBookingPackList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('schedules', 'create');
            jsonResponse(['success' => true, 'pack' => oxyfitBookingPackSave($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/packs/({$id})/sell$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'view');
        if (oxyfitBookingIsMember($user)) jsonError('403 Forbidden. Staff access required to sell class packs.', 403);
        jsonResponse(['success' => true, 'memberPack' => oxyfitBookingPackSell($db, $user, $m[1], $body)], 201);
    }
    if (preg_match("#^/booking/packs/({$id})$#", $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            $pack = oxyfitBookingLoadPack($db, oxyfitBookingInst($user), $m[1]);
            oxyfitBookingBranchAssert($db, $user, $pack['branchId']);
            jsonResponse(['success' => true, 'pack' => $pack]);
        }
        if ($method === 'PUT') {
            $user = requirePermission('schedules', 'edit');
            jsonResponse(['success' => true, 'pack' => oxyfitBookingPackSave($db, $user, ['id' => $m[1]] + $body)]);
        }
    }
    if ($path === '/booking/member-packs' && $method === 'GET') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true] + oxyfitBookingMemberPackList($db, $user, $_GET));
    }
    if (preg_match("#^/booking/member-packs/({$id})/refund$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'edit');
        jsonResponse(['success' => true] + oxyfitBookingMemberPackRefund($db, $user, $m[1], $body));
    }

    // ---- Bookable resources ----
    if ($path === '/booking/resources') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true] + oxyfitBookingResourceList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('schedules', 'create');
            jsonResponse(['success' => true, 'resource' => oxyfitBookingResourceSave($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/resources/({$id})$#", $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            $resource = oxyfitBookingLoadResource($db, oxyfitBookingInst($user), $m[1]);
            oxyfitBookingBranchAssert($db, $user, $resource['branchId']);
            jsonResponse(['success' => true, 'resource' => $resource]);
        }
        if ($method === 'PUT') {
            $user = requirePermission('schedules', 'edit');
            jsonResponse(['success' => true, 'resource' => oxyfitBookingResourceSave($db, $user, ['id' => $m[1]] + $body)]);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('schedules', 'manage');
            jsonResponse(['success' => true, 'resource' => oxyfitBookingResourceDelete($db, $user, $m[1])]);
        }
    }
    if ($path === '/booking/resource-bookings') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true] + oxyfitBookingResourceBookings($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('schedules', 'view');
            jsonResponse(['success' => true, 'resourceBooking' => oxyfitBookingResourceBook($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/resource-bookings/({$id})/cancel$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('schedules', 'view');
        jsonResponse(['success' => true, 'resourceBooking' => oxyfitBookingResourceCancel($db, $user, $m[1], (string)($body['reason'] ?? ''))]);
    }

    // ---- Coaching batches ----
    if ($path === '/booking/batches') {
        if ($method === 'GET') {
            $user = requirePermission('batches', 'view');
            jsonResponse(['success' => true] + oxyfitBookingBatchList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('batches', 'create');
            jsonResponse(['success' => true, 'batch' => oxyfitBookingBatchSave($db, $user, $body)], 201);
        }
    }
    if (preg_match("#^/booking/batches/({$id})/members/({$id})/restore$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('batches', 'edit');
        jsonResponse(['success' => true, 'member' => oxyfitBookingBatchRestoreMember($db, $user, $m[1], $m[2])]);
    }
    if (preg_match("#^/booking/batches/({$id})/members/({$id})$#", $path, $m) && $method === 'DELETE') {
        $user = requirePermission('batches', 'edit');
        jsonResponse(['success' => true, 'member' => oxyfitBookingBatchRemoveMember($db, $user, $m[1], $m[2], (string)($body['reason'] ?? '') . (string)($_GET['reason'] ?? ''))]);
    }
    if (preg_match("#^/booking/batches/({$id})/members$#", $path, $m) && $method === 'POST') {
        $user = requirePermission('batches', 'edit');
        jsonResponse(['success' => true, 'member' => oxyfitBookingBatchAssignMember($db, $user, $m[1], $body)], 201);
    }
    if (preg_match("#^/booking/batches/({$id})$#", $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('batches', 'view');
            jsonResponse(['success' => true, 'batch' => oxyfitBookingBatchGet($db, $user, $m[1])]);
        }
        if ($method === 'PUT') {
            $user = requirePermission('batches', 'edit');
            jsonResponse(['success' => true, 'batch' => oxyfitBookingBatchSave($db, $user, ['id' => $m[1]] + $body)]);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('batches', 'manage');
            jsonResponse(['success' => true, 'batch' => oxyfitBookingBatchDelete($db, $user, $m[1])]);
        }
    }
}
