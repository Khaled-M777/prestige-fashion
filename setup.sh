#!/usr/bin/env bash
# الخطوة 1: تثبيت Laravel والحزم الأساسية داخل Docker
# الاستخدام:  bash setup.sh
set -euo pipefail

cd "$(dirname "$0")"

if [ -f src/artisan ]; then
  echo "⚠️  مشروع Laravel موجود بالفعل في src/. وقفت عشان ما أمسحش شغلك."
  exit 1
fi

echo "▶ 1/7 بناء حاويات Docker..."
docker compose build

echo "▶ 2/7 تشغيل قاعدة البيانات وRedis..."
docker compose up -d postgres redis mailpit

echo "▶ 3/7 إنشاء مشروع Laravel..."
mkdir -p src
docker compose run --rm --no-deps app \
  sh -c "composer create-project laravel/laravel /tmp/laravel --prefer-dist --no-interaction && cp -a /tmp/laravel/. /var/www/html/"

echo "▶ 4/7 نسخ ملف البيئة..."
cp .env.example src/.env

echo "▶ 5/7 تثبيت الحزم الأساسية..."
docker compose run --rm app composer require \
  stancl/tenancy \
  spatie/laravel-permission \
  spatie/laravel-activitylog \
  laravel/sanctum \
  predis/predis \
  --no-interaction

echo "▶ 6/7 مفتاح التطبيق وتشغيل الـ migrations الأساسية..."
docker compose run --rm app php artisan key:generate
docker compose up -d
sleep 5
docker compose exec app php artisan migrate --force

echo "▶ 7/7 تم ✅"
echo ""
echo "  التطبيق:        http://localhost:8080"
echo "  صندوق الإيميل:  http://localhost:8025"
echo "  PostgreSQL:     localhost:5432  (pos / secret)"
