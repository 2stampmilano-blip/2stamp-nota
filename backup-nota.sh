#!/bin/bash
# Backup cifrato del blocco note 2Stamp -> repo GitHub privato 2stamp-nota-backup
# La passphrase sta solo in /root/.nota_backup_pass (permessi root, mai nel repo).
set -euo pipefail

REPO_URL='git@github.com:2stampmilano-blip/2stamp-nota-backup.git'
SSH_KEY='/root/.ssh/nota_backup'
DATA_DIR='/data/2stamp/notepad/data'
PASS_FILE='/root/.nota_backup_pass'
WORK_DIR='/root/nota-backup-work'
KEEP_DAYS=90   # dopo 90 giorni i file backup vengono tolti (la cronologia git resta)

[ -r "$PASS_FILE" ]  || { echo "ERRORE: manca $PASS_FILE (passphrase)."; exit 1; }
[ -d "$DATA_DIR" ]   || { echo "ERRORE: manca $DATA_DIR."; exit 1; }
mkdir -p "$WORK_DIR"
cd "$WORK_DIR"

if [ ! -d .git ]; then
    git init -q
    git symbolic-ref HEAD refs/heads/main 2>/dev/null || true
fi
git remote add origin "$REPO_URL" 2>/dev/null || git remote set-url origin "$REPO_URL"

export GIT_SSH_COMMAND="ssh -i $SSH_KEY -o StrictHostKeyChecking=accept-new"

STAMP="$(date +%Y-%m-%d)"
tar -C "$(dirname "$DATA_DIR")" -czf - "$(basename "$DATA_DIR")" \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt \
      -out "backup-$STAMP.tar.gz.enc" -pass file:"$PASS_FILE"

# pulizia file piu' vecchi di KEEP_DAYS giorni
find . -maxdepth 1 -name 'backup-*.tar.gz.enc' -mtime +"$KEEP_DAYS" -delete

git add -A
git -c user.name='Server 2Stamp' -c user.email='2stampmilano@gmail.com' \
    commit -qm "backup $STAMP" || true
git push -q origin main
echo "Backup OK: backup-$STAMP.tar.gz.enc"
