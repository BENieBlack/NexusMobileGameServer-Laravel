<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // HTTP で配る用途が無く、認証なしの storage.local ルートを作らないため false
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', ''), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // マスター配信の成果物（db.md 6.5.3）。書き込む（build の環境）。
        // 既定は local（tool-web が /masterdata で配る）。本番側は MASTER_ARTIFACT_DRIVER=s3 で S3（+ CloudFront）に切り替える（R24）。
        // s3 の資格情報などは api の DynamoDB 用 AWS_* と混ざらないよう、MASTER_ARTIFACT_S3_* の専用名だけを読む。
        // CacheControl: ディレクトリ名に hash が入り内容が変わらないので、manifest.json も含めて長期キャッシュにする。
        // s3 のキーは `masterdata/{deploy_key}_{hash16}/{file}`（root = masterdata）。CloudFront のオリジンをバケットのルートにするだけで、
        // 相対パスの public_url（/masterdata/...）がそのままキーに対応する。import の pull 元（master_artifact_upstream）にも必ず同じ root を付ける
        // （片方だけだと import がキーを取り違える。ADR 0008）。
        // CDN ドメインでの public_url の解決は決定済み: public_url は相対パスのまま、ドメインは api の version 応答の master.base_url
        // （api の MASTER_PUBLIC_BASE_URL）で返す（api.md 15.2）。IAM は決定済み（api.md 15.2）。KEY/SECRET を空にすると IAM ロール（SDK の既定の資格情報の探し方）を使う。
        // ACL 無効（BucketOwnerEnforced）のバケットで運用するので、書き込み側は ACL を送らない独自の driver（s3_without_acl。
        // App\Support\S3WithoutAclDisk）にする。標準の s3 は書き込みのたびに ACL=private を付けてしまう。visibility は指定しない
        // （指定しても ACL は送らない）。上流は読み取りだけで ACL を送らないので標準の s3 のまま
        'master_artifact' => env('MASTER_ARTIFACT_DRIVER', 'local') === 's3'
            ? [
                'driver' => 's3_without_acl',
                'key' => env('MASTER_ARTIFACT_S3_KEY'),
                'secret' => env('MASTER_ARTIFACT_S3_SECRET'),
                'region' => env('MASTER_ARTIFACT_S3_REGION'),
                'bucket' => env('MASTER_ARTIFACT_S3_BUCKET'),
                'endpoint' => env('MASTER_ARTIFACT_S3_ENDPOINT') ?: null,
                'root' => 'masterdata',
                'use_path_style_endpoint' => (bool) env('MASTER_ARTIFACT_S3_USE_PATH_STYLE_ENDPOINT', false),
                'options' => ['CacheControl' => 'public, max-age=31536000, immutable'],
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => public_path('masterdata'),
                'throw' => false,
                'report' => false,
            ],

        // import の pull 元（読み取りだけ。import の環境だけ設定する。db.md 6.5.3）。
        // MASTER_ARTIFACT_UPSTREAM_DRIVER=s3 のとき MASTER_ARTIFACT_UPSTREAM_S3_*（読み取り専用の資格情報。書き込まないので CacheControl は不要）
        'master_artifact_upstream' => env('MASTER_ARTIFACT_UPSTREAM_DRIVER', 'local') === 's3'
            ? [
                'driver' => 's3',
                'key' => env('MASTER_ARTIFACT_UPSTREAM_S3_KEY'),
                'secret' => env('MASTER_ARTIFACT_UPSTREAM_S3_SECRET'),
                'region' => env('MASTER_ARTIFACT_UPSTREAM_S3_REGION'),
                'bucket' => env('MASTER_ARTIFACT_UPSTREAM_S3_BUCKET'),
                'endpoint' => env('MASTER_ARTIFACT_UPSTREAM_S3_ENDPOINT') ?: null,
                'root' => 'masterdata',
                'use_path_style_endpoint' => (bool) env('MASTER_ARTIFACT_UPSTREAM_S3_USE_PATH_STYLE_ENDPOINT', false),
                'throw' => false,
                'report' => false,
            ]
            : [
                'driver' => 'local',
                'root' => env('MASTER_ARTIFACT_UPSTREAM_ROOT', storage_path('app/master_artifact_upstream')),
                'throw' => false,
                'report' => false,
            ],

        // アセット（設計は別の機能。disk の名前だけ予約する。db.md 6.5.3）
        'asset_artifact' => [
            'driver' => 'local',
            'root' => public_path('asset'),
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
