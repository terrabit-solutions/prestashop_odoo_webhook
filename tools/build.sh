#!/usr/bin/env bash
# Builds dist/tbodoowebhook-<version>.zip, ready for Modules > Upload a module.
set -euo pipefail
cd "$(dirname "$0")/.."
version=$(sed -n "s/.*const MODULE_VERSION = '\([^']*\)'.*/\1/p" tbodoowebhook/tbodoowebhook.php)
mkdir -p dist
rm -f "dist/tbodoowebhook-$version.zip"
zip -qr "dist/tbodoowebhook-$version.zip" tbodoowebhook -x '*.DS_Store'
echo "dist/tbodoowebhook-$version.zip"
