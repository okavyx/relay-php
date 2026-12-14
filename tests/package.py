#!/usr/bin/env python3
"""Build a clean, ready-to-upload dist/relay-php.zip for cPanel / shared PHP hosting."""

from pathlib import Path
import zipfile

ROOT = Path(__file__).resolve().parent.parent
DIST_DIR = ROOT / "dist"
ZIP_PATH = DIST_DIR / "relay-php.zip"

INCLUDE_FILES = [
    "LICENSE",
    "QRCODE-LICENSE.txt",
    "SETUP.md",
    "data/.htaccess",
    "src/.htaccess",
    "src/archive.php",
    "src/auth.php",
    "src/config.php",
    "src/db.php",
    "src/helpers.php",
    "src/sessions.php",
    "src/share.php",
    "public/.htaccess",
    "public/.user.ini",
    "public/api.php",
    "public/app.html",
    "public/app.js",
    "public/index.php",
    "public/login.php",
    "public/logout.php",
    "public/vendor/qrcode.js",
]


def main() -> None:
    DIST_DIR.mkdir(parents=True, exist_ok=True)
    missing = [rel for rel in INCLUDE_FILES if not (ROOT / rel).is_file()]
    if missing:
        raise SystemExit(f"Missing files for package: {missing}")

    with zipfile.ZipFile(ZIP_PATH, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        for rel in INCLUDE_FILES:
            zf.write(ROOT / rel, arcname=f"relay-php/{rel}")

    size_kb = ZIP_PATH.stat().st_size / 1024
    print(f"Packaged {len(INCLUDE_FILES)} files -> {ZIP_PATH.relative_to(ROOT)} ({size_kb:.1f} KB)")


if __name__ == "__main__":
    main()
