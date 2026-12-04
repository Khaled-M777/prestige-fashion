#!/usr/bin/env bash
# بيشتغل على السيرفر (deploy.sh بيناديه). أول مرة بيعمل ملفات .env بكلمات سر عشوائية.
set -euo pipefail
cd /opt/fashion-pos
: "${DOMAIN:?DOMAIN missing}"

if [ ! -f .env ]; then
  echo "  - أول مرة: بعمل كلمة سر للداتابيز"
  printf 'DOMAIN=%s\nDB_DATABASE=pos\nDB_USERNAME=pos\nDB_PASSWORD=%s\n' "$DOMAIN" "$(openssl rand -hex 24)" > .env
  chmod 600 .env
fi
sed -i "s|^DOMAIN=.*|DOMAIN=$DOMAIN|" .env
# كلمة سر داتابيز الموقع (MongoDB): بتتعمل مرة واحدة
grep -q '^MONGO_PASSWORD=' .env || echo "MONGO_PASSWORD=$(openssl rand -hex 24)" >> .env
set -a; . ./.env; set +a

NEWKEY=""
if [ ! -f src/.env ]; then
  sed -e "s|__DOMAIN__|$DOMAIN|g" -e "s|__DBPASS__|$DB_PASSWORD|" env.production.template > src/.env
  chmod 640 src/.env
  NEWKEY=1
fi
sed -i -e "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" -e "s|^CORS_ALLOWED_ORIGINS=.*|CORS_ALLOWED_ORIGINS=https://$DOMAIN|" src/.env

mkdir -p backups src/storage/framework/{cache,sessions,views} src/storage/logs src/bootstrap/cache

echo "  - تشغيل الحاويات"
mkdir -p caddy-sites site
# لو الموقع منشور، لازم نشغّله معانا (وإلا --remove-orphans ممكن يشيله)
PROFILES=""
[ -f site/BACKEND/.env ] && PROFILES="--profile site"
docker compose $PROFILES up -d --build --remove-orphans

echo "  - تثبيت مكتبات PHP"
docker compose exec -T app composer install --no-dev --optimize-autoloader --no-interaction --no-progress

if [ -n "$NEWKEY" ]; then
  docker compose exec -T app php artisan key:generate --force
fi

docker compose exec -T app sh -c "chown -R www-data:www-data storage bootstrap/cache && chown root:www-data .env && chmod 640 .env"

echo "  - تحديث الداتابيز"
docker compose exec -T -u www-data app php artisan migrate --force
docker compose exec -T -u www-data app php artisan permissions:sync
docker compose exec -T -u www-data app php artisan optimize:clear >/dev/null
docker compose exec -T -u www-data app php artisan optimize

# opcache بيحفظ الكود القديم: restart عشان النسخة الجديدة تشتغل
docker compose restart app >/dev/null
docker compose restart caddy >/dev/null

echo "  - تمام: https://$DOMAIN"
