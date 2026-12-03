# シナリオ JSON の書き方

```json
{
  "name": "basic",
  "description": "任意の説明",
  "apis": [
    {
      "name": "player/me",
      "method": "POST",
      "path": "/api/player/me",
      "query": {},
      "body": {},
      "auth": true,
      "idempotent": true,
      "before": []
    }
  ]
}
```

| キー | 必須 | 内容 |
|---|---|---|
| `name` | ○ | 結果・画像に出る名前。シナリオ内で重複させない。画像のファイル名は英数字だけの slug にする |
| `method` | ○ | GET / POST / PUT / PATCH / DELETE |
| `path` | ○ | `/` で始まる。このサーバーは `/api` 付き（`/api/player/me`） |
| `query` | | オブジェクト。GET の検索条件 |
| `body` | | オブジェクト。GET には付けない |
| `auth` | | true なら Bearer トークンを付ける（既定 false）。ログイン後の API は true |
| `idempotent` | | true なら `X-Unique-Request-Identifier` に毎回新しい UUID を付ける（既定 false）。ログイン後の POST は true にする |
| `before` | | 事前に **1 回だけ**呼ぶ呼び出しの配列（`method` `path` `query` `body` `auth` `idempotent`）。計測にも統計にも入れない |

- 検証に失敗するとメッセージを出して終了する（未知のキー・method の誤り・GET に body など）。
- 認証は harness がやる。新規プレイヤーを 1 人 sign_up し、そのトークンを `auth: true` の呼び出しに付ける。`X-Platform: Apple` は全呼び出しに付く。sign_up のレスポンスにトークンが入っているので auth/login は計測対象にしたいときだけ書く。

## 既定の対象

読み取り系・繰り返してもデータが壊れない API（`scenarios/basic.json`）。1 つの API を 50＋3 回呼んでも結果が変わらないものを選ぶ。

## 状態が変わる API（レベルアップ・購入など）

繰り返すとデータが変わる／2 回目以降は業務エラーになる API は、そのままだと「エラー」だらけになる。`before` で前提を作り、**エラーにならない範囲で**測る。

- 前提（所持金・アイテム・ユニットなど）を `before` に書く。`before` は API ごとに 1 回だけなので、50 回の繰り返しに足りる前提にするか、`--count` を前提が持つ回数まで下げる。
- 前提が足りず 2 回目から業務エラー（HTTP 299＋`error_code`）になる API は、エラー数が増える。⚠ が付いたら回数か前提を見直す。
- 計測は開発用 DB に**そのまま書き込む**。プレイヤー・所持品・ログがその環境に残る。必要なら `make migrate-fresh && make seed` で戻す（ユーザーに確認してから）。
- 例（アイテムを使う API。`mst_item_id` などは実在するマスターに合わせる）:

```json
{
  "name": "item/use",
  "method": "POST",
  "path": "/api/item/use",
  "body": {"mst_item_id": "<開発シードにある ID>", "amount": 1},
  "auth": true,
  "idempotent": true,
  "before": [
    {"method": "POST", "path": "/api/mailbox/receive", "body": {}, "auth": true, "idempotent": true}
  ]
}
```

リクエストの形は `api/app/Http/Requests/` の Request クラスで確かめる（例は雛形。そのまま動くとは限らない）。
