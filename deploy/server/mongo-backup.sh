#!/bin/bash
# نسخة احتياطية مضغوطة من داتابيز الموقع (MongoDB) + مسح الأقدم من KEEP_DAYS يوم.
#   loop: بيستنى لحد الساعة 01:30 UTC (4:30 الفجر بتوقيت مصر) كل يوم
#   من غير loop: نسخة دلوقتي (مثلاً: docker compose --profile site exec mongo-backup bash /mongo-backup.sh)
set -u
run() {
  f="/backups/site-$(date +%Y-%m-%d-%H%M).archive.gz"
  if mongodump --uri="$MONGO_URI" --archive="$f.tmp" --gzip --quiet; then
    mv "$f.tmp" "$f"
    echo "$(date) OK $f $(du -h "$f" | cut -f1)"
  else
    rm -f "$f.tmp"
    echo "$(date) FAILED site backup"
  fi
  find /backups -name 'site-*.archive.gz' -mtime +"${KEEP_DAYS:-14}" -delete
}
if [ "${1:-}" != "loop" ]; then run; exit 0; fi
while :; do
  now=$(date +%s)
  next=$(date -d "today 01:30" +%s)
  [ "$next" -le "$now" ] && next=$(date -d "tomorrow 01:30" +%s)
  sleep $((next - now))
  run >> /backups/backup.log 2>&1
done
