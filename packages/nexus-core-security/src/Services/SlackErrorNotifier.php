<?php

namespace NexusSecurity\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * SlackErrorNotifier
 *
 * APIエラー発生時にSlackへ通知するサービス。
 * nexus-core-securityパッケージが提供する。
 *
 * 通知内容:
 * - URL
 * - errorCode
 * - message
 * - スタックトレース（上位10行）
 * - POSTのHTTPヘッダ
 * - POSTのBody
 *
 * 設定:
 * - SLACK_ERROR_POST_CHANNEL: 通知先チャンネルID（api/.env）
 * - SLACK_BOT_TOKEN: SlackのBotトークン（グローバル設定）
 * - security.slack_ignore_error_codes: 通知しないエラーコードの配列（config/security.php）
 */
class SlackErrorNotifier
{
    private const SLACK_POST_URL = 'https://slack.com/api/chat.postMessage';

    /**
     * ボディ・URL のクエリでマスクするフィールド名の部分文字列（小文字）。完全一致ではなく含むかで判定する
     * （id_token・new_password・x_nonce などの派生名も漏らさないため）
     */
    private const SENSITIVE_FIELDS = ['password', 'token', 'secret', 'nonce', 'transfer_code'];

    /**
     * エラー通知を送信する
     *
     * @param  Throwable  $e  発生した例外
     * @param  Request  $request  HTTPリクエスト
     * @param  int  $errorCode  エラーコード
     */
    public function notify(Throwable $e, Request $request, int $errorCode): void
    {
        $channel = config('security.slack_error_channel');
        $token = config('security.slack_bot_token');

        if (empty($channel) || empty($token)) {
            return;
        }

        // ignore設定に含まれるエラーコードは通知しない
        if ($this->isIgnored($errorCode)) {
            return;
        }

        $payload = $this->buildPayload($e, $request, $errorCode, $channel);

        $this->post($token, $payload);
    }

    /**
     * 指定エラーコードが通知対象外か判定する
     *
     * config('security.slack_ignore_error_codes') に含まれる場合は通知しない。
     * AppServiceProviderなどで上書き可能:
     *
     *   config(['security.slack_ignore_error_codes' => [10001, 10002, 10003]]);
     *
     * @param  int  $errorCode
     * @return bool
     */
    private function isIgnored(int $errorCode): bool
    {
        $ignoreCodes = config('security.slack_ignore_error_codes', []);

        return in_array($errorCode, $ignoreCodes, true);
    }

    /**
     * Slack API に投稿する
     *
     * @param  string  $token  Slack Bot Token
     * @param  array<string, mixed>  $payload  リクエストボディ
     */
    private function post(string $token, array $payload): void
    {
        // 通知の失敗で本来のエラー応答を壊さないよう、例外は出さずログに残す（トークン・本文は残さない）
        try {
            $response = Http::withToken($token)
                ->timeout(5)
                ->asJson()
                ->post(self::SLACK_POST_URL, $payload);

            if (! $response->successful() || $response->json('ok') !== true) {
                Log::warning('Slack へのエラー通知に失敗しました', [
                    'status' => $response->status(),
                    'slack_error' => $response->json('error'),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Slack へのエラー通知で例外が出ました', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Slack メッセージのペイロードを構築する
     *
     * @param  Throwable  $e
     * @param  Request  $request
     * @param  int  $errorCode
     * @param  string  $channel
     * @return array<string, mixed>
     */
    private function buildPayload(Throwable $e, Request $request, int $errorCode, string $channel): array
    {
        $url = $this->maskedUrl($request);
        $message = $e->getMessage();
        $traceLines = $this->formatStackTrace($e, 10);
        $headers = $this->formatHeaders($request);
        $body = $this->formatBody($request);
        $exceptionClass = get_class($e);
        $env = config('app.env', 'unknown');

        $text = implode("\n", [
            ":rotating_light: *APIエラー発生* [{$env}]",
            "*URL:* `{$url}`",
            "*ErrorCode:* `{$errorCode}`",
            "*Exception:* `{$exceptionClass}`",
            "*Message:* {$message}",
        ]);

        $blocks = [
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $text,
                ],
            ],
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "*スタックトレース（上位10行）:*\n```{$traceLines}```",
                ],
            ],
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "*POSTヘッダ:*\n```{$headers}```",
                ],
            ],
            [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => "*POSTボディ:*\n```{$body}```",
                ],
            ],
        ];

        return [
            'channel' => $channel,
            'text' => "[APIエラー] {$url} - {$errorCode}: {$message}",
            'blocks' => $blocks,
        ];
    }

    /**
     * スタックトレースを上位N行に整形する
     *
     * @param  Throwable  $e
     * @param  int  $limit
     * @return string
     */
    private function formatStackTrace(Throwable $e, int $limit): string
    {
        $lines = explode("\n", $e->getTraceAsString());
        $lines = array_slice($lines, 0, $limit);

        return implode("\n", $lines);
    }

    /**
     * リクエストヘッダを整形する（機密ヘッダはマスク）
     *
     * @param  Request  $request
     * @return string
     */
    private function formatHeaders(Request $request): string
    {
        // POSTリクエスト以外はヘッダなし表記
        if ($request->method() !== 'POST') {
            return '(POST以外のリクエスト)';
        }

        // 完全一致で足りないもの（例: X-Client-Nonce は nonce を含む）は、ボディと同じ部分一致で判定する
        $sensitiveKeys = ['authorization', 'x-api-key', 'cookie', 'x-client-signature'];
        $lines = [];

        foreach ($request->headers->all() as $key => $values) {
            $lowerKey = strtolower($key);
            $sensitive = in_array($lowerKey, $sensitiveKeys, true) || $this->isSensitiveField($lowerKey);
            $value = $sensitive
                ? '***MASKED***'
                : implode(', ', $values);

            $lines[] = "{$key}: {$value}";
        }

        return implode("\n", $lines);
    }

    /**
     * リクエストボディを整形する（機密フィールドはマスク）
     *
     * @param  Request  $request
     * @return string
     */
    private function formatBody(Request $request): string
    {
        // POSTリクエスト以外はボディなし表記
        if ($request->method() !== 'POST') {
            return '(POST以外のリクエスト)';
        }

        $body = $this->maskSensitive($request->all());

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        // Slackのブロック文字数制限（3000文字）を考慮して切り詰める
        if (strlen($json) > 2000) {
            $json = mb_substr($json, 0, 2000)."\n... (truncated)";
        }

        return $json;
    }

    /**
     * クエリ文字列の機密フィールドをマスクした URL を返す
     */
    private function maskedUrl(Request $request): string
    {
        $query = $request->query();

        if ($query === []) {
            return $request->url();
        }

        return $request->url().'?'.http_build_query($this->maskSensitive($query));
    }

    /**
     * 機密フィールド名の値を再帰的にマスクする
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function maskSensitive(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($this->isSensitiveField((string) $key)) {
                // 値が配列（password[]=x など）でも、中身ごとマスクする
                $data[$key] = '***MASKED***';
            } elseif (is_array($value)) {
                $data[$key] = $this->maskSensitive($value);
            }
        }

        return $data;
    }

    /**
     * キー名が機密フィールドを含むか（大文字小文字は区別しない）
     */
    private function isSensitiveField(string $key): bool
    {
        $lower = strtolower($key);

        foreach (self::SENSITIVE_FIELDS as $field) {
            if (str_contains($lower, $field)) {
                return true;
            }
        }

        return false;
    }
}
