#!/usr/bin/env bash
set -euo pipefail
umask 077
SERVER_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(dirname "$SERVER_DIR")"
export MSA_STORAGE_DIR="${MSA_STORAGE_DIR:-$ROOT/storage}"
export MSA_DEV=1
HOST="127.0.0.1"
PORT="${MSA_PORT:-8091}"
PHP_BIN="${PHP_BIN:-php}"
if [[ "$MSA_STORAGE_DIR" != /* || ! "$PORT" =~ ^[1-9][0-9]{0,4}$ ]] || (( PORT > 65535 )); then
    echo "Vérifiez MSA_STORAGE_DIR (chemin absolu) et MSA_PORT (1 à 65535)." >&2
    exit 1
fi
URL="http://$HOST:$PORT"
PID_FILE="$MSA_STORAGE_DIR/server-$PORT.pid"
LOG_FILE="$MSA_STORAGE_DIR/server-$PORT.log"

msa_running() {
    server_moved=0
    [[ -f "$PID_FILE" ]] || return 1
    PID="$(cat "$PID_FILE")"
    [[ "$PID" =~ ^[1-9][0-9]*$ ]] || return 1
    local args
    args="$(ps -p "$PID" -o args= 2>/dev/null)" || return 1
    [[ "$args" == *"-S $HOST:$PORT -t $ROOT/public $SERVER_DIR/router.php" ]] && return 0
    # Après un déplacement, le même serveur écrit encore dans le journal local.
    local previous="${args#*"-S $HOST:$PORT -t "}"
    previous="${previous%%/public /*}"
    [[ "$previous" == /* && "$args" == *"-S $HOST:$PORT -t $previous/public $previous/server/router.php" \
        && ! -e "$previous/server/router.php" && /proc/$PID/fd/1 -ef "$LOG_FILE" ]] || return 1
    server_moved=1
}

msa_ready() {
    [[ "${server_moved:-0}" == 0 ]] || return 1
    [[ "$(curl --silent --fail --max-time 2 --noproxy '*' "$URL/_health")" == '{"status":"ok","app":"gsa"}' ]]
}
