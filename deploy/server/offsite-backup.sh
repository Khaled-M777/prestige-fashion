#!/usr/bin/env bash
# رفع النسخ الاحتياطية (الكاشير + الموقع) على Backblaze B2، وبيمسح من هناك اللي أقدم من 30 يوم.
# بيتشغل لوحده كل يوم 5:15 الفجر بتوقيت مصر (cron). تشغيل يدوي: prestige-offsite-backup
set -euo pipefail
CONF=/etc/prestige-offsite/rclone.conf
BUCKET=$(cat /etc/prestige-offsite/bucket)
DEST="b2:$BUCKET/backups"
SRC=/opt/fashion-pos/backups
KEEP_DAYS=${KEEP_DAYS:-30}

# النسخ اللي لسه بتتكتب (.tmp) مش بنرفعها
rclone copy "$SRC" "$DEST" --config "$CONF" --include 'pos-*.sql.gz' --include 'site-*.archive.gz' --transfers 2 --b2-hard-delete
rclone delete "$DEST" --config "$CONF" --min-age "${KEEP_DAYS}d" --b2-hard-delete
n=$(rclone lsf "$DEST" --config "$CONF" | wc -l)
date -u +%FT%TZ > /etc/prestige-offsite/last-ok
echo "$(date '+%F %T') OK — على B2 دلوقتي $n نسخة"
