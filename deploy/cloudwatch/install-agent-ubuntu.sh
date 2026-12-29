#!/usr/bin/env bash
# ==============================================================================
# Kabar Kampus - Instalasi & Konfigurasi Amazon CloudWatch Agent (Ubuntu 24.04)
# ==============================================================================
# Jalankan di EC2 App Server (default) atau EC2 Web Server (--role web).
# Prasyarat:
#   1. EC2 memakai instance profile yang berisi LabRole (biasanya LabInstanceProfile;
#      periksa nama profile aktual di Learner Lab).
#   2. Akses keluar HTTPS (TCP 443) ke endpoint CloudWatch us-east-1 aktif
#      (pada App Server Private Subnet, butuh NAT Gateway aktif dan NACL-Public
#      mengizinkan inbound TCP 80/443 dari 10.0.3.0/24).
#
# Penggunaan:
#   sudo bash install-agent-ubuntu.sh              # untuk App Server
#   sudo bash install-agent-ubuntu.sh --role web   # untuk Web Server (opsional)
# ==============================================================================

set -euo pipefail

ROLE="app"
REGION="us-east-1"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --role)
      ROLE="${2:-}"
      shift 2
      ;;
    --region)
      REGION="${2:-}"
      shift 2
      ;;
    *)
      echo "Argumen tidak dikenal: $1" >&2
      echo "Penggunaan: sudo bash $0 [--role app|web] [--region us-east-1]" >&2
      exit 1
      ;;
  esac
done

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Skrip ini harus dijalankan sebagai root (gunakan sudo)." >&2
  exit 1
fi

case "$ROLE" in
  app)
    CONFIG_SRC="${SCRIPT_DIR}/amazon-cloudwatch-agent.json"
    ;;
  web)
    CONFIG_SRC="${SCRIPT_DIR}/web-server-agent.json"
    ;;
  *)
    echo "Nilai --role harus 'app' atau 'web', diterima: '${ROLE}'" >&2
    exit 1
    ;;
esac

if [[ ! -f "$CONFIG_SRC" ]]; then
  echo "Berkas konfigurasi tidak ditemukan: ${CONFIG_SRC}" >&2
  exit 1
fi

ARCH="$(dpkg --print-architecture)"
case "$ARCH" in
  amd64|arm64) ;;
  *)
    echo "Arsitektur tidak didukung oleh paket resmi CloudWatch Agent: ${ARCH}" >&2
    exit 1
    ;;
esac

DEB_URL="https://amazoncloudwatch-agent-${REGION}.s3.${REGION}.amazonaws.com/ubuntu/${ARCH}/latest/amazon-cloudwatch-agent.deb"
TMP_DEB="/tmp/amazon-cloudwatch-agent.deb"

echo "[1/5] Mengunduh paket resmi Amazon CloudWatch Agent (${ARCH}, ${REGION})..."
curl -fsSL "$DEB_URL" -o "$TMP_DEB"

echo "[2/5] Memasang paket amazon-cloudwatch-agent..."
dpkg -i -E "$TMP_DEB"
rm -f "$TMP_DEB"

echo "[3/5] Memastikan direktori log dan berkas konfigurasi tersedia..."
mkdir -p /var/log/nginx
if [[ "$ROLE" == "app" ]]; then
  install -d -o www-data -g www-data -m 0750 /var/log/kabar-kampus
  # touch mempertahankan isi log yang sudah ada.
  touch /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log
  chown www-data:www-data /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log
  chmod 0640 /var/log/kabar-kampus/app.log /var/log/kabar-kampus/php-error.log
fi

CONFIG_DEST="/opt/aws/amazon-cloudwatch-agent/etc/amazon-cloudwatch-agent.json"
install -m 0644 "$CONFIG_SRC" "$CONFIG_DEST"

echo "[4/5] Menerapkan konfigurasi dan memulai layanan amazon-cloudwatch-agent..."
/opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl \
  -a fetch-config \
  -m ec2 \
  -s \
  -c "file:${CONFIG_DEST}"

systemctl enable amazon-cloudwatch-agent

echo "[5/5] Memeriksa status layanan..."
/opt/aws/amazon-cloudwatch-agent/bin/amazon-cloudwatch-agent-ctl -a status

echo "Selesai. Periksa log group '/kabar-kampus/*' dan namespace metrik 'CWAgent' di CloudWatch (${REGION})."
