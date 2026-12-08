<?php

namespace Tests\Unit\Exceptions;

use App\Exceptions\ApiExceptionRenderer;
use App\Exceptions\ClientImplementationError;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Exceptions\InfraErrorCode;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use NexusSecurity\Services\SlackErrorNotifier;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ApiExceptionRenderer のテスト
 *
 * 例外 → レスポンスの変換規則（業務エラー 299・システムエラー・本番マスク・ログ・Slack）を確かめる。
 * _BaseController 経由と bootstrap/app.php（execute 外）経由が同じ形になることも確かめる。
 */
class ApiExceptionRendererTest extends TestCase
{
    private const PRODUCTION_MESSAGE = 'An error occurred. Please contact support.';

    private ApiExceptionRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->renderer = new ApiExceptionRenderer;
    }

    /**
     * Slack 通知の呼び出し回数を数える（実際には送らない）
     */
    private function expectSlackNotified(int $times): void
    {
        $this->mock(SlackErrorNotifier::class, function (MockInterface $mock) use ($times): void {
            $mock->shouldReceive('notify')->times($times);
        });
    }

    #[Test]
    public function 業務エラーはhttp299とerror_codeとmessageを返す(): void
    {
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(
            new GameException(GameErrorCode::PLAYER_NOT_FOUND, 'Player not found')
        );

        $this->assertSame(299, $response->getStatusCode());
        $this->assertSame(
            ['error_code' => GameErrorCode::PLAYER_NOT_FOUND, 'message' => 'Player not found'],
            json_decode((string) $response->getContent(), true)
        );
    }

    #[Test]
    public function 本番では業務エラーのメッセージを固定文言にする(): void
    {
        config(['app.env' => 'production']);
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(
            new GameException(GameErrorCode::PLAYER_NOT_FOUND, 'secret detail')
        );

        $this->assertSame(299, $response->getStatusCode());
        $content = json_decode((string) $response->getContent(), true);
        $this->assertSame(GameErrorCode::PLAYER_NOT_FOUND, $content['error_code']);
        $this->assertSame(self::PRODUCTION_MESSAGE, $content['message']);
    }

    #[Test]
    public function 非本番ではメッセージをそのまま返す(): void
    {
        config(['app.env' => 'local']);
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(new \RuntimeException('detail', 0));

        $content = json_decode((string) $response->getContent(), true);
        $this->assertSame('detail', $content['message']);
    }

    #[Test]
    public function 未知の例外は500でerror_codeはunknownになる(): void
    {
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(new \RuntimeException('boom', 0));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            ['error_code' => InfraErrorCode::UNKNOWN_ERROR, 'message' => 'boom'],
            json_decode((string) $response->getContent(), true)
        );
    }

    #[Test]
    public function 本番では未知の例外のメッセージも固定文言にする(): void
    {
        config(['app.env' => 'production']);
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(new \RuntimeException('db password leaked', 0));

        $this->assertSame(500, $response->getStatusCode());
        $content = json_decode((string) $response->getContent(), true);
        $this->assertSame(self::PRODUCTION_MESSAGE, $content['message']);
    }

    #[Test]
    public function http範囲のコードを持つ例外はそのステータスで返す(): void
    {
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(new \RuntimeException('Conflict', 409));

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(409, json_decode((string) $response->getContent(), true)['error_code']);
    }

    #[Test]
    public function http範囲外のコードは500でerror_codeはそのコードになる(): void
    {
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(new \RuntimeException('x', 1234));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(1234, json_decode((string) $response->getContent(), true)['error_code']);
    }

    #[Test]
    public function バリデーション例外はexecute内ではシステムエラーとして500になる(): void
    {
        // FormRequest の検証は execute() の外（Laravel 標準の 422）。
        // execute() の中で投げられた ValidationException だけがここに来る（従来どおり）
        $this->expectSlackNotified(1);

        $response = $this->renderer->render(ValidationException::withMessages(['a' => 'invalid']));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            InfraErrorCode::UNKNOWN_ERROR,
            json_decode((string) $response->getContent(), true)['error_code']
        );
    }

    #[Test]
    public function クライアント実装の誤りはslackに通知せず本番でもマスクしない(): void
    {
        config(['app.env' => 'production']);
        $this->expectSlackNotified(0);

        $exception = new class(GameErrorCode::AUTHENTICATION_FAILED, 'platform mismatch') extends GameException implements ClientImplementationError {};
        $response = $this->renderer->render($exception);

        $this->assertSame(299, $response->getStatusCode());
        $this->assertSame('platform mismatch', json_decode((string) $response->getContent(), true)['message']);
    }

    #[Test]
    public function slack通知が失敗してもレスポンスは返る(): void
    {
        $this->mock(SlackErrorNotifier::class, function (MockInterface $mock): void {
            $mock->shouldReceive('notify')->andThrow(new \RuntimeException('slack down'));
        });

        $response = $this->renderer->render(new GameException(GameErrorCode::PLAYER_NOT_FOUND, 'x'));

        $this->assertSame(299, $response->getStatusCode());
    }

    #[Test]
    public function ログにtraceを含めて残す(): void
    {
        $this->expectSlackNotified(1);
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Exception in API request'
                && $context['exception'] === GameException::class
                && $context['code'] === GameErrorCode::PLAYER_NOT_FOUND
                && array_key_exists('trace', $context));

        $this->renderer->render(new GameException(GameErrorCode::PLAYER_NOT_FOUND, 'x'));
    }

    #[Test]
    public function クライアント実装の誤りでもログにtrace付きで残す(): void
    {
        $this->expectSlackNotified(0);
        Log::shouldReceive('error')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $message === 'Exception in API request'
                && $context['code'] === GameErrorCode::AUTHENTICATION_FAILED
                && array_key_exists('trace', $context));

        $exception = new class(GameErrorCode::AUTHENTICATION_FAILED, 'platform mismatch') extends GameException implements ClientImplementationError {};
        $this->renderer->render($exception);
    }

    #[Test]
    public function execute外のクライアント実装の誤りはbootstrap経由でもslackに通知しない(): void
    {
        config(['app.env' => 'production']);
        $this->expectSlackNotified(0);
        Route::get('/__test/throw-client-error', function (): never {
            throw new class(GameErrorCode::AUTHENTICATION_FAILED, 'platform mismatch') extends GameException implements ClientImplementationError {};
        });

        $response = $this->getJson('/__test/throw-client-error');

        $response->assertStatus(299);
        $response->assertExactJson([
            'error_code' => GameErrorCode::AUTHENTICATION_FAILED,
            'message' => 'platform mismatch',
        ]);
    }

    #[Test]
    public function execute外で投げた業務エラーもbootstrap経由で同じ形の299になる(): void
    {
        $this->expectSlackNotified(1);
        Route::get('/__test/throw-game-exception', function (): never {
            throw new GameException(GameErrorCode::PLAYER_NOT_FOUND, 'Player not found');
        });

        $response = $this->getJson('/__test/throw-game-exception');

        $response->assertStatus(299);
        $response->assertExactJson([
            'error_code' => GameErrorCode::PLAYER_NOT_FOUND,
            'message' => 'Player not found',
        ]);
    }

    #[Test]
    public function execute外のバリデーション例外はlaravel標準の422のまま(): void
    {
        $this->expectSlackNotified(0);
        Route::get('/__test/throw-validation', function (): never {
            throw ValidationException::withMessages(['a' => 'invalid']);
        });

        $this->getJson('/__test/throw-validation')->assertStatus(422)->assertJsonValidationErrors('a');
    }
}
