# Relay (PHP)

A lightweight, self-hosted cross-device clipboard and file relay for ordinary PHP web hosting (cPanel and the like).

Sign in on your own device to start a temporary share session, then join from any other device — a client PC, a phone, or a borrowed machine — using an **8-character PIN** or **QR code** with **no login required on the other end**. Pass text snippets, burn-after-reading passwords, screenshots, and files back and forth; sessions expire automatically after 2 hours (extended automatically on activity, or manually with **Extend**).

There is no external database and no Composer build step. PHP's built-in SQLite (`PDO_SQLITE`) and files on disk are the entire state.

**Setting it up:** see [SETUP.md](SETUP.md).

## What's in the folder

| Folder | What it is | Reachable from the web? |
|---|---|---|
| `public/` | The website. Point your domain or subdomain document root here. | Yes |
| `src/` | PHP 8.1+ backend code (auth, SQLite, sessions, share API, archive). | No |
| `data/` | Auto-created SQLite database, uploaded temp files, hashed password. | No |
| `tests/` | Syntax checks, distribution packager, and automated test suite. | Not uploaded |

## Security & privacy model

- **Single-owner password with first-visit setup code.** On first visit, Relay writes a one-time setup code to `data/setup-code.txt`. Only someone with access to your hosting file manager can read it and set the initial password (minimum 12 characters).
- **Brute-force protection.** Five wrong owner sign-in attempts from one IP locks that address out for 15 minutes; 50 failed attempts globally in an hour locks sign-in for the hour. PIN guesses are rate-limited to 5 attempts per minute per IP with timing-safe comparison.
- **Burn-after-reading passwords.** Burn snippets are never returned in session polling, refuse the sender so you cannot accidentally burn your own message, and are destroyed atomically in a single SQLite write transaction on first receive.
- **Passwords are never archived.** Optional owner session archiving saves plain text snippets only; `password` snippets and burn-after-reading snippets are never written to the archive table.
- **Uploaded files cannot execute.** Uploads are saved outside `public/` under random UUID `.bin` filenames, dangerous MIME types (HTML, SVG, JS, PHP) are coerced to `application/octet-stream`, and downloads always send `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.
- **Strict Content Security Policy.** `script-src 'self'`, `connect-src 'self'`, `object-src 'none'`, `frame-ancestors 'none'`, `form-action 'self'`.

> **Threat model note:** Relay protects data in transit over HTTPS and deletes expired sessions automatically, but it is **not** end-to-end encrypted — the web host can read stored text and files while a session is live or archived. Always run Relay on HTTPS.

## Run locally

Requires PHP 8.1 or newer with `pdo_sqlite`, `mbstring`, and `fileinfo`.

```bash
php -S 127.0.0.1:8787 -t public public/router.php
```

Open `http://127.0.0.1:8787`, click **Sign in as owner**, read the setup code from `data/setup-code.txt`, and set your password.

## Verification & packaging

```bash
bash tests/check.sh
php tests/local-test.php
python3 tests/package.py
```

`tests/package.py` builds a clean, ready-to-upload `dist/relay-php.zip` containing only the allowlisted runtime files (`public/`, `src/`, `data/.htaccess`, `SETUP.md`, `LICENSE`, `QRCODE-LICENSE.txt`).

## Licence

MIT. See [LICENSE](LICENSE).

The bundled QR code generator (`public/vendor/qrcode.js`, `node-qrcode`) is distributed under the [MIT licence](QRCODE-LICENSE.txt). See [contributing](CONTRIBUTING.md) and [security reporting](SECURITY.md).
