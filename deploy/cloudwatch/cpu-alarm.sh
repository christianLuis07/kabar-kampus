#!/usr/bin/env bash
# ==============================================================================
# Kabar Kampus - Pembuatan CloudWatch Alarm CPUUtilization App Server (AWS CLI)
# ==============================================================================
# Membuat alarm "kabar-kampus-app-cpu-high" pada metrik hypervisor AWS/EC2
# CPUUtilization > 70% dengan Period=300 detik dan EvaluationPeriods=1 agar
# sesuai Basic Monitoring EC2 tanpa biaya Detailed Monitoring tambahan.
#
# Penggunaan:
#   APP_INSTANCE_ID="i-0123456789abcdef0" \
#   SNS_TOPIC_ARN="arn:aws:sns:us-east-1:<ACCOUNT_ID>:kabar-kampus-alerts" \
#   bash cpu-alarm.sh
#
# Pengujian beban CPU (jalankan di EC2 App Server setelah alarm dibuat):
#   sudo apt-get update && sudo apt-get install -y stress-ng
#   stress-ng --cpu 2 --timeout 420s
#
# Pemeriksaan status alarm lewat AWS CLI:
#   aws cloudwatch describe-alarms \
#     --region us-east-1 \
#     --alarm-names kabar-kampus-app-cpu-high \
#     --query 'MetricAlarms[0].{Name:AlarmName,State:StateValue,Reason:StateReason}'
# ==============================================================================

set -euo pipefail

AWS_REGION="${AWS_REGION:-us-east-1}"
ALARM_NAME="${ALARM_NAME:-kabar-kampus-app-cpu-high}"
APP_INSTANCE_ID="${APP_INSTANCE_ID:-}"
SNS_TOPIC_ARN="${SNS_TOPIC_ARN:-}"
CPU_THRESHOLD="${CPU_THRESHOLD:-70}"

if [[ -z "$APP_INSTANCE_ID" ]]; then
  echo "Variabel APP_INSTANCE_ID wajib diisi (contoh: i-0123456789abcdef0)." >&2
  exit 1
fi

if [[ -z "$SNS_TOPIC_ARN" ]]; then
  echo "Variabel SNS_TOPIC_ARN wajib diisi (contoh: arn:aws:sns:us-east-1:123456789012:kabar-kampus-alerts)." >&2
  exit 1
fi

echo "Membuat CloudWatch Alarm '${ALARM_NAME}' untuk instance '${APP_INSTANCE_ID}' di ${AWS_REGION}..."

aws cloudwatch put-metric-alarm \
  --region "$AWS_REGION" \
  --alarm-name "$ALARM_NAME" \
  --alarm-description "Peringatan CPU tinggi (> ${CPU_THRESHOLD}% selama 5 menit) pada App Server Kabar Kampus (${APP_INSTANCE_ID})." \
  --namespace "AWS/EC2" \
  --metric-name "CPUUtilization" \
  --dimensions "Name=InstanceId,Value=${APP_INSTANCE_ID}" \
  --statistic "Average" \
  --period 300 \
  --evaluation-periods 1 \
  --datapoints-to-alarm 1 \
  --threshold "$CPU_THRESHOLD" \
  --comparison-operator "GreaterThanThreshold" \
  --treat-missing-data "notBreaching" \
  --alarm-actions "$SNS_TOPIC_ARN" \
  --ok-actions "$SNS_TOPIC_ARN"

echo "Alarm berhasil dibuat. Status saat ini:"
aws cloudwatch describe-alarms \
  --region "$AWS_REGION" \
  --alarm-names "$ALARM_NAME" \
  --query 'MetricAlarms[0].{AlarmName:AlarmName,StateValue:StateValue,Threshold:Threshold,Period:Period}' \
  --output table

cat <<'EOF'

Langkah uji pemicu alarm (jalankan di EC2 App Server melalui SSH jump host):
  sudo apt-get update && sudo apt-get install -y stress-ng
  stress-ng --cpu 2 --timeout 420s

Tunggu sekitar 5-6 menit (1 periode Basic Monitoring 300 detik) hingga status
alarm berubah menjadi ALARM dan email peringatan masuk ke inbox admin.
Setelah proses stress-ng selesai, tunggu 1 periode lagi untuk menerima email
pemulihan (OK).
EOF
