#!/usr/bin/env bash
# تجهيز سيرفر Ubuntu جديد (مرة واحدة بس). بيتشغل من WSL كده:
#   ssh root@IP 'bash -s' < deploy/server-setup.sh
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

echo "1/6 تحديث النظام..."
apt-get update -qq && apt-get -y -qq upgrade
apt-get -y -qq install ca-certificates curl ufw fail2ban unattended-upgrades rsync openssl

echo "2/6 تثبيت Docker..."
command -v docker >/dev/null || curl -fsSL https://get.docker.com | sh

echo "3/6 Swap 2GB (حماية من نفاد الذاكرة)..."
if ! swapon --show | grep -q /swapfile; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
  grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

echo "4/6 الجدار الناري: SSH و HTTP و HTTPS بس..."
ufw allow OpenSSH >/dev/null; ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null; ufw allow 443/udp >/dev/null
ufw --force enable >/dev/null

echo "5/6 تحديثات الأمان التلقائية + حماية SSH من التخمين..."
dpkg-reconfigure -f noninteractive unattended-upgrades >/dev/null
systemctl enable --now fail2ban >/dev/null

echo "6/6 الدخول بالمفتاح بس (من غير كلمة سر)..."
if [ -s /root/.ssh/authorized_keys ]; then
  printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/00-fashion-pos.conf
  # Ubuntu 24.04 بيشغّل SSH بالـ socket، فالـ reload ممكن يفشل وده عادي
  systemctl reload ssh 2>/dev/null || systemctl reload sshd 2>/dev/null || systemctl restart ssh.socket 2>/dev/null || true
else
  echo "  ⚠ مفيش مفتاح SSH متضاف، سبت الدخول بكلمة السر زي ما هو."
fi

mkdir -p /opt/fashion-pos
echo "السيرفر جاهز ✅"
