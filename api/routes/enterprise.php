<?php
/**
 * Enterprise route dispatcher: CRM teams/handover/automation/reports, PT confirmation
 * workflow & finance, payroll, customer invoices, geolocation administration and
 * role-specific dashboards.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/enterprise_crm.php';
require_once __DIR__ . '/enterprise_pt.php';
require_once __DIR__ . '/enterprise_finance.php';
require_once __DIR__ . '/enterprise_admin.php';
require_once __DIR__ . '/enterprise_growth.php';

function handleEnterpriseRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;
    try {
        handleEnterpriseCrmRoutes($path, $method);
        handleEnterprisePtRoutes($path, $method);
        handleEnterpriseFinanceRoutes($path, $method);
        handleEnterpriseAdminRoutes($path, $method);
        handleEnterpriseGrowthRoutes($path, $method);
    } catch (GeoRestrictionException $e) {
        jsonResponse(array_merge([
            'success' => false,
            'error' => $e->getMessage(),
            'geoRequired' => true,
            'restricted' => true,
        ], $e->meta), 403);
    } catch (InvalidArgumentException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 400);
    } catch (PDOException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 500);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, '403 Forbidden') === 0) {
            jsonError($msg, 403);
        }
        if (stripos($msg, 'not found') !== false) {
            jsonError($msg, 404);
        }
        jsonError($msg, 400);
    }
}
