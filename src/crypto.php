<?php
declare(strict_types=1);

// Password and token helpers. Keep these in one place so login and reset stay in sync.

const RESET_TOKEN_TTL_SECONDS = 3600; // 1 hour

/** Slow, salted password hash (bcrypt by default). */
function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT);
}

/** Legacy rows hold a bare 64-char hex SHA-256; new rows hold a password_hash() string. */
function is_legacy_hash(string $stored): bool
{
    return (bool)preg_match('/^[a-f0-9]{64}$/', $stored);
}

function verify_password(string $password, string $stored): bool
{
    if (is_legacy_hash($stored)) {
        return hash_equals($stored, hash("sha256", $password));
    }
    return password_verify($password, $stored);
}

function password_needs_upgrade(string $stored): bool
{
    return is_legacy_hash($stored) || password_needs_rehash($stored, PASSWORD_DEFAULT);
}

/** The DB only ever stores a hash of the token, so a leaked DB cannot be used to reset accounts. */
function reset_token_digest(string $token): string
{
    return hash("sha256", $token);
}

/**
 * Create a fresh, random, single-use reset token. The plaintext is returned
 * (to be delivered out-of-band to the address owner) and is NOT stored.
 */
function issue_reset_token(string $email): string
{
    $token = bin2hex(random_bytes(32)); // 256 bits from the OS CSPRNG
    $pdo = db();
    $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
    $pdo->prepare("INSERT INTO reset_tokens (email, token, created_at) VALUES (?, ?, datetime('now'))")
        ->execute([$email, reset_token_digest($token)]);
    return $token;
}

/** Validate and burn the token. Only a token that was actually issued, unexpired and unused passes. */
function consume_reset_token(string $email, string $token): bool
{
    if ($token === "" || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT token, created_at FROM reset_tokens WHERE email = ?");
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }
    $issuedAt = strtotime($row["created_at"] . " UTC");
    if ($issuedAt === false || time() - $issuedAt > RESET_TOKEN_TTL_SECONDS) {
        $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
        return false;
    }
    if (!hash_equals((string)$row["token"], reset_token_digest($token))) {
        return false;
    }
    // Single use.
    $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
    return true;
}

/**
 * Stand-in for sending mail: append the reset link to data/outbox.log so the
 * token reaches only whoever can read the "mailbox", never the HTTP response.
 */
function deliver_reset_link(string $email, string $token): void
{
    $dir = dirname(getenv("DATABASE_PATH") ?: (dirname(__DIR__) . "/data/locker.db"));
    $link = "/reset?email=" . rawurlencode($email) . "&token=" . $token;
    @file_put_contents(
        $dir . "/outbox.log",
        gmdate("c") . " to=" . $email . " link=" . $link . "\n",
        FILE_APPEND | LOCK_EX
    );
}
