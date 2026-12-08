<?php

namespace App\Http\Controllers;

use App\Domain\_BaseResponse;
use App\Domain\_BaseUseCase;
use App\Exceptions\ApiExceptionRenderer;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use Illuminate\Http\JsonResponse;
use LogicException;
use Nexus\Core\Tracing\SpanProbe;
use Throwable;

abstract class _BaseController
{
    /**
     * UseCaseを実行し、レスポンスを返す
     *
     * UseCase の handle() はアクションごとの Response（App\Domain\_BaseResponse）を返す。
     * Controller はそれをそのまま返し、ここで JSON（HTTP 200）にする。
     * 戻り値の型を固定することで、レスポンスの形が呼び出し方によって
     * 変わったり、意図しないキーが混入したりするのを防ぐ。
     *
     * @param  callable(): _BaseResponse  $useCase  UseCaseの実行（例: fn () => $useCase->handle($id)）
     */
    protected function execute(callable $useCase): JsonResponse
    {
        // 区間の計測（開発用。無効なときは null のまま何もしない）
        $leaveController = SpanProbe::enter('controller', static::class, 'execute');

        try {
            $leaveUseCase = SpanProbe::isEnabled() ? $this->enterUseCaseSpan($useCase) : null;

            try {
                /** @var mixed $response */
                $response = $useCase();
            } finally {
                SpanProbe::leave($leaveUseCase);
            }

            if (! $response instanceof _BaseResponse) {
                throw new LogicException(sprintf(
                    'Controllerは %s を継承したレスポンスを返す必要があります。返り値: %s',
                    _BaseResponse::class,
                    get_debug_type($response)
                ));
            }

            return response()->json($response->toArray());

        } catch (Throwable $e) {
            return $this->handleException($e);
        } finally {
            SpanProbe::leave($leaveController);
        }
    }

    /**
     * クロージャが捕まえている UseCase があるときだけ、その `クラス名::handle` の区間を始める。
     * 取れない書き方（`$this->xxxUseCase` を経由するもの等）は UseCase の区間を作らない。
     *
     * @return (\Closure(): void)|null
     */
    private function enterUseCaseSpan(callable $useCase): ?\Closure
    {
        if (! $useCase instanceof \Closure) {
            return null;
        }

        try {
            foreach ((new \ReflectionFunction($useCase))->getClosureUsedVariables() as $variable) {
                if ($variable instanceof _BaseUseCase) {
                    return SpanProbe::enter('usecase', $variable::class, 'handle');
                }
            }
        } catch (Throwable) {
            // 区間が取れないだけ。リクエストは壊さない
        }

        return null;
    }

    /**
     * 認証済みプレイヤーIDを取り出す（無ければ例外）
     *
     * 実際にはauth.tokenミドルウェアが先に401を返すため、ここは通らない。
     * 認証グループの外にルートを置いてしまったときの保険と、
     * ?int を int に絞るための処理を兼ねている。
     *
     * @throws GameException 認証情報が無い場合
     */
    protected function requireAuthenticatedPlayerId(?int $sysPlayerId): int
    {
        if (! $sysPlayerId) {
            throw new GameException(
                GameErrorCode::AUTHENTICATION_FAILED,
                'Player ID not found in request'
            );
        }

        return $sysPlayerId;
    }

    /**
     * 例外をハンドリングし、エラーレスポンスを返す
     *
     * GameException（ビジネスロジックエラー）: HTTP 299 + {error_code: int, message: string}
     * その他の例外（システムエラー）: HTTP 500等 + {error_code: int, message: string}
     *
     * HTTP 299を使用する理由:
     * - 2xx範囲だがHTTP 200（成功）と明確に区別できる
     * - クライアント側でステータスコードで分岐可能
     * - レスポンスボディにerror_codeを含むことでエラー種別を詳細に特定
     *
     * 本番環境では内部エラー詳細を隠し、ログに記録する
     */
    protected function handleException(Throwable $e): JsonResponse
    {
        // 変換規則（299・ステータス・ログ・Slack・本番マスク）は ApiExceptionRenderer に集約している
        return app(ApiExceptionRenderer::class)->render($e);
    }
}
