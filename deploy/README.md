# رفع البرنامج على السيرفر

سيرفر واحد بيشيل كل المحلات. الواجهة والـ API على نفس الدومين، وشهادة HTTPS بتتعمل لوحدها.

## مرة واحدة بس
1. **مفتاح SSH (في Ubuntu):** `ssh-keygen -t ed25519` ← Enter على كل الأسئلة، بعدين `cat ~/.ssh/id_ed25519.pub` وانسخ السطر.
2. **السيرفر:** اعمل VPS بـ Ubuntu 24.04 (2 CPU / 4GB RAM كفاية)، والصق المفتاح في خانة SSH key وانت بتعمله.
3. **الدومين:** اعمل A record باسم `pos` يشاور على IP السيرفر (مثلاً pos.example.com).
4. **الإعدادات:** `cp deploy/deploy.conf.example deploy/deploy.conf` وعدّل SERVER و DOMAIN.
5. **تجهيز السيرفر:** `ssh root@IP 'bash -s' < deploy/server-setup.sh`
6. **النشر:** `bash deploy/deploy.sh`
7. **حساب الإدارة:** `ssh -t root@IP "cd /opt/fashion-pos && docker compose exec -u www-data app php artisan admin:create اسمك"`

## كل تحديث
`bash deploy/deploy.sh` (بيبني الواجهة، يرفع الكود، يحدّث الداتابيز، ويعيد التشغيل)

## النسخ الاحتياطي
- السيرفر بياخد نسخة من الداتابيز كل يوم 4 الفجر، ويحتفظ بآخر 14 يوم في `/opt/fashion-pos/backups`.
- نزّلها على جهازك مرة في الأسبوع على الأقل: `bash deploy/pull-backups.sh` (بتنزل في D:\fashion-pos-backups).

## أوامر مفيدة على السيرفر (cd /opt/fashion-pos)
- الحالة: `docker compose ps`
- آخر أخطاء البرنامج: `tail -50 src/storage/logs/laravel-$(date +%F).log`
- لوج HTTPS والدومين: `docker compose logs --tail=50 caddy`
- نسخة احتياطية حالاً: `docker compose exec backup sh /backup.sh`
- استرجاع نسخة (⚠ بتمسح الداتا الحالية): `gunzip -c backups/FILE.sql.gz | docker compose exec -T postgres psql -U pos -d pos`
- داتابيز الموقع (MongoDB) ليها نسخة كل يوم 4:30 الفجر في نفس الفولدر باسم `site-*.archive.gz`.
  نسخة حالاً: `docker compose --profile site exec mongo-backup bash /mongo-backup.sh`
  استرجاع (⚠ بيمسح داتا الموقع الحالية): `docker compose --profile site exec -T mongo sh -c 'mongorestore --uri="mongodb://samy:$MONGO_INITDB_ROOT_PASSWORD@localhost:27017/?authSource=admin" --archive --gzip --drop' < backups/site-FILE.archive.gz`

## نسخة برا السيرفر (Backblaze B2)
- تفعيل مرة واحدة: `bash deploy/offsite-setup.sh` (بيسألك عن اسم الـ Bucket و keyID و applicationKey).
- بيرفع نسخ الكاشير والموقع كل يوم 5:15 الفجر، وبيحتفظ بآخر 30 يوم على B2.
- آخر رفع: `ssh root@IP "tail -5 /var/log/prestige-offsite.log"`
- تنزيل نسخة من B2 للسيرفر: `ssh root@IP "rclone copy b2:BUCKET/backups/FILE /opt/fashion-pos/backups --config /etc/prestige-offsite/rclone.conf"` وبعدين استرجعها بأوامر الاسترجاع اللي فوق.
