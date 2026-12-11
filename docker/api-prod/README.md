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

## 注意

- 例外のトレースに引数を出さない設定（`zz-production.ini`）が入っている。
- ログは標準出力・標準エラーに出る。Laravel のログは `LOG_CHANNEL=stderr` を渡す。nginx は `/dev/stdout` に書く。Docker では非 root で出力できることを確認した（他のコンテナランタイムは未確認）。
- `config:cache` と `route:cache` は焼き込んでいない（環境変数が実行時に決まるため）。パッケージの一覧は初回の実行で作られる。
- ロードバランサーの背後で、クライアントの IP を `X-Forwarded-For` から取る場合は、信頼するプロキシの設定（`TrustProxies`）が別途いる。
- インフラ側の定義は Nexus の NexusInfra リポジトリにある。
