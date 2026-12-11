#!/usr/bin/env bash
#
# Finish the Nextcloud App Store publication after the CSR has been merged.
#
# It waits for the signed certificate in nextcloud/app-certificate-requests,
# registers the app, then uploads the signed release archive.
#
# Usage:
#   scripts/finish-store-publish.sh [--wait-minutes N]
set -euo pipefail

APP_ID="twinsweep"
VERSION="1.0.1"
CERT_DIR="${HOME}/.nextcloud/certificates"
KEY="${CERT_DIR}/${APP_ID}.key"
CERT="${CERT_DIR}/${APP_ID}.crt"
TOKEN_FILE="${HOME}/.nextcloud/appstore.token"
CERT_URL="https://raw.githubusercontent.com/nextcloud/app-certificate-requests/master/${APP_ID}/${APP_ID}.crt"
DOWNLOAD="https://github.com/ngocdd/${APP_ID}/releases/download/v${VERSION}/${APP_ID}-${VERSION}.tar.gz"
ARCHIVE="build/${APP_ID}-${VERSION}.tar.gz"
SIG_FILE="${ARCHIVE}.sig.b64"
WAIT_MINUTES=0

while [ $# -gt 0 ]; do
	case "$1" in
		--wait-minutes) WAIT_MINUTES="$2"; shift 2 ;;
		*) echo "unknown argument: $1" >&2; exit 1 ;;
	esac
done

for f in "$KEY" "$TOKEN_FILE" "$ARCHIVE" "$SIG_FILE"; do
	if [ ! -f "$f" ]; then
		echo "error: missing $f" >&2
		exit 1
	fi
done

# 1. Wait for the signed certificate to appear in the certificate repository.
deadline=$(( $(date +%s) + WAIT_MINUTES * 60 ))
while :; do
	code=$(curl -s -o /tmp/${APP_ID}.crt -w "%{http_code}" "$CERT_URL" || true)
	if [ "$code" = "200" ] && grep -q "BEGIN CERTIFICATE" /tmp/${APP_ID}.crt; then
		cp /tmp/${APP_ID}.crt "$CERT"
		chmod 644 "$CERT"
		echo "certificate: $CERT"
		break
	fi
	if [ "$(date +%s)" -ge "$deadline" ]; then
		echo "certificate not available yet: $CERT_URL" >&2
		exit 2
	fi
	echo "waiting for certificate ($code)..."
	sleep 60
done

TOKEN=$(cat "$TOKEN_FILE")
AUTH="Authorization: Token ${TOKEN}"

# 2. Register the app (or update its certificate).
APP_SIG=$(printf '%s' "$APP_ID" | openssl dgst -sha512 -sign "$KEY" | openssl base64)
python3 - "$CERT" "$APP_SIG" <<'PY'
import json, sys
cert = open(sys.argv[1]).read()
json.dump({
    "certificate": cert,
    "signature": sys.argv[2],
    "is_enterprise_only": False,
}, open("/tmp/appstore-register.json", "w"))
PY
code=$(curl -s -o /tmp/appstore-register-resp.json -w "%{http_code}" \
	-X POST "https://apps.nextcloud.com/api/v1/apps" \
	-H "$AUTH" -H "Content-Type: application/json" \
	--data-binary @/tmp/appstore-register.json)
echo "register app: HTTP $code"
cat /tmp/appstore-register-resp.json 2>/dev/null || true
echo
if [ "$code" != "201" ] && [ "$code" != "204" ]; then
	echo "error: app registration failed" >&2
	exit 3
fi

# 3. Upload the signed release.
RELEASE_SIG=$(tr -d '\n' < "$SIG_FILE")
python3 - "$DOWNLOAD" "$RELEASE_SIG" <<'PY'
import json, sys
json.dump({
    "download": sys.argv[1],
    "signature": sys.argv[2],
    "nightly": False,
}, open("/tmp/appstore-release.json", "w"))
PY
code=$(curl -s -o /tmp/appstore-release-resp.json -w "%{http_code}" \
	-X POST "https://apps.nextcloud.com/api/v1/apps/releases" \
	-H "$AUTH" -H "Content-Type: application/json" \
	--data-binary @/tmp/appstore-release.json)
echo "upload release: HTTP $code"
cat /tmp/appstore-release-resp.json 2>/dev/null || true
echo
if [ "$code" != "200" ] && [ "$code" != "201" ]; then
	echo "error: release upload failed" >&2
	exit 4
fi

echo "done: https://apps.nextcloud.com/apps/${APP_ID}"
