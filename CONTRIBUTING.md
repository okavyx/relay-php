# Contributing

Contributions are welcome. Keep Relay small, zero-dependency (standard PHP 8.1+ + `pdo_sqlite` only), and easy to drop onto shared PHP hosting.

## Local checks

```bash
bash tests/check.sh
php tests/local-test.php
python3 tests/package.py
```

## Security invariants

- Never archive `password` snippets or `burn`-after-reading snippets.
- Never serve uploaded files directly from `public/` or with executable MIME types (`text/html`, `image/svg+xml`, JavaScript, PHP).
- Keep `script-src 'self'` in CSP (no inline `<script>` tags or `on*=` attributes).
- Decide `owner` vs `guest` strictly from the server-side owner session cookie, never from request parameters.
