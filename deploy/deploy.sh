#!/usr/bin/env bash
# نشر/تحديث البرنامج على السيرفر. بيتشغل من Ubuntu (WSL) من فولدر المشروع:
#   cd ~/fashion-pos && bash deploy/deploy.sh
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f deploy/deploy.conf ] || { echo "اعمل deploy/deploy.conf الأول (انسخ deploy.conf.example)"; exit 1; }
source deploy/deploy.conf
: "${SERVER:?}"; : "${DOMAIN:?}"
REMOTE=/opt/fashion-pos

echo "1/4 بناء الواجهة..."
(cd web && if [ -f package-lock.json ]; then npm ci --no-audit --no-fund --loglevel=error; else npm install --no-audit --no-fund --loglevel=error; fi && npm run build)

echo "2/4 رفع الملفات..."
ssh "$SERVER" "mkdir -p $REMOTE/src $REMOTE/web $REMOTE/backups"
rsync -az --delete --exclude-from=deploy/rsync-exclude.txt src/ "$SERVER:$REMOTE/src/"
rsync -az --delete web/dist/ "$SERVER:$REMOTE/web/"
rsync -az deploy/server/ "$SERVER:$REMOTE/"

echo "3/4 تشغيل وتحديث على السيرفر..."
ssh "$SERVER" "cd $REMOTE && DOMAIN='$DOMAIN' bash remote-deploy.sh"

echo "4/4 فحص..."
code=$(curl -s -o /dev/null -w '%{http_code}' "https://$DOMAIN/" || true)
echo "  الصفحة الرئيسية: $code (المفروض 200)"
echo "خلصنا ✅  https://$DOMAIN"
