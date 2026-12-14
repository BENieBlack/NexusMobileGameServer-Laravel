# 本番用の api イメージ

本番（ECS・Cloud Run・SAE など）で動かす、api の Docker イメージ。nginx と php-fpm を 1 つにまとめ、コードを焼き込む。開発の `docker/api-php`（php-fpm のみ・コードはボリュームで渡す）とは別物で、開発の `docker-compose.yml` は変えていない。

## ビルド

リポジトリのルートで実行する（ビルドコンテキストがルート）。

```bash
make api-image TAG=<タグ>     # nexus-api:<タグ> ができる。TAG を省くと local
```

`.dockerignore` は、必要なもの（`api/` と `packages/`）だけを許可している。`.env`、`api/storage`（開発の DB・ログ・キャッシュ）、テスト、ドキュメント、tool は入らない。`storage` の下のディレクトリは Dockerfile が作る。

## 役割

1 つのイメージを、起動コマンドで 3 つの役割に使い分ける（`entrypoint.sh`）。3 つは同じタグで動かす。

| 役割 | 起動コマンド | ポート |
| --- | --- | --- |
| API | 既定（引数なし、または `web`） | 8000 |
| Reverb | `php artisan reverb:start --host=0.0.0.0 --port=8080` | 8080 |
| キューのワーカー | `php artisan queue:work --tries=3 --backoff=5` | なし |

- API は nginx と php-fpm を並べて動かす。デプロイやスケールインの停止（SIGTERM）では、処理中のリクエストを終えてから終了コード 0 で止まる。どちらかが勝手に終了したときは、コンテナごと終了コード 1 で終了する（オーケストレーターが作り直す）。
- php-fpm は 127.0.0.1:9000 だけで待ち受ける（FastCGI は認証が無いため）。`tini` が PID 1 になる（`command` を上書きする実行基盤では、`php artisan ...` が直接 PID 1 になる）。
- 非 root（`www-data`）で動く。80 番は使えないので 8000 番で待ち受ける。
- ヘルスチェックは `GET /up`（200）。

## 環境変数

`.env` は入れない。DB・Redis・`APP_KEY`・`CLIENT_SECRET`・`REVERB_*` などは、実行時に環境変数で渡す（`.env.example` の項目）。足りないとアプリの起動時に失敗する。

## 運用の目安（要チューニング）

- **php-fpm の同時処理数**: 環境変数 `PHP_FPM_MAX_CHILDREN`（既定 10）。タスクのメモリ ÷ 1 プロセスのメモリ（目安 50〜100MB）で決める。nginx のワーカーは 2 に固定している。
- **1 リクエストの上限**: 環境変数 `PHP_FPM_REQUEST_TERMINATE_TIMEOUT`（既定 30s。php-fpm の `request_terminate_timeout`）。DB・Redis が応答しなくなっても、worker が無限に塞がらないようにする。超えたリクエストは 502 になる。DB・Redis 側の待ちの上限は、アプリの設定（`DB_CONNECT_TIMEOUT`・`REDIS_TIMEOUT`・`REDIS_READ_TIMEOUT`）
- **停止の猶予**: 停止（SIGTERM）で、API は処理中のリクエストを終えてから止まる。猶予（ECS の `stopTimeout`・Cloud Run の終了猶予）より長い処理は SIGKILL で切られる。ロードバランサーの切り離しが済む前に止まらないよう、deregistration delay より猶予を長く取る。
- **キューのワーカー**: `queue:work` は SIGTERM で実行中のジョブを終えてから止まる。ジョブの最長時間より猶予を長くし、メモリの膨張を防ぐため `--max-time=3600 --memory=256` などを起動コマンドに足すことを検討する（値は運用で決める。現状のインフラの定義は `--tries=3 --backoff=5` のみ）。
- **Reverb**: 1 プロセスで扱える同時接続は約 1,000 で頭打ちになる（PHP の `stream_select`）。それ以上は台数を増やし、Redis でスケールさせる設定が要る（未検討）。
- **PHP の設定**: `docker/api-prod/php.ini`（`expose_php` と `display_errors` を切り、`memory_limit` は 256M）。nginx の `client_max_body_size`（既定 1MB）と `fastcgi_read_timeout`（既定 60 秒）は、APIの要件に合わせて必要なら変える。

## 注意

- 例外のトレースに引数を出さない設定（`zz-production.ini`）が入っている。
- ログは標準出力・標準エラーに出る。Laravel のログは `LOG_CHANNEL=stderr` を渡す。nginx は `/dev/stdout` に書く。Docker では非 root で出力できることを確認した（他のコンテナランタイムは未確認）。
- `config:cache` と `route:cache` は焼き込んでいない（環境変数が実行時に決まるため）。パッケージの一覧は初回の実行で作られる。
- ロードバランサーの背後で、クライアントの IP を `X-Forwarded-For` から取る場合は、信頼するプロキシの設定（`TrustProxies`）が別途いる。
- インフラ側の定義は Nexus の NexusInfra リポジトリにある。
