<?php
/**
 * OxyFit — password hashing primitives (no dependencies so any bootstrap path can load them).
 *
 * Argon2id is preferred; hosts whose PHP build lacks libargon2 fall back to bcrypt cost 12.
 * Existing bcrypt hashes keep verifying and are upgraded on the next successful login.
 */

function oxyfitPasswordAlgorithm(): array {
    if (defined('PASSWORD_ARGON2ID')) {
        return [PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]];
    }
    return [PASSWORD_BCRYPT, ['cost' => 12]];
}

function oxyfitHashPassword(string $password): string {
    [$algo, $opts] = oxyfitPasswordAlgorithm();
    return password_hash($password, $algo, $opts);
}

function oxyfitPasswordNeedsRehash(string $hash): bool {
    [$algo, $opts] = oxyfitPasswordAlgorithm();
    return password_needs_rehash($hash, $algo, $opts);
}

/** Burn comparable CPU for unknown accounts so response timing does not reveal which usernames exist. */
function oxyfitEqualizePasswordTiming(string $plain): void {
    // Hashes of discarded random strings; the parameters must match oxyfitPasswordAlgorithm().
    $dummy = defined('PASSWORD_ARGON2ID')
        ? '$argon2id$v=19$m=65536,t=4,p=1$VE8yNjBMeGFsbkRZc0FNaQ$A1oABpQcwyyXPjqnaHELv/ASYfbs01TZWye55/nxnCU'
        : '$2y$12$qbj7Alx2uDMRONK/uttbDOp8xnoLliU4uxvu6STK1TkRnutou5Ib2';
    password_verify($plain, $dummy);
}
