#!/usr/bin/env bash
# تفعيل النسخ الاحتياطي على Backblaze B2 (مرة واحدة). من Ubuntu (WSL) في فولدر المشروع:
#   cd ~/fashion-pos && bash deploy/offsite-setup.sh
# المفاتيح بتتكتب مخفية ومش بتتحفظ على جهازك، بتروح على السيرفر بس.
set -euo pipefail
cd "$(dirname "$0")/.."
source deploy/deploy.conf
: "${SERVER:?}"

read -r -p "اسم الـ Bucket: " BUCKET
read -r -p "keyID: " KID
read -r -s -p "applicationKey (مش هيظهر): " KEY; echo
[ -n "$BUCKET" ] && [ -n "$KID" ] && [ -n "$KEY" ] || { echo "❌ لازم التلاتة"; exit 1; }

echo "1/4 تسطيب rclone على السيرفر..."
ssh "$SERVER" "command -v rclone >/dev/null || (apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq rclone >/dev/null); mkdir -p /etc/prestige-offsite && chmod 700 /etc/prestige-offsite"

echo "2/4 حفظ المفاتيح على السيرفر..."
# المفاتيح بتتبعت من خلال stdin مش في سطر الأمر، عشان متظهرش في قايمة العمليات
printf '[b2]\ntype = b2\naccount = %s\nkey = %s\nhard_delete = true\n' "$KID" "$KEY" | ssh "$SERVER" "umask 077 && cat > /etc/prestige-offsite/rclone.conf"
printf '%s\n' "$BUCKET" | ssh "$SERVER" "cat > /etc/prestige-offsite/bucket"
unset KEY KID

echo "3/4 السكريبت والجدول اليومي..."
scp -q deploy/server/offsite-backup.sh "$SERVER:/usr/local/bin/prestige-offsite-backup"
ssh "$SERVER" "chmod 755 /usr/local/bin/prestige-offsite-backup && echo '15 2 * * * root /usr/local/bin/prestige-offsite-backup >> /var/log/prestige-offsite.log 2>&1' > /etc/cron.d/prestige-offsite && chmod 644 /etc/cron.d/prestige-offsite"

echo "4/4 نسخة حالاً + رفعها..."
ssh "$SERVER" "cd /opt/fashion-pos && docker compose exec -T backup sh /backup.sh && (docker compose --profile site exec -T mongo-backup bash /mongo-backup.sh || true) && /usr/local/bin/prestige-offsite-backup && rclone lsl b2:\$(cat /etc/prestige-offsite/bucket)/backups --config /etc/prestige-offsite/rclone.conf"
echo "خلصنا ✅ النسخ هتترفع لوحدها كل يوم 5:15 الفجر"
