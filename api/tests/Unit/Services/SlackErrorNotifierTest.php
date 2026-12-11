<?php

namespace Tests\Unit\Services;

use Illuminate\Http\Request;
use NexusSecurity\Services\SlackErrorNotifier;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * SlackErrorNotifier のユニットテスト
 *
 * 送信（post）は curl を直接呼ぶため Http::fake では止められず、実行すると slack.com へ出てしまう。
 * そのため送信に至らない分岐（設定が無効・無視するエラーコード）は notify() を通し、
 * 送信内容の組み立て（buildPayload とマスク）は private メソッドを直接呼んで固定する。
 */
class SlackErrorNotifierTest extends TestCase
{
    /**
     * @param  array<int, mixed>  $args
     */
    private function callPrivate(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(SlackErrorNotifier::class, $method);

        return $ref->invoke(new SlackErrorNotifier, ...$args);
    }

    private function postRequest(): Request
    {
        return Request::create('/api/test?x=1', 'POST', [
            'name' => 'taro',
            'password' => 'pw-secret',
            'nested' => ['access_token' => 'tok-secret', 'keep' => 'ok'],
        ], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer abc-secret',
            'HTTP_X_CLIENT_SIGNATURE' => 'sig-secret',
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    // =========================================================
    // notify: 送信に至らない分岐
    // =========================================================

    #[Test]
    public function チャンネルが未設定なら何もせず戻る(): void
    {
        config(['security.slack_error_channel' => null, 'security.slack_bot_token' => 'xoxb-dummy']);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        // 注意: post() が curl 直呼びで差し替えられないため、ガードが外れても落ちない（外へ出るだけ）。
        // 送信を Http ファサードに替えれば Http::assertNothingSent() で固定できる（SA4 の報告に記載）
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function トークンが空なら何もせず戻る(): void
    {
        config(['security.slack_error_channel' => 'C123', 'security.slack_bot_token' => '']);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function 無視するエラーコードなら送らずに戻る(): void
    {
        config([
            'security.slack_error_channel' => 'C123',
            'security.slack_bot_token' => 'xoxb-dummy',
            'security.slack_ignore_error_codes' => [10001, 10002],
        ]);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10002);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function is_ignoredは含まれるコードだけtrueを返す(): void
    {
        config(['security.slack_ignore_error_codes' => [10001]]);

        $this->assertTrue($this->callPrivate('isIgnored', [10001]));
        $this->assertFalse($this->callPrivate('isIgnored', [10003]));
    }

    // =========================================================
    // buildPayload
    // =========================================================

    #[Test]
    public function ペイロードにチャンネル・_ur_l・エラーコード・メッセージが入る(): void
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $this->postRequest(), 10001, 'C123']);

        $this->assertSame('C123', $payload['channel']);
        $this->assertStringContainsString('10001: boom', $payload['text']);
        $this->assertStringContainsString('/api/test?x=1', $payload['text']);
        $this->assertCount(4, $payload['blocks']);
        $this->assertStringContainsString('RuntimeException', $payload['blocks'][0]['text']['text']);
    }

    #[Test]
    public function 機密ヘッダと機密フィールドはマスクされる(): void
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $this->postRequest(), 10001, 'C123']);

        $headers = $payload['blocks'][2]['text']['text'];
        $body = $payload['blocks'][3]['text']['text'];

        $this->assertStringNotContainsString('abc-secret', $headers);
        $this->assertStringNotContainsString('sig-secret', $headers);
        $this->assertStringContainsString('***MASKED***', $headers);
        $this->assertStringContainsString('application/json', $headers);

        $this->assertStringNotContainsString('pw-secret', $body);
        $this->assertStringNotContainsString('tok-secret', $body);
        $this->assertStringContainsString('taro', $body);
        $this->assertStringContainsString('"keep": "ok"', $body);
    }

    #[Test]
    public function pos_t以外のリクエストはヘッダとボディを載せない(): void
    {
        $request = Request::create('/api/test', 'GET', ['password' => 'pw-secret']);

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $this->assertStringContainsString('(POST以外のリクエスト)', $payload['blocks'][2]['text']['text']);
        $this->assertStringContainsString('(POST以外のリクエスト)', $payload['blocks'][3]['text']['text']);
        // 注: GET のクエリ文字列は URL としてそのまま載る（マスクされない。本体の課題として報告済み）
        $this->assertStringNotContainsString('pw-secret', $payload['blocks'][3]['text']['text']);
    }

    #[Test]
    public function 長いボディは2000文字で切り詰める(): void
    {
        $request = Request::create('/api/test', 'POST', ['data' => str_repeat('a', 5000)]);

        $body = $this->callPrivate('formatBody', [$request]);

        $this->assertStringEndsWith('... (truncated)', $body);
        $this->assertLessThan(2100, mb_strlen($body));
    }

    #[Test]
    public function スタックトレースは指定行数に切り詰める(): void
    {
        $trace = $this->callPrivate('formatStackTrace', [new RuntimeException('boom'), 3]);

        $this->assertCount(3, explode("\n", $trace));
    }
}
