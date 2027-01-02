<?php
// Read-only database integrity report. CLI only; never repairs, migrates or deletes.
//
//   php tools/db/integrity_report.php --sqlite=/path/to/copy.sqlite [--json]
//   DB_HOST=... DB_PORT=... DB_NAME=... DB_USER=... DB_PASS=... php tools/db/integrity_report.php --mysql [--json]
//
// Run it against a backup copy, or against a live server only with a read-only account.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../includes/services/db_integrity.php';

$opts = getopt('', ['sqlite:', 'mysql', 'json', 'samples:']);
try {
    if (!empty($opts['sqlite'])) {
        $file = (string)$opts['sqlite'];
        if (!is_file($file)) throw new RuntimeException("No such file: {$file}");
        $ro = class_exists('Pdo\Sqlite') ? [constant('Pdo\Sqlite::ATTR_OPEN_FLAGS') => constant('Pdo\Sqlite::OPEN_READONLY')] : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + $ro);
        $pdo->exec('PRAGMA query_only = ON');
        $source = basename($file);
    } elseif (isset($opts['mysql'])) {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '3306';
        $name = (string)getenv('DB_NAME');
        if ($name === '') throw new RuntimeException('Set DB_NAME (and DB_HOST, DB_PORT, DB_USER, DB_PASS).');
        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", (string)getenv('DB_USER'), (string)getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        $source = "{$name}@{$host}:{$port}";
    } else {
        fwrite(STDERR, "Usage: --sqlite=FILE | --mysql (with DB_* env) [--json] [--samples=N]\n");
        exit(2);
    }
    $report = oxyfitIntegrityReport($pdo, ['samples' => $opts['samples'] ?? 5]);
    if ($pdo->inTransaction()) $pdo->rollBack();
} catch (Throwable $e) {
    fwrite(STDERR, 'Integrity report failed: ' . $e->getMessage() . "\n");
    exit(2);
}

if (isset($opts['json'])) {
    echo json_encode(['source' => $source] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
} else {
    printf("Source: %s (%s)\nTables: %d (%d non-empty), rows: %d, declared foreign keys: %d\n", $source, $report['driver'], $report['tables'], $report['nonEmptyTables'], $report['rows'], $report['foreignKeyConstraints']);
    echo "\nOrphans\n";
    foreach ($report['orphans'] as $o) printf("  %-40s %s%s\n", $o['relation'], $o['status'] === 'skipped' ? 'skipped' : (string)$o['count'], !empty($o['sampleIds']) ? '  e.g. ' . implode(', ', $o['sampleIds']) : '');
    echo "\nDuplicate natural keys\n";
    foreach ($report['duplicates'] as $d) printf("  %-40s %s\n", $d['key'], $d['status'] === 'skipped' ? 'skipped' : (string)$d['groups']);
    printf("\nMissing hot-path indexes: %s\n", $report['missingIndexes'] ? implode(', ', $report['missingIndexes']) : 'none');
    printf("Tables without a primary key: %s\n", $report['tablesWithoutPrimaryKey'] ? implode(', ', $report['tablesWithoutPrimaryKey']) : 'none');
    printf("\nResult: %d orphan rows, %d duplicate groups, %d missing indexes\n", $report['summary']['orphanRows'], $report['summary']['duplicateGroups'], $report['summary']['missingIndexes']);
}
exit($report['summary']['clean'] ? 0 : 1);
