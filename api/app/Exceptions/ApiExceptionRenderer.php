<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Nexus\Core\ValueObjects\ErrorResponse;
use NexusSecurity\Services\SlackErrorNotifier;
use Throwable;

/**
 * ApiExceptionRenderer
 *
 * 例外 → API のエラーレスポンスへの変換を1か所に集めたクラス。
 * `_BaseController::execute()`（handleException）と `bootstrap/app.php` の
 * `withExceptions` の両方がここを呼ぶ。変換の規則はここだけに書く。
 *
 * - GameException（業務エラー）: HTTP 299 + {error_code, message}
 *   - ClientImplementationError 付きは Slack に通知せず、本番でもメッセージをマスクしない
 * - それ以外（システムエラー）: getCode() が 100-599 ならそれを HTTP ステータスに、
 *   それ以外は 500。error_code は getCode()（0 なら InfraErrorCode::UNKNOWN_ERROR）
 * - どちらもログ（Log::error）に残し、Slack に通知する（通知の失敗はレスポンスに影響させない）
 * - 本番ではメッセージを固定文言に置き換える
 *
 * トランザクションの rollback はここでは扱わない。例外はトランザクションの外へ
 * 伝わってきた時点で rollback 済みで、ここは変換だけを行う。
 */
class ApiExceptionRenderer
{
    /**
     * 任意の例外をエラーレスポンスにする（_BaseController 用）
     */
    public function render(Throwable $e, ?Request $request = null): JsonResponse
    {
        if ($e instanceof GameException) {
            return $this->renderGameException($e, $request);
        }

        return $this->renderSystemError($e, $request);
    }

    /**
     * 業務エラー（GameException）を HTTP 299 のレスポンスにする
     *
     * bootstrap/app.php からはこちらだけを呼ぶ。GameException 以外
     * （バリデーション・認証・404 等）は Laravel 標準の描画に任せるため。
     */
    public function renderGameException(GameException $e, ?Request $request = null): JsonResponse
    {
        $errorCode = $e->getErrorCode();

        $this->log($e, $errorCode);

        $errorResponse = ErrorResponse::businessError(
            errorCode: $errorCode,
            message: $e->getMessage(),
        );

        // クライアントの実装の誤りは Slack に通知せず、実装者が原因を読めるよう
        // 本番でもメッセージをマスクしない
        if ($e instanceof ClientImplementationError) {
            return $errorResponse->toJsonResponse();
        }

        $this->notifySlack($e, $request, $errorCode);

        return $errorResponse->maskForProduction()->toJsonResponse();
    }

    /**
     * GameException 以外の例外をシステムエラーのレスポンスにする
     */
    private function renderSystemError(Throwable $e, ?Request $request): JsonResponse
    {
        $httpStatus = $this->determineStatusCode($e);
        $errorCode = (int) ($e->getCode() ?: InfraErrorCode::UNKNOWN_ERROR);

        $this->log($e, $errorCode);
        $this->notifySlack($e, $request, $errorCode);

        return ErrorResponse::withStatus(
            errorCode: $errorCode,
            message: $e->getMessage(),
            httpStatus: $httpStatus,
        )->maskForProduction()->toJsonResponse();
    }

    /**
     * 例外から HTTP ステータスコードを決める（100-599 の getCode() 以外は 500）
     */
    private function determineStatusCode(Throwable $e): int
    {
        $code = $e->getCode();

        if (is_int($code) && $code >= 100 && $code < 600) {
            return $code;
        }

        return 500;
    }

    private function log(Throwable $e, int $errorCode): void
    {
        Log::error('Exception in API request', [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'code' => $errorCode,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);
    }

    /**
     * Slack へエラー通知を送る。通知の失敗（Slack 側の障害・設定ミス等）は握り潰す
     */
    private function notifySlack(Throwable $e, ?Request $request, int $errorCode): void
    {
        try {
            /** @var SlackErrorNotifier $notifier */
            $notifier = app(SlackErrorNotifier::class);
            $notifier->notify($e, $request ?? request(), $errorCode);
        } catch (Throwable) {
            // Slack 通知の失敗は API レスポンスに影響させない
        }
    }
}
