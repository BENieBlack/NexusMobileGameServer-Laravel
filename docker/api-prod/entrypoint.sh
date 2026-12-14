#!/bin/bash
# 役割の切り替え。引数が web（または無し）なら API（nginx + php-fpm）を起動し、
# それ以外はそのコマンドをそのまま実行する（reverb:start・queue:work など）。
set -eu

if [ "${1:-web}" != "web" ]; then
    exec "$@"
fi

# php-fpm の同時処理数（タスクのメモリ ÷ 1 プロセスのメモリ 〔目安 50〜100MB〕 から決める）
export PHP_FPM_MAX_CHILDREN="${PHP_FPM_MAX_CHILDREN:-10}"

# 1 リクエストの上限（php-fpm の request_terminate_timeout）。DB・Redis が応答しなくなっても worker が塞がり続けないようにする
export PHP_FPM_REQUEST_TERMINATE_TIMEOUT="${PHP_FPM_REQUEST_TERMINATE_TIMEOUT:-30s}"

# nginx と php-fpm を並べて動かす。
# - SIGTERM / SIGINT / SIGQUIT（デプロイ・スケールイン）: 処理中のリクエストを終えてから止める（SIGQUIT）。終了コードは 0
# - どちらかが勝手に終了した: もう片方も止め、終了コード 1 でコンテナごと終了する（オーケストレーターに作り直させる）
php-fpm --nodaemonize &
fpm_pid=$!
nginx -g 'daemon off;' &
nginx_pid=$!

stopping=0
trap 'stopping=1; kill -QUIT "$fpm_pid" "$nginx_pid" 2>/dev/null || true' TERM INT QUIT

wait -n "$fpm_pid" "$nginx_pid" || true
if [ "$stopping" -eq 0 ]; then
    kill -TERM "$fpm_pid" "$nginx_pid" 2>/dev/null || true
fi
wait "$fpm_pid" "$nginx_pid" 2>/dev/null || true

[ "$stopping" -eq 1 ] && exit 0
exit 1
