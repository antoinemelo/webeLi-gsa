#!/usr/bin/env bash
source "$(dirname "$0")/common.sh"
if ! msa_running; then
    echo "Aucun serveur MSA identifié sur $URL/."
    exit 0
fi
kill "$PID"
for _ in {1..30}; do
    if ! msa_running; then
        rm -f "$PID_FILE"
        echo "Serveur MSA arrêté."
        exit 0
    fi
    sleep 0.1
done
echo "Le serveur MSA est toujours actif. Voir $LOG_FILE" >&2
exit 1
