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

    // アセットの成果物を配るホストの基準 URL（環境ごと。master とは別の設定。別バケット・別 CDN になりうる）。
    // 形・検査・未設定のときの扱いは base_url と同じ（version 応答の asset.base_url。asset が出ないときは出さない）。
    // 予約の項目で、クライアントは今は使わない（ADR 0008 の追記）。
    'asset_base_url' => env('ASSET_PUBLIC_BASE_URL'),

];
