#!/bin/bash
# 役割の切り替え。引数が web（または無し）なら API（nginx + php-fpm）を起動し、
# それ以外はそのコマンドをそのまま実行する（reverb:start・queue:work など）。
set -eu

if [ "${1:-web}" != "web" ]; then
    exec "$@"
fi

# nginx と php-fpm を並べて動かす。どちらかが終了したら、もう片方も止めてコンテナごと終了する
# （オーケストレーター = ECS などに作り直させる）。SIGTERM（デプロイ・スケールイン）は両方へ渡す
php-fpm --nodaemonize &
fpm_pid=$!
nginx -g 'daemon off;' &
nginx_pid=$!

trap 'kill -TERM "$fpm_pid" "$nginx_pid" 2>/dev/null || true' TERM INT

wait -n "$fpm_pid" "$nginx_pid" || true
kill -TERM "$fpm_pid" "$nginx_pid" 2>/dev/null || true
wait || true
exit 1
