#!/usr/bin/env bash
source "$(dirname "$0")/common.sh"
command -v curl >/dev/null
"$PHP_BIN" -r '
foreach (["pdo_sqlite", "curl", "mbstring"] as $module) {
    if (PHP_VERSION_ID < 80200 || !extension_loaded($module)) {
        fwrite(STDERR, "MSA demande PHP 8.2+, pdo_sqlite, curl et mbstring.\n");
        exit(1);
    }
}'
mkdir -p "$MSA_STORAGE_DIR"
if msa_running; then
    msa_ready || { echo "Serveur indisponible. Voir $LOG_FILE" >&2; exit 1; }
    echo "MSA est déjà accessible sur $URL/"
    "$PHP_BIN" "$ROOT/bin/activation.php"
    exit 0
fi

nohup "$PHP_BIN" -d opcache.enable_cli=0 -S "$HOST:$PORT" -t "$ROOT/public" "$SERVER_DIR/router.php" \
    >>"$LOG_FILE" 2>&1 </dev/null &
PID=$!
echo "$PID" > "$PID_FILE"
for _ in {1..40}; do
    if ! kill -0 "$PID" 2>/dev/null; then break; fi
    if msa_ready && msa_running; then
        if ! "$PHP_BIN" "$ROOT/bin/activation.php"; then
            kill "$PID"
            rm -f "$PID_FILE"
            exit 1
        fi
        echo "MSA en test sur $URL/ (PID $PID)"
        echo "Journal local : $LOG_FILE"
        exit 0
    fi
    sleep 0.1
done
if msa_running; then kill "$PID"; fi
rm -f "$PID_FILE"
echo "Démarrage impossible sur $URL/. Voir $LOG_FILE" >&2
exit 1
