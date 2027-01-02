<?php
/**
 * OxyFit - Authenticator recovery for an account whose MFA device was lost.
 *
 * Server shell access is the authorisation: this script refuses to run over HTTP. It clears the
 * account's authenticator, signs out every session of that account and writes an audit entry.
 * Accounts under the MFA mandate must enrol a new authenticator at their next sign-in.
 *
 * Usage:
 *   php scripts/reset_mfa.php --username=<username> [--institution=<institutionId>] --reason="<ticket or reason>"
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

$opts = getopt('', ['username:', 'institution::', 'reason:']);
$username = trim((string)($opts['username'] ?? ''));
$institution = trim((string)($opts['institution'] ?? ''));
$reason = trim((string)($opts['reason'] ?? ''));
if ($username === '' || mb_strlen($reason) < 4) {
    fwrite(STDERR, "Usage: php scripts/reset_mfa.php --username=<username> [--institution=<institutionId>] --reason=\"<ticket or reason>\"\n");
    exit(2);
}
$db = getDB();
if (!$db) {
    fwrite(STDERR, "Database connection unavailable.\n");
    exit(1);
}
$sql = 'SELECT * FROM users WHERE username = ?' . ($institution !== '' ? ' AND institutionId = ?' : '');
$st = $db->prepare($sql);
$st->execute($institution !== '' ? [$username, $institution] : [$username]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
if (count($rows) !== 1) {
    fwrite(STDERR, count($rows) === 0 ? "No account matches that username.\n" : "Several organisations use that username; pass --institution.\n");
    exit(1);
}
$user = $rows[0];
$db->prepare('UPDATE users SET mfaEnabled = 0, mfaSecret = NULL, mfaEnabledAt = NULL, updatedAt = ? WHERE id = ?')->execute([date('c'), $user['id']]);
revokeUserSessions($db, (string)$user['id']);
$operator = trim((string)(getenv('SUDO_USER') ?: getenv('USER') ?: 'shell'));
logAudit('security', 'mfa_reset_recovery', 'user', (string)$user['id'], "Authenticator cleared from the server console for '{$user['username']}'.", ['reason' => mb_substr($reason, 0, 240), 'operator' => mb_substr($operator, 0, 60)], ['id' => 'system', 'username' => 'console', 'role' => 'system'], (string)($user['institutionId'] ?? ''), (string)($user['branchId'] ?? ''));
$mandatory = function_exists('oxyfitMfaMandatoryFor') && oxyfitMfaMandatoryFor($user, $db);
echo "Authenticator cleared and sessions signed out for {$user['username']}." . ($mandatory ? ' A new authenticator must be enrolled at the next sign-in.' : '') . "\n";
