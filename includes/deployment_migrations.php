<?php
// OxyFit - Versioned Deployment Migration Catalog
//
// Every schema/data migration that must run through the safe ZIP deployment engine
// is declared here with a unique immutable ID, dependency/conflict metadata and a
// non-destructive implementation. Migrations are append-only: never edit or remove
// an ID after it has shipped. Add a new entry instead.
//
// Supported definition keys:
//   description      (string)  Human-readable change summary.
//   schemaVersion    (string)  Independent schema version recorded in the registry.
//   appVersion       (string)  Release version that introduced the migration (optional).
//   dependsOn        (array)   Migration IDs that must be completed first.
//   conflictsWith    (array)   Migration IDs that must not be applied together.
//   destructive      (bool)    Must be false for automatic deployment. Destructive
//                              operations require a separately authorised maintenance run.
//   transactional    (bool)    Optional override. MySQL DDL implicitly commits and is
//                              never wrapped in an unreliable transaction.
//   mysqlImplicitCommit (bool) Declares that MySQL DDL/closure performs implicit commits.
//   operations       (array)   Declarative operations: ['type' => 'sql', 'sql' => ...,
//                              'driver' => 'mysql|sqlite|both'], or ['type' => 'callable',
//                              'callback' => function(PDO $pdo, string $driver, array $ctx) {}].
//   run              (callable) Optional closure(PDO $pdo, string $driver, array $ctx): void.
//
// Declarative SQL operations are screened by oxyfitDeploymentDestructiveSqlReason() and
// automatically refused if they contain DROP/TRUNCATE/RENAME/DELETE or destructive ALTERs.

return [
    '2026_12_29_0001_deployment_engine_tables' => [
        'description' => 'Create deployment audit, release, backup and migration registry tables.',
        'schemaVersion' => '2026.12.29.1',
        'appVersion' => '2.1.0',
        'dependsOn' => [],
        'conflictsWith' => [],
        'destructive' => false,
        'transactional' => false,
        'mysqlImplicitCommit' => true,
        'run' => static function (PDO $pdo, string $driver, array $context = []): void {
            $mysql = ($driver === 'mysql');
            $tables = [];
            if ($mysql) {
                $tables['schema_migrations'] = "CREATE TABLE IF NOT EXISTS `schema_migrations` (
                    `migrationId` VARCHAR(120) NOT NULL PRIMARY KEY,
                    `appVersion` VARCHAR(40) NULL,
                    `schemaVersion` VARCHAR(60) NULL,
                    `description` TEXT NULL,
                    `checksum` VARCHAR(64) NULL,
                    `status` VARCHAR(24) NOT NULL DEFAULT 'running',
                    `startedAt` VARCHAR(40) NULL,
                    `finishedAt` VARCHAR(40) NULL,
                    `executionMs` INT NOT NULL DEFAULT 0,
                    `errorMessage` TEXT NULL,
                    `detailsJson` LONGTEXT NULL,
                    `partial` TINYINT(1) NOT NULL DEFAULT 0,
                    `appliedBy` VARCHAR(120) NULL,
                    `updatedAt` VARCHAR(40) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                $tables['deployment_runs'] = "CREATE TABLE IF NOT EXISTS `deployment_runs` (
                    `id` VARCHAR(80) NOT NULL PRIMARY KEY,
                    `mode` VARCHAR(30) NOT NULL DEFAULT 'upgrade',
                    `status` VARCHAR(30) NOT NULL DEFAULT 'running',
                    `fromVersion` VARCHAR(40) NULL,
                    `toVersion` VARCHAR(40) NULL,
                    `schemaFrom` VARCHAR(60) NULL,
                    `schemaTo` VARCHAR(60) NULL,
                    `uploadId` VARCHAR(120) NULL,
                    `packageChecksum` VARCHAR(64) NULL,
                    `backupId` VARCHAR(120) NULL,
                    `previousReleaseId` VARCHAR(120) NULL,
                    `startedAt` VARCHAR(40) NULL,
                    `finishedAt` VARCHAR(40) NULL,
                    `actorId` VARCHAR(120) NULL,
                    `actorUsername` VARCHAR(120) NULL,
                    `summary` TEXT NULL,
                    `errorMessage` TEXT NULL,
                    `migrationsJson` LONGTEXT NULL,
                    `stepsJson` LONGTEXT NULL,
                    `rollbackJson` LONGTEXT NULL,
                    `requiresRecovery` TINYINT(1) NOT NULL DEFAULT 0,
                    `createdAt` VARCHAR(40) NULL,
                    `updatedAt` VARCHAR(40) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                $tables['deployment_releases'] = "CREATE TABLE IF NOT EXISTS `deployment_releases` (
                    `id` VARCHAR(120) NOT NULL PRIMARY KEY,
                    `version` VARCHAR(40) NULL,
                    `ecosystemRelease` VARCHAR(40) NULL,
                    `packageChecksum` VARCHAR(64) NULL,
                    `backupId` VARCHAR(120) NULL,
                    `previousReleaseId` VARCHAR(120) NULL,
                    `status` VARCHAR(24) NOT NULL DEFAULT 'active',
                    `activatedAt` VARCHAR(40) NULL,
                    `deactivatedAt` VARCHAR(40) NULL,
                    `metadataJson` LONGTEXT NULL,
                    `createdAt` VARCHAR(40) NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                $tables['deployment_backups'] = "CREATE TABLE IF NOT EXISTS `deployment_backups` (
                    `id` VARCHAR(120) NOT NULL PRIMARY KEY,
                    `runId` VARCHAR(80) NULL,
                    `backupType` VARCHAR(30) NOT NULL DEFAULT 'pre_deploy',
                    `status` VARCHAR(24) NOT NULL DEFAULT 'verified',
                    `dbDriver` VARCHAR(20) NULL,
                    `manifestChecksum` VARCHAR(64) NULL,
                    `sizeBytes` BIGINT NOT NULL DEFAULT 0,
                    `createdAt` VARCHAR(40) NULL,
                    `verifiedAt` VARCHAR(40) NULL,
                    `verifiedBy` VARCHAR(120) NULL,
                    `notes` TEXT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
            } else {
                $tables['schema_migrations'] = "CREATE TABLE IF NOT EXISTS schema_migrations (
                    migrationId TEXT PRIMARY KEY,
                    appVersion TEXT,
                    schemaVersion TEXT,
                    description TEXT,
                    checksum TEXT,
                    status TEXT NOT NULL DEFAULT 'running',
                    startedAt TEXT,
                    finishedAt TEXT,
                    executionMs INTEGER NOT NULL DEFAULT 0,
                    errorMessage TEXT,
                    detailsJson TEXT,
                    partial INTEGER NOT NULL DEFAULT 0,
                    appliedBy TEXT,
                    updatedAt TEXT
                )";
                $tables['deployment_runs'] = "CREATE TABLE IF NOT EXISTS deployment_runs (
                    id TEXT PRIMARY KEY,
                    mode TEXT NOT NULL DEFAULT 'upgrade',
                    status TEXT NOT NULL DEFAULT 'running',
                    fromVersion TEXT,
                    toVersion TEXT,
                    schemaFrom TEXT,
                    schemaTo TEXT,
                    uploadId TEXT,
                    packageChecksum TEXT,
                    backupId TEXT,
                    previousReleaseId TEXT,
                    startedAt TEXT,
                    finishedAt TEXT,
                    actorId TEXT,
                    actorUsername TEXT,
                    summary TEXT,
                    errorMessage TEXT,
                    migrationsJson TEXT,
                    stepsJson TEXT,
                    rollbackJson TEXT,
                    requiresRecovery INTEGER NOT NULL DEFAULT 0,
                    createdAt TEXT,
                    updatedAt TEXT
                )";
                $tables['deployment_releases'] = "CREATE TABLE IF NOT EXISTS deployment_releases (
                    id TEXT PRIMARY KEY,
                    version TEXT,
                    ecosystemRelease TEXT,
                    packageChecksum TEXT,
                    backupId TEXT,
                    previousReleaseId TEXT,
                    status TEXT NOT NULL DEFAULT 'active',
                    activatedAt TEXT,
                    deactivatedAt TEXT,
                    metadataJson TEXT,
                    createdAt TEXT
                )";
                $tables['deployment_backups'] = "CREATE TABLE IF NOT EXISTS deployment_backups (
                    id TEXT PRIMARY KEY,
                    runId TEXT,
                    backupType TEXT NOT NULL DEFAULT 'pre_deploy',
                    status TEXT NOT NULL DEFAULT 'verified',
                    dbDriver TEXT,
                    manifestChecksum TEXT,
                    sizeBytes INTEGER NOT NULL DEFAULT 0,
                    createdAt TEXT,
                    verifiedAt TEXT,
                    verifiedBy TEXT,
                    notes TEXT
                )";
            }
            foreach ($tables as $name => $ddl) {
                $pdo->exec($ddl);
            }
            foreach (['idx_deployment_runs_status' => 'deployment_runs (status)', 'idx_deployment_runs_started' => 'deployment_runs (startedAt)', 'idx_schema_migrations_status' => 'schema_migrations (status)'] as $idx => $target) {
                try {
                    if ($mysql) {
                        $chk = $pdo->prepare("SHOW INDEX FROM `" . explode(' ', $target)[0] . "` WHERE Key_name = ?");
                        $chk->execute([$idx]);
                        if (!$chk->fetch(PDO::FETCH_ASSOC)) {
                            $pdo->exec("ALTER TABLE `" . explode(' ', $target)[0] . "` ADD INDEX `{$idx}` " . substr($target, strlen(explode(' ', $target)[0])));
                        }
                    } else {
                        $pdo->exec("CREATE INDEX IF NOT EXISTS {$idx} ON {$target}");
                    }
                } catch (Throwable $e) {
                    // Non-fatal index optimisation.
                }
            }
        },
    ],

    '2026_12_29_0002_baseline_schema_sync' => [
        'description' => 'Apply the existing idempotent non-destructive baseline schema sync and verify completeness.',
        'schemaVersion' => '2026.12.29.1',
        'appVersion' => '2.1.0',
        'dependsOn' => ['2026_12_29_0001_deployment_engine_tables'],
        'conflictsWith' => [],
        'destructive' => false,
        'transactional' => true,
        'mysqlImplicitCommit' => true,
        'run' => static function (PDO $pdo, string $driver, array $context = []): void {
            if (function_exists('runDatabaseMigrations')) {
                runDatabaseMigrations($pdo);
            } else {
                require_once __DIR__ . '/migrations.php';
                runDatabaseMigrations($pdo);
            }
            $audit = function_exists('inspectSchemaAgainstCodebase') ? inspectSchemaAgainstCodebase($pdo) : ['missingTables' => [], 'missingColumns' => [], 'needsMigration' => false];
            $missingTables = $audit['missingTables'] ?? [];
            $missingColumns = $audit['missingColumns'] ?? [];
            if (!empty($missingTables) || !empty($missingColumns)) {
                $parts = [];
                if (!empty($missingTables)) {
                    $parts[] = 'missing tables: ' . implode(', ', array_slice($missingTables, 0, 12));
                }
                if (!empty($missingColumns)) {
                    $parts[] = 'missing columns: ' . implode(', ', array_slice($missingColumns, 0, 12));
                }
                throw new RuntimeException('Baseline schema verification failed (' . implode('; ', $parts) . ').');
            }
        },
    ],
];
