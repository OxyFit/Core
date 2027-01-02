<?php
/**
 * Timezones. Instants are exchanged as ISO-8601 strings with an explicit offset (UTC for values
 * produced here). Business dates such as "today" or a class date belong to a place, so they are
 * computed in the effective IANA zone resolved user -> branch -> tenant -> platform default -> UTC. A zone detected by
 * the browser is only ever offered as a suggestion; it never changes stored settings by itself.
 */

function oxyfitIsValidTimezone($tz): bool {
    static $ids = null;
    if (!is_string($tz) || $tz === '' || strlen($tz) > 64) return false;
    $ids ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
    return isset($ids[$tz]);
}

/** '' or null clears the setting; anything else must be an IANA identifier (offsets such as +05:30 are rejected). */
function oxyfitNormalizeTimezoneInput($raw): ?string {
    if ($raw === null) return null;
    if (!is_scalar($raw)) throw new InvalidArgumentException('Time zone must be an IANA identifier such as Asia/Kolkata.');
    $tz = trim((string)$raw);
    if ($tz === '') return null;
    if (!oxyfitIsValidTimezone($tz)) throw new InvalidArgumentException('Unknown time zone. Use an IANA identifier such as Asia/Kolkata or Europe/London.');
    return $tz;
}

/**
 * Effective zone for a user in a branch: the user's own preference, then the branch, then the
 * organisation, then the platform default, then UTC.
 * Returns ['timezone' => string, 'source' => 'user'|'branch'|'tenant'|'platform'|'default'].
 */
function oxyfitResolveTimezone(?PDO $db, array $user = [], ?string $branchId = null, ?string $institutionId = null): array {
    static $cache = [];
    // Session DTOs carry the effective zone in 'timezone' and the personal choice in 'timezonePreference'.
    $own = trim((string)(array_key_exists('timezonePreference', $user) ? $user['timezonePreference'] : ($user['timezone'] ?? '')));
    if (oxyfitIsValidTimezone($own)) return ['timezone' => $own, 'source' => 'user'];
    $instId = (string)($institutionId ?? ($user['institutionId'] ?? ''));
    $branch = (string)($branchId ?? ($user['activeBranchId'] ?? ($user['branchId'] ?? '')));
    if ($branch === 'all' || $branch === '*') $branch = '';
    $key = $instId . '|' . $branch;
    if (isset($cache[$key])) return $cache[$key];
    $resolved = ['timezone' => 'UTC', 'source' => 'default'];
    if ($db && $instId !== '') {
        try {
            if ($branch !== '') {
                $st = $db->prepare("SELECT timezone FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
                $st->execute([$instId, $branch, $branch]);
                $bt = trim((string)$st->fetchColumn());
                $st->closeCursor();
                if (oxyfitIsValidTimezone($bt)) return $cache[$key] = ['timezone' => $bt, 'source' => 'branch'];
            }
            $st = $db->prepare("SELECT timezone FROM institutions WHERE id = ? LIMIT 1");
            $st->execute([$instId]);
            $it = trim((string)$st->fetchColumn());
            $st->closeCursor();
            if (oxyfitIsValidTimezone($it)) {
                $resolved = ['timezone' => $it, 'source' => 'tenant'];
            } else {
                $st = $db->prepare("SELECT `value` FROM config WHERE `key` = 'timezone' LIMIT 1");
                $st->execute();
                $pt = trim((string)$st->fetchColumn());
                $st->closeCursor();
                if (oxyfitIsValidTimezone($pt)) $resolved = ['timezone' => $pt, 'source' => 'platform'];
            }
        } catch (Throwable $e) {
            // Columns may not exist yet on a database that has not been migrated.
        }
    }
    return $cache[$key] = $resolved;
}

function oxyfitUtcNow(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('c');
}

/** Calendar date (Y-m-d) of an instant in a zone; defaults to now. */
function oxyfitLocalDate(string $tz, $instant = 'now'): string {
    $zone = new DateTimeZone(oxyfitIsValidTimezone($tz) ? $tz : 'UTC');
    $at = $instant instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($instant) : new DateTimeImmutable((string)$instant, new DateTimeZone('UTC'));
    return $at->setTimezone($zone)->format('Y-m-d');
}

/** Render an instant (ISO string with offset, or a UTC string without one) in a zone. */
function oxyfitUtcToLocal(string $instant, string $tz, string $format = 'c'): string {
    $at = new DateTimeImmutable($instant, new DateTimeZone('UTC'));
    return $at->setTimezone(new DateTimeZone(oxyfitIsValidTimezone($tz) ? $tz : 'UTC'))->format($format);
}

/**
 * Convert a wall-clock time in a zone to a UTC instant. Across DST changes:
 *  - a time inside the spring-forward gap does not exist; it is moved forward by the gap ('adjusted');
 *  - a time inside the fall-back overlap happens twice; the first occurrence is used ('ambiguous').
 * Returns ['utc' => ISO string, 'offset' => '+05:30', 'adjusted' => bool, 'ambiguous' => bool, 'local' => actual wall time].
 */
function oxyfitLocalToUtc(string $localDateTime, string $tz): array {
    if (!oxyfitIsValidTimezone($tz)) throw new InvalidArgumentException('Unknown time zone.');
    $input = trim($localDateTime);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $input)) throw new InvalidArgumentException('Expected a local date and time (YYYY-MM-DD HH:MM).');
    $zone = new DateTimeZone($tz);
    $wanted = str_replace('T', ' ', strlen($input) === 16 ? $input . ':00' : $input);
    $local = new DateTimeImmutable($wanted, $zone);
    $adjusted = $local->format('Y-m-d H:i:s') !== $wanted;
    // PHP resolves an overlapping wall time to its first occurrence; the same wall time an hour later means a repeat.
    $ambiguous = !$adjusted
        && (new DateTimeImmutable('@' . ($local->getTimestamp() + 3600)))->setTimezone($zone)->format('Y-m-d H:i:s') === $wanted;
    return [
        'utc' => $local->setTimezone(new DateTimeZone('UTC'))->format('c'),
        'offset' => $local->format('P'),
        'adjusted' => $adjusted,
        'ambiguous' => $ambiguous,
        'local' => $local->format('Y-m-d H:i:s'),
    ];
}

/** Today's date for a user in their effective zone. */
function oxyfitTodayFor(?PDO $db, array $user = [], ?string $branchId = null): string {
    return oxyfitLocalDate(oxyfitResolveTimezone($db, $user, $branchId)['timezone']);
}
