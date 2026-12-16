#!/bin/sh
# Guarda el JSON de MMDVMHost (MQTT) en un archivo que lee el dashboard
OUT="${DASH_MQTT_FILE:-/tmp/mmdvm-mqtt.jsonl}"
set -- -h "${MQTT_HOST:-127.0.0.1}" -p "${MQTT_PORT:-1883}" -t "${MQTT_TOPIC:-mmdvm/json}"
[ -n "$MQTT_USER" ] && set -- "$@" -u "$MQTT_USER" -P "$MQTT_PASS"
while true; do
  mosquitto_sub "$@" | while IFS= read -r line; do
    printf '%s\t%s\n' "$(date +%s)" "$line" >> "$OUT"
    if [ "$(wc -l < "$OUT")" -gt 3000 ]; then
      tail -n 2000 "$OUT" > "$OUT.tmp" && mv "$OUT.tmp" "$OUT"
    fi
  done
  sleep 5
done
