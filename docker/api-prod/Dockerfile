# 本番（ECS / Cloud Run / SAE など）で動かす api のイメージ。nginx + php-fpm を 1 つにまとめる。
# ビルド: リポジトリのルートで `make api-image`（docker build -f docker/api-prod/Dockerfile .）
#
# 役割は起動コマンドで切り替える（entrypoint.sh）。
#   既定（web）                                    nginx + php-fpm を 8000 番で待ち受ける（API）
#   php artisan reverb:start --host=0.0.0.0 --port=8080   Reverb（WebSocket）
#   php artisan queue:work --tries=3 --backoff=5          キューのワーカー
# 1 つのイメージで 3 役を動かすため、イメージのタグは 3 つで揃える。
FROM php:8.5-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        nginx \
        tini \
        unzip \
    && docker-php-ext-install zip pdo pdo_mysql pcntl \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled /etc/nginx/conf.d/default.conf

COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

# 例外のトレースに関数の引数を出さない（開発の Dockerfile は APP_ENV=production のビルドだけに入れる設定。
# このイメージは本番専用なので常に入れる）
COPY docker/api-php/zz-production.ini /usr/local/etc/php/conf.d/zz-production.ini
COPY docker/api-prod/php.ini /usr/local/etc/php/conf.d/zz-nexus.ini

COPY docker/api-prod/nginx.conf /etc/nginx/nginx.conf
COPY docker/api-prod/php-fpm.conf /usr/local/etc/php-fpm.d/zz-nexus.conf
COPY docker/api-prod/entrypoint.sh /usr/local/bin/entrypoint.sh

# api の composer.json は ../packages/* を path リポジトリで参照するため、同じ相対位置に置く
COPY packages /var/www/packages
COPY api /var/www/html

WORKDIR /var/www/html

# --no-scripts: ビルド時は環境変数が無く、アプリを起動する処理（package:discover）は失敗する。
# bootstrap/cache は開発のものを持ち込まない（.dockerignore）。パッケージの一覧は、起動後の最初の実行で Laravel が作る
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts \
    && composer clear-cache \
    && rm -f /usr/bin/composer \
    && chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

# 非 root で動かす。80 番は使えないので 8000 番で待ち受ける（インフラ側のポートも 8000）
USER www-data

EXPOSE 8000

# 公式の php-fpm イメージは STOPSIGNAL SIGQUIT。デプロイ・スケールインの停止は SIGTERM に揃える
STOPSIGNAL SIGTERM

# tini が PID 1 になり、シグナルの中継と子プロセスの回収を行う
ENTRYPOINT ["tini", "--", "entrypoint.sh"]
CMD ["web"]
