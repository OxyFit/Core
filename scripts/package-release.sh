#!/usr/bin/env bash
# Build the four OxyFit deployment archives using each project's independent version:
#   oxyfit-core-<version>.zip    Project core app (no public/legal, local config or runtime data)
#   oxyfit-public-<version>.zip  Contents of public/ for the product website
#   oxyfit-docs-<version>.zip    Contents of public/docs/ for standalone documentation hosting
#   oxyfit-legal-<version>.zip   Contents of legal/ for standalone legal policy hosting
# All four projects are grouped by the shared ecosystem release identifier in their
# release metadata files (config/release_metadata.json, release.json).
#
# Usage: ./scripts/package-release.sh [output-directory]
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CORE_VERSION="$(tr -d '[:space:]' < "$ROOT/version.txt")"
PUBLIC_VERSION="$(tr -d '[:space:]' < "$ROOT/public/VERSION" 2>/dev/null || echo "$CORE_VERSION")"
DOCS_VERSION="$(tr -d '[:space:]' < "$ROOT/public/docs/VERSION" 2>/dev/null || echo "$CORE_VERSION")"
LEGAL_VERSION="$(tr -d '[:space:]' < "$ROOT/legal/VERSION" 2>/dev/null || echo "$CORE_VERSION")"
if [ -z "$CORE_VERSION" ] || [ -z "$PUBLIC_VERSION" ] || [ -z "$DOCS_VERSION" ] || [ -z "$LEGAL_VERSION" ]; then
  echo "A project VERSION file is empty." >&2
  exit 1
fi
ECOSYSTEM_RELEASE="$(php -r '$m=json_decode(@file_get_contents($argv[1]), true); echo is_array($m) ? (string)($m["ecosystemRelease"] ?? "") : "";' "$ROOT/config/release_metadata.json" 2>/dev/null || true)"

OUT_DIR="${1:-$ROOT}"
mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"

if ! command -v zip >/dev/null 2>&1; then
  echo "The 'zip' command is required to build release archives." >&2
  exit 1
fi
if ! command -v rsync >/dev/null 2>&1; then
  echo "The 'rsync' command is required to stage release archives." >&2
  exit 1
fi

CORE_ZIP="$OUT_DIR/oxyfit-core-$CORE_VERSION.zip"
PUBLIC_ZIP="$OUT_DIR/oxyfit-public-$PUBLIC_VERSION.zip"
DOCS_ZIP="$OUT_DIR/oxyfit-docs-$DOCS_VERSION.zip"
LEGAL_ZIP="$OUT_DIR/oxyfit-legal-$LEGAL_VERSION.zip"
rm -f "$CORE_ZIP" "$PUBLIC_ZIP" "$DOCS_ZIP" "$LEGAL_ZIP"

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/core" "$TMP/public" "$TMP/docs" "$TMP/legal"

# Project core: production app without the public site/docs (packaged separately),
# local secrets/database files, tests, or runtime uploads/backups content.
rsync -a \
  --exclude='.git' \
  --exclude='.agents' \
  --exclude='.cpanel.yml' \
  --exclude='.env' \
  --exclude='.env.example' \
  --exclude='.gitignore' \
  --exclude='public' \
  --exclude='legal' \
  --exclude='tests' \
  --exclude='audit' \
  --exclude='*.zip' \
  --exclude='*.sqlite*' \
  --exclude='.DS_Store' \
  --exclude='start.sh' \
  --exclude='start.bat' \
  --exclude='db.json' \
  --exclude='logs' \
  --exclude='node_modules' \
  --exclude='sessions' \
  --exclude='*.log' \
  --exclude='scripts/package-release.sh' \
  --exclude='config/database.php' \
  --exclude='config/app_key.php' \
  --exclude='config/installed.lock' \
  --exclude='config/local_dev_password.txt' \
  --exclude='config/deployment.lock' \
  --exclude='config/.build_id.cache' \
  --exclude='config/.bootstrap_credentials.json' \
  --exclude='.bootstrap_credentials.json' \
  "$ROOT"/ "$TMP/core"/

# The core app reads the central domain configuration; keep a copy inside config/
# (blocked from HTTP by .htaccess) so the core package is self-contained without public/.
cp "$ROOT/public/_domains.php" "$TMP/core/config/_domains.php"

rm -f \
  "$TMP/core/config/database.php" \
  "$TMP/core/config/app_key.php" \
  "$TMP/core/config/installed.lock" \
  "$TMP/core/config/local_dev_password.txt" \
  "$TMP/core/config/.bootstrap_credentials.json" \
  "$TMP/core/config/.build_id.cache" \
  "$TMP/core/.bootstrap_credentials.json"

if [ -d "$TMP/core/uploads" ]; then
  find "$TMP/core/uploads" -mindepth 1 ! -name '.htaccess' ! -name '.gitkeep' -delete
fi
if [ -d "$TMP/core/backups" ]; then
  find "$TMP/core/backups" -mindepth 1 ! -name '.htaccess' ! -name '.gitkeep' -delete
fi

# Public product website (includes public/docs and central _domains.php).
cp -R "$ROOT/public/." "$TMP/public/"
find "$TMP/public" -name '.DS_Store' -delete

# Standalone documentation folder (docs.oxyfit.org; central domain config travels alongside).
cp -R "$ROOT/public/docs/." "$TMP/docs/"
cp "$ROOT/public/_domains.php" "$TMP/docs/_domains.php"
find "$TMP/docs" -name '.DS_Store' -delete

# Standalone legal policy folder (legal.oxyfit.org; central domain config travels alongside).
cp -R "$ROOT/legal/." "$TMP/legal/"
cp "$ROOT/public/_domains.php" "$TMP/legal/_domains.php"
find "$TMP/legal" -name '.DS_Store' -delete

# Normalise staged timestamps and zip attributes so repeated builds of the same
# source tree produce identical archives and stable checksums.
find "$TMP" -exec touch -t 202612270000 {} +
(cd "$TMP/core" && LC_ALL=C zip -r -q -X "$CORE_ZIP" .)
(cd "$TMP/public" && LC_ALL=C zip -r -q -X "$PUBLIC_ZIP" .)
(cd "$TMP/docs" && LC_ALL=C zip -r -q -X "$DOCS_ZIP" .)
(cd "$TMP/legal" && LC_ALL=C zip -r -q -X "$LEGAL_ZIP" .)

echo "Ecosystem release: ${ECOSYSTEM_RELEASE:-unset}"
echo "Core version: $CORE_VERSION"
echo "Public version: $PUBLIC_VERSION"
echo "Docs version: $DOCS_VERSION"
echo "Legal version: $LEGAL_VERSION"
echo "Created:"
echo "  $CORE_ZIP"
echo "  $PUBLIC_ZIP"
echo "  $DOCS_ZIP"
echo "  $LEGAL_ZIP"
