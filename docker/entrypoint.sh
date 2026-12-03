#!/bin/sh
set -eu
APP="${NN_APP_ROOT:-/var/www/nncms}"
cd "$APP"

for d in data runtime runtime/cache runtime/log runtime/tmp upload; do
  mkdir -p "$d"
done
if [ ! -f data/.htaccess ]; then
  cat <<'EOF' > data/.htaccess
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
EOF
fi

if [ ! -f data/install.lock ] && [ -n "${NN_DB_HOST:-}" ]; then
  echo "[nncms] waiting for database ${NN_DB_HOST}:${NN_DB_PORT:-3306} ..."
  i=0
  while [ "$i" -lt 60 ]; do
    if php -r "try { new PDO('mysql:host='.getenv('NN_DB_HOST').';port='.(getenv('NN_DB_PORT')?:3306), getenv('NN_DB_USER'), getenv('NN_DB_PASSWORD')); exit(0);} catch (Throwable \$e) { exit(1);}" 2>/dev/null; then
      break
    fi
    i=$((i+1))
    sleep 2
  done
fi

chown -R www-data:www-data data runtime upload plugins template

if [ "${NN_ROLE:-app}" = worker ]; then
  exec su -s /bin/sh www-data -c 'trap "exit 0" TERM INT; while :; do php tools/queue_worker.php --limit=1; sleep 2 & wait $!; done'
fi

is_alive() {
  kill -0 "$1" 2>/dev/null || return 1
  if [ -r "/proc/$1/status" ]; then
    grep -q '^State:[[:space:]]*Z' "/proc/$1/status" && return 1
  fi
  return 0
}

php-fpm -F &
FPM_PID=$!
nginx -g 'daemon off;' &
NGX_PID=$!

term_handler() {
  kill -QUIT "$FPM_PID" "$NGX_PID" 2>/dev/null || true
  wait "$FPM_PID" 2>/dev/null || true
  wait "$NGX_PID" 2>/dev/null || true
  exit 0
}
trap term_handler TERM INT QUIT

while is_alive "$FPM_PID" && is_alive "$NGX_PID"; do
  sleep 2 &
  wait $! || true
done

echo "[nncms] process exited unexpectedly (fpm=$FPM_PID, nginx=$NGX_PID), stopping container..." >&2
kill -TERM "$FPM_PID" "$NGX_PID" 2>/dev/null || true
wait "$FPM_PID" 2>/dev/null || true
wait "$NGX_PID" 2>/dev/null || true
exit 1
