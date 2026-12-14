# Setting up Relay (PHP)

Relay is designed to drop onto any standard PHP 8.1+ web host (cPanel, Plesk, Apache, or Nginx) with **no database setup** and **no Composer dependencies**.

## Requirements

- PHP 8.1 or newer
- Standard PHP extensions: `pdo_sqlite`, `mbstring`, `fileinfo` (enabled by default on almost all cPanel hosts)
- Apache with `mod_rewrite` (default on cPanel) — or Nginx with `/api/*`, `/auth/*`, `/health` routed to `public/api.php`
- HTTPS on your domain or subdomain

## 1. Upload and extract

1. Download `relay-php.zip` from the latest GitHub Release (or build it with `python3 tests/package.py`).
2. In cPanel **File Manager**, create a folder outside `public_html` (for example `relay/`).
3. Upload `relay-php.zip` into that folder and extract it.

## 2. Point your domain's document root to `public/`

1. In cPanel **Domains**, create a subdomain (for example `relay.example.com`) and set its **Document Root** to `relay/public`.
2. Make sure SSL/HTTPS is enabled for the subdomain (AutoSSL / Let's Encrypt).

Pointing the document root at `public/` keeps `src/` and `data/` completely off the web. Both folders also carry `.htaccess` deny rules as a second layer of protection.

## 3. Set your owner password

1. Visit `https://relay.example.com/login.php`.
2. Relay automatically creates `data/setup-code.txt`.
3. Open `data/setup-code.txt` in cPanel File Manager, copy the one-time code, paste it into the setup form, and choose a password of at least 12 characters.
4. `data/setup-code.txt` is deleted automatically as soon as your password is saved.

## 4. Check your installation

Visit `https://relay.example.com/health` — it should return:

```json
{"status":"ok","php":"8.x.x"}
```

## Maintenance & upgrades

- **Forgot your password?** Delete `data/admin-password.hash` in File Manager and revisit `/login.php` to generate a new setup code.
- **Upgrading:** Replace `public/` and `src/` with the new release. **Never overwrite `data/`** — that holds your hashed password and private text archive (`data/relay.sqlite`).
- **Upload size limits:** `public/.user.ini` requests 50 MB uploads (`upload_max_filesize = 50M`, `post_max_size = 55M`). Some shared hosts cap this lower in cPanel's MultiPHP INI Editor.
