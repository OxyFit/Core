<?php
// Least-privilege application database account for MySQL/MariaDB installs.
//
// The credential typed into the installer may be a database administrator (for example the MySQL
// root account). It is used only to provision: when it can create users, a dedicated application
// account limited to the OxyFit database is created, verified and written to config/database.php.
// When it cannot (typical cPanel database users, which are already limited), it is kept as the
// application account. The administrator credential itself is never persisted by this helper.

/** Privileges the application needs on its own database: data access plus additive schema migrations. */
function oxyfitAppDbPrivileges(): array {
    return ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES', 'CREATE TEMPORARY TABLES', 'LOCK TABLES'];
}

function oxyfitAppDbGeneratePassword(): string {
    // Mixed classes satisfy validate_password MEDIUM/STRONG; no quote or backslash characters.
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < 28; $i++) $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $out . 'Aa7#' . $alphabet[random_int(0, strlen($alphabet) - 1)];
}

/**
 * Create and verify a dedicated application account.
 * Returns ['ok' => bool, 'created' => bool, 'username' => string, 'password' => string, 'host' => string, 'reason' => string].
 * On ok=false the caller keeps the supplied account; nothing is left half-created.
 */
function oxyfitProvisionAppDbUser(PDO $adminPdo, array $conn): array {
    $fail = static fn(string $reason): array => ['ok' => false, 'created' => false, 'username' => '', 'password' => '', 'host' => '', 'reason' => $reason];
    $driver = strtolower((string)$adminPdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    if ($driver !== 'mysql') return $fail('Not a MySQL/MariaDB database.');
    $dbName = (string)($conn['name'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $dbName)) return $fail('Database name is not eligible for a scoped grant.');

    try {
        $seenAs = (string)$adminPdo->query('SELECT USER()')->fetchColumn();
    } catch (Throwable $e) {
        return $fail('Could not read the connected account.');
    }
    $clientHost = substr($seenAs, strrpos($seenAs, '@') !== false ? strrpos($seenAs, '@') + 1 : strlen($seenAs));
    if ($clientHost === '' || !preg_match('/^[A-Za-z0-9._:%-]{1,255}$/', $clientHost)) return $fail('Could not determine the application host.');

    if (!oxyfitDbAccountCanCreateUsers($adminPdo)) {
        return $fail('The supplied account cannot create users, so it is used as the application account.');
    }

    $username = 'oxyfit_app_' . bin2hex(random_bytes(4));
    $password = oxyfitAppDbGeneratePassword();
    $account = $adminPdo->quote($username) . '@' . $adminPdo->quote($clientHost);
    $created = false;
    try {
        $adminPdo->exec('CREATE USER ' . $account . ' IDENTIFIED BY ' . $adminPdo->quote($password));
        $created = true;
        $adminPdo->exec('GRANT ' . implode(', ', oxyfitAppDbPrivileges()) . ' ON `' . str_replace('`', '', $dbName) . '`.* TO ' . $account);
        $check = new PDO(
            'mysql:host=' . (string)$conn['host'] . ';port=' . (string)$conn['port'] . ';dbname=' . $dbName . ';charset=utf8mb4',
            $username,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );
        $check->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $check = null;
    } catch (Throwable $e) {
        if ($created) {
            try { $adminPdo->exec('DROP USER ' . $account); } catch (Throwable $ignored) {}
        }
        return $fail('Dedicated account could not be created or verified; the supplied account is used instead.');
    }
    return ['ok' => true, 'created' => true, 'username' => $username, 'password' => $password, 'host' => $clientHost, 'reason' => ''];
}

/** True when the connected account holds CREATE USER (directly or via ALL PRIVILEGES on *.*). */
function oxyfitDbAccountCanCreateUsers(PDO $pdo): bool {
    try {
        foreach ($pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            $g = strtoupper((string)$grant);
            if (strpos($g, ' ON *.* ') === false) continue;
            if (strpos($g, 'ALL PRIVILEGES') !== false || strpos($g, 'CREATE USER') !== false) return true;
        }
    } catch (Throwable $e) {
        return false;
    }
    return false;
}
