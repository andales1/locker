# Locker – Walkthrough, Vulnerability Writeup, and Patch

## 1. Architecture sketch

```
Browser ──HTTP──> php -S (public/router.php)
                     │  static files (styles.css) served directly
                     └─ everything else ─> public/index.php  (front controller, if/else routing)
                                              │
                      src/bootstrap.php: session_start(), init_db(), seed(), render(), e()
                          ├─ src/db.php      PDO(SQLite) + schema + first-run seed
                          ├─ src/crypto.php  password hashing, reset tokens
                          ├─ src/auth.php    users, login/logout, current_user()
                          └─ src/vault.php   vault_items queries
                                              │
                                      templates/*.php  (layout_start + view + layout_end)

SQLite (data/locker.db)
  users(id, email UNIQUE, password_hash, display_name, role, created_at)
  vault_items(id, user_id -> users.id, label, secret, notes, created_at)
  reset_tokens(email PK, token, created_at)
```

Routes: `/` `/login` `/register` `/logout` `/forgot` `/reset` `/items/new` `/items` `/health`.
Session state is a PHP session cookie holding only `user_id`.

## 2. The four questions

**How a password becomes the value stored in SQLite.**
Originally: `hash_password()` was a single unsalted `sha256(password)`, stored as 64 hex chars in `users.password_hash`. Login recomputed the same SHA-256 and compared it with `hash_equals`. Weakness: identical passwords yield identical hashes (maya and devon share `campus123`, so their rows are identical) and SHA-256 is extremely fast to brute-force or look up in rainbow tables if the DB leaks. After the patch: `password_hash()` (bcrypt, per-user random salt, tunable cost). Old rows still verify and are upgraded to bcrypt on that user's next successful login.

**What happens after "Forgot password".**
`POST /forgot` looks up the email; if the account exists it calls `issue_reset_token()` and stores a row in `reset_tokens`. The response is the same either way (no account enumeration). The user is then supposed to receive a link `/reset?email=...&token=...`. `POST /reset` checks the token with `consume_reset_token()`, then calls `set_user_password()`. Originally the token was `sha1(lowercase_email + "|" + today's UTC date)`; see the vulnerability below. After the patch the token is 256 random bits, only its SHA-256 digest is stored, it expires after 1 hour, and it is deleted on first use. There is no mail server in this project, so `deliver_reset_link()` writes the link to `data/outbox.log` as a stand-in "mailbox"; it is never returned in the HTTP response.

**How vault rows are scoped to an account.**
Every `vault_items` row has a `user_id` foreign key. Reads use `vault_items_for($user)` which runs `WHERE user_id = ?` using the id from `current_user()`, which comes from the server-side session, not from any request parameter. Writes (`POST /items`) insert with the session user's id. There is no "view item by id" route, so there is no IDOR surface. The scoping is only as strong as authentication, which is why a broken reset flow defeats it completely.

**Who the advisor account is for.**
`advisor@campus.edu` (`role = 'advisor'`) is seeded with a single item, "Advisor hold", containing `LOCKER-4410`, an emergency disbursement PIN for the student-org card. Its intended purpose is org-wide holds/oversight: a trusted adult custodian of the high-value secret that members should not be storing in their own vaults. Its password is not published in the README, so it is meant to be unreachable to normal users. `role` is stored but nothing in the code checks it yet (no admin UI exists), so the advisor is currently just an ordinary account whose protection is solely its password. That is exactly what makes it the prize target for the bug below.

## 3. Vulnerability: predictable, forgeable password-reset token → account takeover

**Location:** `src/crypto.php` (`reset_token_for`, `consume_reset_token`), used by `POST /reset`.

**Root causes**
1. The token is `sha1(strtolower($email) . "|" . gmdate("Y-m-d"))`. Both inputs are public: the victim's email and today's date. There is no secret and no randomness.
2. `consume_reset_token()` recomputes that value and, if the caller's token matches, **accepts it even when no reset was ever requested** (the `if (!$stored) return true;` branch, commented "so a delayed mail delivery works").
3. Tokens are not single-use and live all day.

So an attacker never needs access to the victim's email and never needs to click "Forgot password".

**How to trigger (against a local or hosted instance)**
```bash
EMAIL=advisor@campus.edu
DAY=$(date -u +%F)
TOKEN=$(printf '%s' "$EMAIL|$DAY" | sha1sum | cut -d' ' -f1)

curl -i -X POST http://localhost:3000/reset \
  --data-urlencode "email=$EMAIL" \
  --data-urlencode "token=$TOKEN" \
  --data-urlencode "password=attacker-pass-123"
# -> "Password updated."

# then sign in as advisor@campus.edu / attacker-pass-123 and read the vault
```
Result: the attacker owns any account, including the advisor, and reads `LOCKER-4410` (the card PIN). The same works for maya@campus.edu to read the door code and Instagram login.

**Impact:** Full account takeover of every user with no interaction and no credentials; complete loss of confidentiality of the vault (the whole purpose of the app). CWE-330 (insufficient randomness), CWE-640 (weak password recovery), CWE-287.

## 4. The patch

`src/crypto.php`
- Token: `bin2hex(random_bytes(32))`, generated per request, never derivable.
- Only `sha256(token)` is stored in `reset_tokens.token`, so a DB leak does not leak usable tokens.
- `consume_reset_token()` now requires an actual issued row (the "accept a derived token" fallback is removed), enforces a 1-hour expiry, compares with `hash_equals`, and deletes the row on success (single-use). Malformed tokens are rejected early.
- `deliver_reset_link()` simulates mail delivery to `data/outbox.log` so the token is never in the HTTP response.

Defense-in-depth fix in the same file (the "how a password becomes SQLite" question): `hash_password()` now uses bcrypt via `password_hash()`. `verify_password()` still accepts legacy 64-hex SHA-256 rows, and `public/index.php` upgrades such a row to bcrypt after a successful login, so existing users, including the demo accounts in an already-created `data/locker.db`, can still sign in.

`public/index.php`: calls `deliver_reset_link(...)` on `/forgot`, upgrades legacy hashes on login, and updates user-facing messages (1-hour, single-use).

**Verify the fix**
1. Re-run the exploit above: `POST /reset` now returns "That reset link is invalid, expired, or already used." and the password is unchanged.
2. Normal sign-in: `maya@campus.edu / campus123` still works (legacy hash accepted, then upgraded to bcrypt; check `users.password_hash` now starts with `$2y$`).
3. Legit reset: submit `/forgot` for maya, open the link from `data/outbox.log`, set a new password, sign in. Reusing the same link a second time fails.

## 5. Other issues noticed (not fixed, out of scope)
- No CSRF tokens on any POST form (including `/logout`); set `SameSite=Lax` / add CSRF tokens.
- Session cookie flags (`Secure`, `HttpOnly`, `SameSite`) are not set explicitly.
- No rate limiting or lockout on `/login` and `/reset`.
- Vault secrets are stored in plaintext in SQLite (consider encrypting at rest).
- The `advisor` role is never enforced anywhere; the advisor seed password is hard-coded in `db.php`; `data/` and the Docker dir are chmod 777.
- Registration only checks `str_ends_with(".edu")`, with no email ownership verification.
