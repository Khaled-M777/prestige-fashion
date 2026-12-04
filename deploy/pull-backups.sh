#!/usr/bin/env bash
# بينزّل النسخ الاحتياطية من السيرفر لجهازك (D:\fashion-pos-backups). شغّله مرة في الأسبوع على الأقل.
set -euo pipefail
cd "$(dirname "$0")/.."
source deploy/deploy.conf
mkdir -p /mnt/d/fashion-pos-backups
rsync -az "$SERVER:/opt/fashion-pos/backups/" /mnt/d/fashion-pos-backups/
ls -lh /mnt/d/fashion-pos-backups | tail -5
