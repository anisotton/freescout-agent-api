#!/usr/bin/env bash
# Deploy do módulo AgentApi para produção.
# Uso: scripts/deploy.sh
set -euo pipefail

SERVER=root@38.242.232.132
CONTAINER=freescout-v11sns1lgwqcmbsndstiutbc
VOLUME_DIR=/var/lib/docker/volumes/v11sns1lgwqcmbsndstiutbc_freescout-data/_data
DEST="$VOLUME_DIR/Modules/AgentApi"
REPO_DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "==> Sincronizando módulo para $SERVER:$DEST"
ssh "$SERVER" "mkdir -p $DEST"
rsync -az --delete \
  --exclude '.git' --exclude 'dev' --exclude 'docs' --exclude 'tests' --exclude 'scripts' --exclude 'skill' \
  "$REPO_DIR/" "$SERVER:$DEST/"

echo "==> Ajustando dono dos arquivos"
ssh "$SERVER" "chown -R \$(stat -c '%u:%g' $VOLUME_DIR/Modules) $DEST"

echo "==> Ativando módulo e limpando caches"
ssh "$SERVER" "docker exec $CONTAINER sh -c 'cd /www/html && php artisan freescout:clear-cache >/dev/null && php artisan module:enable AgentApi && php artisan freescout:clear-cache >/dev/null'"

echo "==> Ping"
curl -s https://support.isotton.com.br/api/agent/ping
echo
echo "Deploy concluído."
