#!/usr/bin/env bash
source "$(dirname "$0")/common.sh"
if msa_running && msa_ready; then
    echo "GSA actif sur $URL/ (PID $PID)"
    exit 0
fi
echo "GSA indisponible sur $URL/. Voir $LOG_FILE"
exit 1
