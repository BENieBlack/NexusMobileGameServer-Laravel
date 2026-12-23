<?php

namespace NexusAuth\Tests\Unit\Services;

use Firebase\JWT\JWT;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use Nexus\Core\Contracts\DeviceModelInterface;
use Nexus\Core\Contracts\PlayerModelInterface;
use Nexus\Core\Utilities\ClockUtility;
use NexusAuth\Contracts\TokenModelInterface;
use NexusAuth\Contracts\TokenRepositoryInterface;
use NexusAuth\Services\TokenService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * TokenService のユニットテスト
 *
 * アクセストークン（JWT）の発行と検証、リフレッシュトークンの保存・照合・更新・失効を固定する。
 * 発行時刻（iat・nbf・exp）と検証の時刻は、どちらも ClockUtility の時刻を基準にする（テストで固定できる）。
 * JWT の検証（期限・nbf）は、TokenService が JWT::$timestamp に ClockUtility の時刻を入れて行う。
 */
class TokenServiceTest extends TestCase
{
    private const APP_KEY = 'test-app-key-0123456789abcdef0123456789';

    private const OTHER_KEY = 'another-app-key-0123456789abcdef0123456';

    private const FIXED_NOW = '2026-10-15 12:00:00';

    /** @var TokenRepositoryInterface&MockInterface */
    private TokenRepositoryInterface $tokenRepository;

    private PlayerModelInterface $player;

    private DeviceModelInterface $device;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://game.example.test',
            'app.name' => 'NexusTest',
            'jwt.key_id' => null,
        ]);

        ClockUtility::setNow(self::FIXED_NOW);

        $this->tokenRepository = Mockery::mock(TokenRepositoryInterface::class);

        $this->player = Mockery::mock(PlayerModelInterface::class);
        $this->player->shouldReceive('getId')->andReturn(100);
        $this->player->shouldReceive('getUuid')->andReturn('uuid-100');

        $this->device = Mockery::mock(DeviceModelInterface::class);
        $this->device->shouldReceive('getId')->andReturn(200);
    }

    protected function tearDown(): void
    {
        ClockUtility::reset();
        Mockery::close();

        parent::tearDown();
    }

    #[Test]
    public function rejects_an_app_key_shorter_than_32_chars(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 32 characters');

        new TokenService($this->tokenRepository, 'too-short-key');
    }

    #[Test]
    public function issues_access_token_with_the_expected_claims(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY, accessTokenExpiration: 3600);

        $claims = $this->payloadOf($service->generateAccessToken($this->player, $this->device));

        $this->assertSame(ClockUtility::now()->getTimestamp(), $claims['iat']);
        $this->assertSame($claims['iat'], $claims['nbf']);
        $this->assertSame($claims['iat'] + 3600, $claims['exp']);
        $this->assertSame('100', $claims['sub']);
        $this->assertSame(100, $claims['player_id']);
        $this->assertSame('uuid-100', $claims['uuid']);
        $this->assertSame(200, $claims['device_id']);
        $this->assertSame('https://game.example.test', $claims['iss']);
        $this->assertSame('NexusTest', $claims['aud']);
    }

    #[Test]
    public function puts_the_configured_key_id_in_the_header(): void
    {
        config(['jwt.key_id' => 'key-2026-12']);
        $service = new TokenService($this->tokenRepository, self::APP_KEY);

        $header = $this->headerOf($service->generateAccessToken($this->player, $this->device));

        $this->assertSame('key-2026-12', $header['kid']);
        $this->assertSame('HS256', $header['alg']);
    }

    #[Test]
    public function validates_a_freshly_issued_access_token(): void
    {
        ClockUtility::reset();
        $service = new TokenService($this->tokenRepository, self::APP_KEY);

        $claims = $service->validateAccessToken($service->generateAccessToken($this->player, $this->device));

        $this->assertIsArray($claims);
        $this->assertSame('100', $claims['sub']);
    }

    #[Test]
    public function rejects_a_token_signed_with_a_different_key(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $token = JWT::encode($this->claimsNow(), self::OTHER_KEY, 'HS256');

        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function rejects_a_token_signed_with_another_algorithm_even_with_the_same_key(): void
    {
        // HS512 は 64 バイト以上の鍵が要る。検証と署名で同じ長い鍵を使い、違いをアルゴリズムだけにする
        $key = str_repeat(self::APP_KEY, 2);
        $service = new TokenService($this->tokenRepository, $key);

        // 対照: 同じ鍵の HS256 は通る。鍵そのものは正しいことを示す
        $this->assertIsArray($service->validateAccessToken(JWT::encode($this->claimsNow(), $key, 'HS256')));

        $this->assertNull($service->validateAccessToken(JWT::encode($this->claimsNow(), $key, 'HS512')));
    }

    #[Test]
    public function rejects_an_unsigned_token_with_alg_none(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $token = $this->base64Url(json_encode(['alg' => 'none', 'typ' => 'JWT']))
            .'.'.$this->base64Url(json_encode($this->claimsNow()))
            .'.';

        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function token_is_valid_until_exp_and_expired_at_exp_by_clock_utility(): void
    {
        ClockUtility::setNow('2026-10-15 12:00:00');
        $service = new TokenService($this->tokenRepository, self::APP_KEY, accessTokenExpiration: 3600);
        $token = $service->generateAccessToken($this->player, $this->device);

        ClockUtility::setNow('2026-10-15 12:59:59');
        $this->assertIsArray($service->validateAccessToken($token));

        ClockUtility::setNow('2026-10-15 13:00:00');
        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function token_is_not_valid_before_nbf_by_clock_utility(): void
    {
        ClockUtility::setNow('2026-10-15 12:00:00');
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $token = $service->generateAccessToken($this->player, $this->device);

        ClockUtility::setNow('2026-10-15 11:59:59');

        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function rejects_an_expired_token(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $token = JWT::encode(array_merge($this->claimsNow(), ['exp' => ClockUtility::now()->getTimestamp() - 10]), self::APP_KEY, 'HS256');

        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function rejects_a_token_that_is_not_valid_yet(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $token = JWT::encode(array_merge($this->claimsNow(), ['nbf' => ClockUtility::now()->getTimestamp() + 600]), self::APP_KEY, 'HS256');

        $this->assertNull($service->validateAccessToken($token));
    }

    #[Test]
    public function stores_only_the_sha256_hash_of_the_refresh_token(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY, refreshTokenExpirationDays: 30);
        $stored = null;
        $this->tokenRepository->shouldReceive('setModel')->once()->andReturnUsing(function ($model) use (&$stored) {
            $stored = $model;
        });

        [$token, $model] = $service->generateToken($this->player, $this->device, $this->tokenModelFactory());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token->getRefreshToken());
        // 保存されるのはハッシュだけ。平文のリフレッシュトークンは渡らない
        $this->assertSame(hash('sha256', $token->getRefreshToken()), $this->factoryCalls[0]['tokenHash']);
        $this->assertNotSame($token->getRefreshToken(), $this->factoryCalls[0]['tokenHash']);
        $this->assertSame($model, $stored);
    }

    #[Test]
    public function refresh_token_expires_after_the_configured_days_from_clock_utility(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY, accessTokenExpiration: 3600, refreshTokenExpirationDays: 30);
        $this->tokenRepository->shouldReceive('setModel')->once();

        [$token] = $service->generateToken($this->player, $this->device, $this->tokenModelFactory());

        $this->assertSame(3600, $token->getExpiresIn());
        $this->assertSame('2026-11-14 12:00:00', $this->factoryCalls[0]['expiresAt']);
    }

    #[Test]
    public function validates_a_refresh_token_by_its_hash(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $model = Mockery::mock(TokenModelInterface::class);
        $this->tokenRepository->shouldReceive('selectByRefreshToken')
            ->once()
            ->with(hash('sha256', 'raw-refresh-token'))
            ->andReturn($model);

        $this->assertSame($model, $service->validateRefreshToken('raw-refresh-token'));
    }

    #[Test]
    public function rotating_deletes_the_old_token_and_issues_a_new_one(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $oldToken = Mockery::mock(TokenModelInterface::class);
        $oldToken->shouldReceive('getId')->andReturn(55);

        $order = [];
        $this->tokenRepository->shouldReceive('deleteById')->once()->with(55)->andReturnUsing(function () use (&$order) {
            $order[] = 'delete';

            return 1;
        });
        $this->tokenRepository->shouldReceive('setModel')->once()->andReturnUsing(function () use (&$order) {
            $order[] = 'insert';
        });

        [$token] = $service->rotateToken($oldToken, $this->player, $this->device, $this->tokenModelFactory());

        $this->assertSame(['delete', 'insert'], $order);
        $this->assertNotEmpty($token->getRefreshToken());
    }

    #[Test]
    public function revoking_returns_the_number_of_deleted_tokens(): void
    {
        $service = new TokenService($this->tokenRepository, self::APP_KEY);
        $this->tokenRepository->shouldReceive('deleteByPlayerId')->once()->with(100)->andReturn(3);

        $this->assertSame(3, $service->revokePlayerTokens(100));
    }

    /**
     * 発行時刻から作るクレーム（検証が通るもの）
     *
     * @return array<string, mixed>
     */
    private function claimsNow(): array
    {
        $now = ClockUtility::now()->getTimestamp();

        return [
            'iss' => 'https://game.example.test',
            'sub' => '100',
            'aud' => 'NexusTest',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + 3600,
            'jti' => 'test-jti',
        ];
    }

    /**
     * 署名を検証せずに、トークンの中身（2 つ目の部分）を読む
     *
     * @return array<string, mixed>
     */
    private function payloadOf(string $token): array
    {
        return $this->segmentOf($token, 1);
    }

    /**
     * トークンのヘッダ（1 つ目の部分）を読む
     *
     * @return array<string, mixed>
     */
    private function headerOf(string $token): array
    {
        return $this->segmentOf($token, 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function segmentOf(string $token, int $index): array
    {
        $segment = explode('.', $token)[$index];

        return json_decode((string) base64_decode(strtr($segment, '-_', '+/')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * ファクトリに渡された値（ハッシュ・期限など）を記録する
     *
     * @var list<array{playerId: int, deviceId: int, tokenHash: string, expiresAt: string}>
     */
    private array $factoryCalls = [];

    /**
     * トークンモデルを作るファクトリ（渡された値を記録し、モデルを返す）
     */
    private function tokenModelFactory(): callable
    {
        return function (int $playerId, int $deviceId, string $tokenHash, string $expiresAt): TokenModelInterface {
            $this->factoryCalls[] = [
                'playerId' => $playerId,
                'deviceId' => $deviceId,
                'tokenHash' => $tokenHash,
                'expiresAt' => $expiresAt,
            ];

            $model = Mockery::mock(TokenModelInterface::class);
            $model->shouldReceive('getId')->andReturn(1);

            return $model;
        };
    }
}
