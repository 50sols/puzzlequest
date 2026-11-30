#!/bin/bash
# PuzzleQuest upload key: CREATE LOCALLY, NEVER COMMIT OR SHARE.
set -euo pipefail
umask 077

KEY_DIR="$HOME/.puzzlequest-play-upload"
KEY_FILE="$KEY_DIR/PuzzleQuest-Upload-Key.jks"
B64_FILE="$KEY_DIR/ANDROID_KEYSTORE_BASE64.txt"
ALIAS="puzzlequest_upload"

printf '\nPuzzleQuest — Google Play Upload Key (first release)\n'
printf '%s\n' '------------------------------------------------'
printf 'This runs on YOUR Mac only; no secret material is sent to GitHub.\n\n'

if ! command -v keytool >/dev/null 2>&1; then
  echo "Java keytool is missing. Install a trusted JDK 17+ (e.g., Temurin), then retry."
  exit 1
fi
mkdir -p "$KEY_DIR"
chmod 700 "$KEY_DIR"
if [ -e "$KEY_FILE" ] || [ -L "$KEY_FILE" ]; then
  echo "Key already exists at: $KEY_FILE"
  echo "STOP: do not rotate, delete or overwrite your existing Play upload key."
  exit 1
fi

echo "When prompted, create a LONG random password and save it in your password manager."
echo "For simplicity, press ENTER when asked for the key password (same as keystore password)."
echo "Do not paste the password into chats, screenshots, or repository files."
echo
keytool -genkeypair -v \
  -keystore "$KEY_FILE" \
  -storetype JKS \
  -alias "$ALIAS" \
  -keyalg RSA -keysize 4096 -validity 10000 \
  -dname "CN=PuzzleQuest Upload Key, OU=Mobile Apps, O=50sols, C=KW"

chmod 600 "$KEY_FILE"
base64 < "$KEY_FILE" | tr -d '\r\n' > "$B64_FILE"
chmod 600 "$B64_FILE"
echo
echo "Created PRIVATE signing material:"
echo "  Keystore: $KEY_FILE"
echo "  Base64 (SECRET): $B64_FILE"
echo "  Alias: $ALIAS"
echo
echo "GitHub -> 50sols/puzzlequest -> Settings -> Environments -> play-production"
echo "Add these four Environment secrets:"
echo "  ANDROID_KEYSTORE_BASE64   = contents of ANDROID_KEYSTORE_BASE64.txt"
echo "  ANDROID_KEYSTORE_PASSWORD = keystore password (password manager)"
echo "  ANDROID_KEY_ALIAS         = $ALIAS"
echo "  ANDROID_KEY_PASSWORD      = key password (same as keystore password if ENTER)"
echo
echo "To COPY the base64 into the Mac clipboard, use this command (never share it):"
printf '  pbcopy < "%s"\n' "$B64_FILE"
echo
echo "BACKUP your .jks on a separate encrypted drive and password manager."
echo "Once the GitHub secret is stored, DELETE the temporary .txt base64 file."
echo "DO NOT delete the original .jks or lose its password."
echo
echo "Public upload certificate fingerprint (safe to compare in Play Console):"
keytool -list -v -keystore "$KEY_FILE" -alias "$ALIAS" | grep -E '(SHA1:|SHA256:)' || true
