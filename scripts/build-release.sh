#!/usr/bin/env bash
#
# Build a signed Nextcloud App Store release archive.
#
# Usage:
#   scripts/build-release.sh [version]
#
# The version defaults to appinfo/info.xml and must match an existing git tag
# named "v<version>". The private key is read from
# ~/.nextcloud/certificates/<app-id>.key unless NC_APP_KEY is set.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

APP_ID="dupfinderplus"
VERSION="${1:-$(xmllint --xpath 'string(/info/version)' appinfo/info.xml)}"
TAG="v${VERSION}"
OUT_DIR="build"
ARCHIVE="${OUT_DIR}/${APP_ID}-${VERSION}.tar.gz"
KEY="${NC_APP_KEY:-$HOME/.nextcloud/certificates/${APP_ID}.key}"
SCHEMA="${OUT_DIR}/info.xsd"

printf '%s\n' "App:      ${APP_ID}"
printf '%s\n' "Version:  ${VERSION}"

if ! git rev-parse --git-dir >/dev/null 2>&1; then
	echo "error: not a git repository" >&2
	exit 1
fi
if ! git rev-parse "$TAG" >/dev/null 2>&1; then
	echo "error: tag ${TAG} does not exist (create and push it first)" >&2
	exit 1
fi

mkdir -p "$OUT_DIR"

# 1. Validate metadata against the official schema.
if [ ! -f "$SCHEMA" ]; then
	curl -fsSL -o "$SCHEMA" https://apps.nextcloud.com/schema/apps/info.xsd
fi
xmllint --noout --schema "$SCHEMA" appinfo/info.xml

# 2. Build from the tagged commit so untracked/dev files never leak in.
git archive --format=tar.gz --prefix="${APP_ID}/" -o "$ARCHIVE" "$TAG"

# 3. Structural checks required by the App Store.
TOP_LEVEL="$(tar -tzf "$ARCHIVE" | cut -d/ -f1 | sort -u)"
if [ "$TOP_LEVEL" != "$APP_ID" ]; then
	echo "error: archive must contain exactly one top-level folder named ${APP_ID}" >&2
	exit 1
fi
if tar -tzf "$ARCHIVE" | grep -Eq '(^|/)\.git/|(^|/)\.DS_Store$|(^|/)\._|(^|/)__MACOSX/'; then
	echo "error: archive contains forbidden files" >&2
	exit 1
fi
if ! tar -tzf "$ARCHIVE" | grep -qx "${APP_ID}/appinfo/info.xml"; then
	echo "error: archive is missing ${APP_ID}/appinfo/info.xml" >&2
	exit 1
fi
SIZE="$(wc -c < "$ARCHIVE" | tr -d ' ')"
if [ "$SIZE" -ge 20971520 ]; then
	echo "error: archive is ${SIZE} bytes; the App Store limit is 20 MB" >&2
	exit 1
fi

printf '%s\n' "Archive:  ${ARCHIVE} ($(du -h "$ARCHIVE" | cut -f1), ${SIZE} bytes)"

# 4. Sign the archive (SHA-512 + base64).
if [ ! -f "$KEY" ]; then
	echo "warning: private key not found at ${KEY}; archive was not signed" >&2
	echo "set NC_APP_KEY=/path/to/key or copy it to ~/.nextcloud/certificates/${APP_ID}.key" >&2
	exit 0
fi
openssl dgst -sha512 -sign "$KEY" "$ARCHIVE" | openssl base64 > "${ARCHIVE}.sig.b64"
printf '%s\n' "Signature: ${ARCHIVE}.sig.b64"
cat "${ARCHIVE}.sig.b64"
