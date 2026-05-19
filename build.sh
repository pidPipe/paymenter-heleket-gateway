#!/usr/bin/env bash
# Packs Plugin/Heleket into a distributable ZIP for Paymenter's admin upload
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="$SCRIPT_DIR/"
OUT="$SCRIPT_DIR/heleket-gateway.zip"

command -v zip &>/dev/null || { echo "Error: zip not installed (brew install zip)"; exit 1; }

[ -d "$SRC" ] || { echo "Error: Heleket/ folder not found"; exit 1; }

cd "$SRC"
rm -f "$OUT"
zip -r "$OUT" . -x "*.DS_Store" -x "__MACOSX/*"

echo "Created: $OUT"
echo ""
echo "Installation for end users:"
echo "  1. Paymenter admin → Extensions → Upload Extension → select heleket-gateway.zip"
echo "  2. Admin → Gateways → Create → select Heleket → enter Merchant UUID + API Key"
