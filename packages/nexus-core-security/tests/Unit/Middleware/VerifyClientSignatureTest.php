<?php

namespace NexusSecurity\Tests\Unit\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use NexusSecurity\Middleware\VerifyClientSignature;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class VerifyClientSignatureTest extends TestCase
{
    /** サンプル値の断片を含まず、32 文字以上の鍵 */
    private const SECRET = 'k3y-for-tests-0123456789abcdef0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.env' => 'testing',
            'security.client_signature.secret' => self::SECRET,
            'security.client_signature.timestamp_tolerance' => 300,
            'security.client_signature.nonce_cache_ttl' => 600,
            'security.client_signature.skip_in_local' => false,
        ]);

        Cache::flush();
    }

    #[Test]
    public function accepts_valid_signature_and_marks_nonce_used(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-valid-0001';
        $body = '{"a":1}';

        [$response, $called] = $this->handleRequest($this->request($body, $timestamp, $nonce, $this->sign($timestamp, $nonce, $body)));

        $this->assertTrue($called);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(Cache::has("client_nonce:{$nonce}"));
    }

    #[Test]
    public function rejects_missing_headers(): void
    {
        $timestamp = (string) time();

        [$response, $called] = $this->handleRequest($this->request('{}', $timestamp, null, 'sig'));

        $this->assertFalse($called);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('INVALID_CLIENT_REQUEST', $this->errorOf($response));
    }

    #[Test]
    public function rejects_expired_timestamp(): void
    {
        $timestamp = (string) (time() - 301);
        $nonce = 'nonce-old-0001';
        $body = '{}';

        [$response, $called] = $this->handleRequest($this->request($body, $timestamp, $nonce, $this->sign($timestamp, $nonce, $body)));

        $this->assertFalse($called);
        $this->assertSame('REQUEST_EXPIRED', $this->errorOf($response));
    }

    #[Test]
    public function rejects_future_timestamp(): void
    {
        // 許容値（300 秒）から十分離す。検査の時刻が数秒進んでも境界に掛からないように
        $timestamp = (string) (time() + 600);
        $nonce = 'nonce-future-0001';
        $body = '{}';

        [$response, $called] = $this->handleRequest($this->request($body, $timestamp, $nonce, $this->sign($timestamp, $nonce, $body)));

        $this->assertFalse($called);
        $this->assertSame('REQUEST_EXPIRED', $this->errorOf($response));
    }

    #[Test]
    public function rejects_wrong_signature(): void
    {
        $timestamp = (string) time();

        [$response, $called] = $this->handleRequest($this->request('{}', $timestamp, 'nonce-bad-sig-0001', str_repeat('0', 64)));

        $this->assertFalse($called);
        $this->assertSame('INVALID_SIGNATURE', $this->errorOf($response));
    }

    #[Test]
    public function rejects_tampered_body(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-tamper-0001';
        $signature = $this->sign($timestamp, $nonce, '{"amount":1}');

        [$response, $called] = $this->handleRequest($this->request('{"amount":999}', $timestamp, $nonce, $signature));

        $this->assertFalse($called);
        $this->assertSame('INVALID_SIGNATURE', $this->errorOf($response));
    }

    #[Test]
    public function rejects_reused_nonce(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-reuse-0001';
        $body = '{}';
        $signature = $this->sign($timestamp, $nonce, $body);

        [, $firstCalled] = $this->handleRequest($this->request($body, $timestamp, $nonce, $signature));
        [$response, $secondCalled] = $this->handleRequest($this->request($body, $timestamp, $nonce, $signature));

        $this->assertTrue($firstCalled);
        $this->assertFalse($secondCalled);
        $this->assertSame('DUPLICATE_REQUEST', $this->errorOf($response));
    }

    #[Test]
    public function throws_when_secret_is_missing(): void
    {
        config(['security.client_signature.secret' => '']);

        $timestamp = (string) time();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CLIENT_SECRET is not configured');

        $this->handleRequest($this->request('{}', $timestamp, 'nonce-nosecret-01', 'sig'));
    }

    #[Test]
    public function throws_when_secret_is_sample_value_outside_local(): void
    {
        config(['security.client_signature.secret' => 'your-secret-key-change-in-production-0000000000']);

        $timestamp = (string) time();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('still set to a sample value');

        $this->handleRequest($this->request('{}', $timestamp, 'nonce-sample-0001', 'sig'));
    }

    #[Test]
    public function throws_when_secret_is_shorter_than_32_chars(): void
    {
        config(['security.client_signature.secret' => 'short-key-0123']);

        $timestamp = (string) time();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('still set to a sample value');

        $this->handleRequest($this->request('{}', $timestamp, 'nonce-short-0001', 'sig'));
    }

    #[Test]
    public function accepts_sample_secret_in_local_env(): void
    {
        config([
            'app.env' => 'local',
            'security.client_signature.secret' => 'your-secret-key-change-in-production',
        ]);

        $secret = 'your-secret-key-change-in-production';
        $timestamp = (string) time();
        $nonce = 'nonce-local-0001';
        $body = '{}';
        $signature = hash_hmac('sha256', "{$timestamp}:{$nonce}:{$body}", $secret);

        [$response, $called] = $this->handleRequest($this->request($body, $timestamp, $nonce, $signature));

        $this->assertTrue($called);
        $this->assertSame(200, $response->getStatusCode());
    }

    private function sign(string $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', "{$timestamp}:{$nonce}:{$body}", self::SECRET);
    }

    private function request(string $body, ?string $timestamp, ?string $nonce, ?string $signature): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($timestamp !== null) {
            $server['HTTP_X_CLIENT_TIMESTAMP'] = $timestamp;
        }
        if ($nonce !== null) {
            $server['HTTP_X_CLIENT_NONCE'] = $nonce;
        }
        if ($signature !== null) {
            $server['HTTP_X_CLIENT_SIGNATURE'] = $signature;
        }

        return Request::create('/api/test', 'POST', [], [], [], $server, $body);
    }

    /**
     * ミドルウェアを 1 回通し、応答と「次へ進んだか」を返す
     *
     * @return array{0: Response, 1: bool}
     */
    private function handleRequest(Request $request): array
    {
        $called = false;

        $response = (new VerifyClientSignature)->handle($request, function () use (&$called): Response {
            $called = true;

            return response('ok', 200);
        });

        return [$response, $called];
    }

    private function errorOf(Response $response): ?string
    {
        return json_decode((string) $response->getContent(), true)['error'] ?? null;
    }
}
