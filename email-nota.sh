#!/bin/bash
# Invio settimanale del blocco note via Gmail -> casella indicata in /root/.nota_email_dest
# Credenziali Gmail (app password) in /root/.nota_netrc, leggibile solo da root.
set -euo pipefail

NOTE='/data/2stamp/notepad/data/nota.txt'
NETRC='/root/.nota_netrc'
DEST_FILE='/root/.nota_email_dest'
FROM='2stampmilano@gmail.com'

[ -f "$NOTE" ]      || { echo "ERRORE: manca $NOTE"; exit 1; }
[ -f "$NETRC" ]     || { echo "ERRORE: manca $NETRC (credenziali Gmail)"; exit 1; }
[ -s "$DEST_FILE" ] || { echo "ERRORE: manca $DEST_FILE (destinatario)"; exit 1; }

TO="$(tr -d '[:space:]' < "$DEST_FILE")"
TMP="$(mktemp)"
trap 'rm -f "$TMP"' EXIT

{
  echo "From: Blocco note 2Stamp <$FROM>"
  echo "To: $TO"
  echo "Subject: Blocco note 2Stamp - $(date '+%d/%m/%Y')"
  echo "Content-Type: text/plain; charset=utf-8"
  echo
  cat "$NOTE"
} > "$TMP"

curl -sS --max-time 60 --url 'smtp://smtp.gmail.com:587' --ssl-reqd \
     --netrc-file "$NETRC" \
     --mail-from "$FROM" --mail-rcpt "$TO" \
     -T "$TMP" < /dev/null

echo "Email inviata a $TO"
