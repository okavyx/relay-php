#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

echo "Checking PHP syntax..."
while IFS= read -r -d '' file; do
  php -l "$file"
done < <(find public src tests -maxdepth 2 -name '*.php' -print0)

echo "Checking required distribution files..."
required=(
  LICENSE
  QRCODE-LICENSE.txt
  README.md
  SETUP.md
  CONTRIBUTING.md
  SECURITY.md
  data/.htaccess
  src/.htaccess
  public/.htaccess
  public/.user.ini
  public/index.php
  public/api.php
  public/login.php
  public/logout.php
  public/app.html
  public/app.js
  public/vendor/qrcode.js
)
for f in "${required[@]}"; do
  if [[ ! -f "$f" ]]; then
    echo "FAIL: missing required file $f" >&2
    exit 1
  fi
done

echo "Checking CSP and standalone cleanliness..."
if grep -qE "okavyx\.ai|labs\.okavyx|auth\.okavyx|<okavyx-toolbar" public/app.html public/app.js; then
  echo "FAIL: leftover internal platform references in public frontend" >&2
  exit 1
fi

echo "All static checks passed."
