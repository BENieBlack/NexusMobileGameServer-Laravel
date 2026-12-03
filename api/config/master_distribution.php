<?php

/**
 * マスター配信の、クライアントに返す配信側の設定
 *
 * 設計: docs/design/master-distribution/api.md（version 応答の master.base_url）。
 * Nexus の ADR 0008（マスターデータの配信ホストはサーバーが基準 URL として返す）
 */
return [

    // CDN など、マスターの成果物を配るホストの基準 URL（環境ごと）。
    // 形: スキーム + ホスト + 任意のポート。末尾スラッシュ・パス・クエリなし（例: https://cdn.example.com）。
    // 未設定（空）なら version 応答の master.base_url を返さない（クライアントは自身の設定値で解決する）。
    // 不正な値（形が違う・production / staging / review で https 以外）も返さず、警告ログを出す。
    'base_url' => env('MASTER_PUBLIC_BASE_URL'),

];
