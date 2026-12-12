#!/usr/bin/env bash
# Packages the web app into dist/spotted/ for upload to spotted.lentil.red.
# private/config.php is never included: create it on the server once.
set -euo pipefail
cd "$(dirname "$0")/.."
python3 scripts/check-cams.py
rm -rf dist/spotted
mkdir -p dist/spotted
cp -R web/. dist/spotted/
rm -f dist/spotted/private/config.php dist/spotted/private/mail.log
find dist/spotted/uploads -mindepth 1 ! -name .htaccess -exec rm -rf {} +
cp cams.json dist/spotted/private/cams.json
echo "Built dist/spotted ($(find dist/spotted -type f | wc -l) files)"
