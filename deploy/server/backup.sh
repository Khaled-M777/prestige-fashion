#!/bin/sh
# نسخة احتياطية مضغوطة من الداتابيز + مسح النسخ الأقدم من KEEP_DAYS يوم
set -e
f="/backups/pos-$(date +%Y-%m-%d-%H%M).sql.gz"
pg_dump --no-owner --clean --if-exists | gzip > "$f.tmp"
mv "$f.tmp" "$f"
find /backups -name 'pos-*.sql.gz' -mtime +"${KEEP_DAYS:-14}" -delete
echo "$(date) OK $f $(du -h "$f" | cut -f1)"
