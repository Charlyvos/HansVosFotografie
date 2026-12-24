#!/usr/bin/env bash
# Lokale ontwikkelserver voor Hans Vos Fotografie.
#
# Gebruik (vanuit de projectmap):
#   bash scripts/dev.sh start      server starten (op de achtergrond)
#   bash scripts/dev.sh stop       server stoppen
#   bash scripts/dev.sh restart    stoppen en weer starten
#   bash scripts/dev.sh status     laten zien of de server draait
#   bash scripts/dev.sh migrate    databasemigraties uitvoeren
#   bash scripts/dev.sh test       automatische controles draaien
#   bash scripts/dev.sh import     foto's importeren (zie docs/PORTFOLIO_IMPORT.md)
#   bash scripts/dev.sh logs       laatste regels van het serverlog
#
# Andere poort: PORT=8080 bash scripts/dev.sh start

set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
HOST="127.0.0.1"
PORT="${PORT:-8000}"
PID_FILE="$ROOT/storage/dev-server.pid"
LOG_FILE="$ROOT/storage/logs/dev-server.log"

is_running() {
  [ -f "$PID_FILE" ] || return 1
  local pid
  pid="$(cat "$PID_FILE" 2>/dev/null)"
  [ -n "$pid" ] || return 1
  kill -0 "$pid" 2>/dev/null || return 1
  ps -p "$pid" -o command= 2>/dev/null | grep -q "php.*-S"
}

require_php() {
  if ! command -v php >/dev/null 2>&1; then
    echo "PHP niet gevonden. Controleer met: php -v"
    exit 1
  fi
  if ! php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);'; then
    echo "PHP 8.2 of hoger is nodig. Gevonden: $(php -r 'echo PHP_VERSION;')"
    exit 1
  fi
  if ! php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);'; then
    echo "Let op: PHP $(php -r 'echo PHP_VERSION;') in plaats van 8.4. Het werkt, maar test later ook op 8.4."
  fi
  local missing=""
  for ext in pdo_sqlite mbstring; do
    php -r "exit(extension_loaded('$ext') ? 0 : 1);" || missing="$missing $ext"
  done
  if [ -n "$missing" ]; then
    echo "Ontbrekende PHP-extensies:$missing"
    exit 1
  fi
}

ensure_local_config() {
  if [ ! -f "$ROOT/config/config.local.php" ]; then
    cp "$ROOT/config/config.local.example.php" "$ROOT/config/config.local.php"
    echo "config/config.local.php aangemaakt (env = local)."
  fi
}

cmd_start() {
  require_php
  ensure_local_config
  mkdir -p "$ROOT/storage/logs" "$ROOT/storage/database" "$ROOT/storage/cache"

  if is_running; then
    echo "De server draait al: http://$HOST:$PORT/"
    return 0
  fi
  rm -f "$PID_FILE"

  if command -v lsof >/dev/null 2>&1 && lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
    echo "Poort $PORT is al in gebruik door een ander programma."
    echo "Kies een andere poort, bijvoorbeeld: PORT=8080 bash scripts/dev.sh start"
    exit 1
  fi

  echo "Database bijwerken..."
  php "$ROOT/scripts/migrate.php" || { echo "Migratie mislukt."; exit 1; }

  nohup php -S "$HOST:$PORT" -t "$ROOT/public" "$ROOT/scripts/dev-router.php" >>"$LOG_FILE" 2>&1 &
  echo $! > "$PID_FILE"
  sleep 1

  if is_running; then
    echo "Server gestart: http://$HOST:$PORT/"
    echo "Stoppen met:   bash scripts/dev.sh stop"
  else
    echo "Starten mislukt. Bekijk het log met: bash scripts/dev.sh logs"
    rm -f "$PID_FILE"
    exit 1
  fi
}

cmd_stop() {
  if ! is_running; then
    echo "De server draait niet."
    rm -f "$PID_FILE"
    return 0
  fi
  local pid
  pid="$(cat "$PID_FILE")"
  kill "$pid" 2>/dev/null
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    kill -0 "$pid" 2>/dev/null || break
    sleep 0.5
  done
  if kill -0 "$pid" 2>/dev/null; then
    kill -9 "$pid" 2>/dev/null
  fi
  rm -f "$PID_FILE"
  echo "Server gestopt."
}

cmd_status() {
  if is_running; then
    echo "De server draait: http://$HOST:$PORT/ (pid $(cat "$PID_FILE"))"
    if command -v curl >/dev/null 2>&1; then
      echo
      curl -fsS "http://$HOST:$PORT/_status" || echo "(statuspagina niet bereikbaar)"
    fi
  else
    echo "De server draait niet."
  fi
}

case "${1:-}" in
  start)   cmd_start ;;
  stop)    cmd_stop ;;
  restart) cmd_stop; cmd_start ;;
  status)  cmd_status ;;
  migrate) require_php; ensure_local_config; php "$ROOT/scripts/migrate.php" ;;
  test)    require_php; ensure_local_config; rc=0; for t in media-selectie cms-beheer ronde2 rich-text rich-editor media-ux upload-portfolio smoke cms content pages page-images services media media-admin; do php "$ROOT/tests/$t.php" || rc=1; done; exit $rc ;;
  import)  require_php; ensure_local_config; shift; php "$ROOT/scripts/import-photos.php" "$@" ;;
  logs)    tail -n 50 "$LOG_FILE" 2>/dev/null || echo "Nog geen log." ;;
  *)       sed -n '2,16p' "${BASH_SOURCE[0]}" ;;
esac
