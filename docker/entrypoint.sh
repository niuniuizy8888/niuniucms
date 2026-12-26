#!/bin/sh
set -eu
APP="${NN_APP_ROOT:-/var/www/nncms}"
cd "$APP"

for d in data runtime runtime/cache runtime/log runtime/tmp upload; do
  mkdir -p "$d"
done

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

# 仅主应用容器负责修正数据卷权限、初始化 data/.htaccess 及同步内置模板，避免与 worker 并发启动竞态；
# 写 data/.htaccess 之前跳过软链并降权为 www-data 执行，杜绝悬空符号链接被 root 跟随写任意文件。
if [ "${NN_ROLE:-app}" != worker ]; then
  chown -hRP www-data:www-data data runtime upload plugins template
  if [ ! -e data/.htaccess ] && [ ! -L data/.htaccess ] && [ ! -L data ]; then
    su -s /bin/sh www-data -c 'cat <<'\''EOF'\'' > data/.htaccess
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
EOF'
  fi
fi

# template 是命名卷：只在卷首次创建时从镜像复制内容，之后换新镜像也看不到新模板。
# 镜像里的默认模板变了就同步进卷一次（只覆盖 template/default 的同名文件，其他主题目录不动；
# 不保留文件时间，让已编译的模板重新生成）。站内在线升级后重启同一镜像不会触发。
# 同步前先检查软链并降权为 www-data 执行，杜绝卷内被预置符号链接诱使 root 覆盖容器敏感文件。
BUILTIN_TPL=/opt/nncms-builtin/template
if [ "${NN_ROLE:-app}" != worker ] && [ -f "$BUILTIN_TPL/default.sum" ] && [ -d "$BUILTIN_TPL/default" ]; then
  if [ -L template ] || [ -L template/default ] || [ -L template/.builtin_default.sum ] || [ -n "$(find template/default -type l 2>/dev/null || true)" ]; then
    echo "[nncms] warning: symlink detected under template/default, skipping built-in default template sync" >&2
  elif [ "$(cat template/.builtin_default.sum 2>/dev/null || true)" != "$(cat "$BUILTIN_TPL/default.sum")" ]; then
    echo "[nncms] syncing built-in default template into the template volume ..."
    su -s /bin/sh www-data -c '
      set -eu
      BUILTIN_TPL="/opt/nncms-builtin/template"
      mkdir -p template/default
      # conf.json 里的 installed 是本站的运行状态（决定分类专用模板是否生效），同步后要保持原值
      TPL_CONF="template/default/conf.json"
      TPL_INSTALLED=0
      if [ -f "$TPL_CONF" ] && [ ! -L "$TPL_CONF" ]; then
        TPL_INSTALLED=$(php -r '\''$j = json_decode((string)@file_get_contents($argv[1]), true); echo is_array($j) && !empty($j["installed"]) ? 1 : 0;'\'' "$TPL_CONF" 2>/dev/null || echo 0)
      fi
      if cp -R "$BUILTIN_TPL/default/." template/default/; then
        if [ "$TPL_INSTALLED" = 1 ]; then
          php -r '\''$j = json_decode((string)@file_get_contents($argv[1]), true); if (!is_array($j)) exit(1); $j["installed"] = 1; exit(false === file_put_contents($argv[1], json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) ? 1 : 0);'\'' "$TPL_CONF" \
            || echo "[nncms] could not restore installed=1 in $TPL_CONF" >&2
        fi
        cp "$BUILTIN_TPL/default.sum" template/.builtin_default.sum
      else
        echo "[nncms] default template sync failed; the volume keeps its current files" >&2
      fi
    '
  fi
fi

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
