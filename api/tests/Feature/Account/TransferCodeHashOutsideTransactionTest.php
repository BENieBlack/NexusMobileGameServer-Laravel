<?php

namespace Tests\Feature\Account;

use App\Domain\Auth\Services\AccountTransferService;
use App\Domain\Auth\UseCases\IssueTransferCodeUseCase;
use App\Domain\Auth\UseCases\TransferByCodeUseCase;
use App\Exceptions\GameErrorCode;
use App\Repositories\System\SysPlayerTransferCodeRepository;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * 引き継ぎコードのパスワードのハッシュ・照合（約 350 ms）を、DB のトランザクションの外で行うことを確かめる（SA11）
 *
 * 全接続の BEGIN を開いたまま重い処理を待たないこと、
 * 照合したあとに状態が変わったときは照合の結果を使わないことを固定する。
 */
class TransferCodeHashOutsideTransactionTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const PASSWORD = 'secret-pass1';

    private int $sysPlayerId;

    private string $token;

    /** 重い処理が呼ばれた時点の system 接続のトランザクションの深さ */
    private array $levels = [];

    public function beginDatabaseTransaction(): void
    {
        // UseCaseが自前でトランザクションを張るため自動ラップしない
    }

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::setNow('2026-03-15 12:00:00');

        ['player' => $player, 'token' => $token] = $this->signUpPlayer('hash-outside-'.uniqid());
        $this->sysPlayerId = $player->id;
        $this->token = $token;
    }

    protected function tearDown(): void
    {
        DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $this->sysPlayerId)->delete();
        ClockUtility::reset();

        parent::tearDown();
    }

    /**
     * 重い処理を呼ぶときのトランザクションの深さを記録する UseCase に差し替える
     *
     * @param  Closure|null  $afterVerify  照合した直後に実行する処理（照合のあとに状態が変わる場面を作る）
     */
    private function spyOnHeavyWork(?Closure $afterVerify = null): void
    {
        $this->app->bind(IssueTransferCodeUseCase::class, function ($app) {
            return new class($app->make(SysPlayerTransferCodeRepository::class), $this) extends IssueTransferCodeUseCase
            {
                public function __construct(SysPlayerTransferCodeRepository $repository, private readonly TransferCodeHashOutsideTransactionTest $test)
                {
                    parent::__construct($repository);
                }

                protected function hashPassword(string $password): string
                {
                    $this->test->recordLevel('hash');

                    return parent::hashPassword($password);
                }
            };
        });

        $this->app->bind(TransferByCodeUseCase::class, function ($app) use ($afterVerify) {
            return new class($app->make(SysPlayerTransferCodeRepository::class), $app->make(AccountTransferService::class), $this, $afterVerify) extends TransferByCodeUseCase
            {
                public function __construct(
                    SysPlayerTransferCodeRepository $repository,
                    AccountTransferService $service,
                    private readonly TransferCodeHashOutsideTransactionTest $test,
                    private readonly ?Closure $afterVerify,
                ) {
                    parent::__construct($repository, $service);
                }

                protected function verifyPassword(string $password, string $hash): bool
                {
                    $this->test->recordLevel('verify');
                    $matches = parent::verifyPassword($password, $hash);

                    if ($this->afterVerify !== null) {
                        ($this->afterVerify)();
                    }

                    return $matches;
                }
            };
        });
    }

    /** @internal テスト用 UseCase から呼ぶ */
    public function recordLevel(string $kind): void
    {
        $this->levels[] = [$kind, DB::connection('system')->transactionLevel()];
    }

    private function issue(): string
    {
        $response = $this->postJson('/api/account/transfer_code/issue', ['password' => self::PASSWORD], $this->authHeaders($this->token));
        $response->assertOk();

        return $response->json('transfer_code');
    }

    private function transfer(string $code, string $password): TestResponse
    {
        return $this->postJson('/api/account/transfer_code/transfer', [
            'transfer_code' => $code,
            'password' => $password,
            'device_id' => 'hash-outside-new-'.uniqid(),
            'device_info' => ['os' => 'Android', 'os_version' => '15', 'model' => 'Pixel 9', 'app_version' => '1.0.0'],
        ]);
    }

    private function assertBusinessError(TestResponse $response, int $errorCode): void
    {
        $response->assertStatus(299);
        $this->assertSame($errorCode, $response->json('error_code'));
    }

    private function failedCount(): int
    {
        return (int) DB::connection('system')->table('sys_player_transfer_code')
            ->where('sys_player_id', $this->sysPlayerId)->value('failed_count');
    }

    #[Test]
    public function 発行のハッシュはトランザクションの外で計算する(): void
    {
        $this->spyOnHeavyWork();

        $this->issue();

        $this->assertSame([['hash', 0]], $this->levels);
    }

    #[Test]
    public function 照合はトランザクションの外で行い_引き継ぎは成功する(): void
    {
        $this->spyOnHeavyWork();
        $code = $this->issue();
        $this->levels = [];

        $this->transfer($code, self::PASSWORD)->assertOk();

        $this->assertSame([['verify', 0]], $this->levels);
    }

    #[Test]
    public function パスワードが違えば失敗が1回数えられる(): void
    {
        $this->spyOnHeavyWork();
        $code = $this->issue();

        $this->assertBusinessError($this->transfer($code, 'wrong-pass'), GameErrorCode::TRANSFER_CODE_INVALID);

        $this->assertSame(1, $this->failedCount());
    }

    #[Test]
    public function ロック中のコードは照合せずにロックを知らせる(): void
    {
        $this->spyOnHeavyWork();
        $code = $this->issue();
        DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $this->sysPlayerId)
            ->update(['locked_until' => '2026-03-15 13:00:00']);
        $this->levels = [];

        $this->assertBusinessError($this->transfer($code, self::PASSWORD), GameErrorCode::TRANSFER_CODE_LOCKED);

        $this->assertSame([], $this->levels, '照合は行わない');
    }

    #[Test]
    public function 期限切れのコードは照合せずに期限切れを知らせる(): void
    {
        $this->spyOnHeavyWork();
        $code = $this->issue();
        DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $this->sysPlayerId)
            ->update(['expires_at' => '2026-03-15 11:00:00']);
        $this->levels = [];

        $this->assertBusinessError($this->transfer($code, self::PASSWORD), GameErrorCode::TRANSFER_CODE_EXPIRED);

        $this->assertSame([], $this->levels, '照合は行わない');
    }

    #[Test]
    public function 存在しないコードは照合せずに無効を返す(): void
    {
        $this->spyOnHeavyWork();

        $this->assertBusinessError($this->transfer('ZZZZZZZZZZZZ', self::PASSWORD), GameErrorCode::TRANSFER_CODE_INVALID);

        $this->assertSame([], $this->levels);
    }

    #[Test]
    public function 照合のあとにコードが発行し直されたら_古い照合の結果は使わず失敗も数えない(): void
    {
        $sysPlayerId = $this->sysPlayerId;
        // 間違ったパスワードで照合している最中に、同じコードのパスワードが変わった（発行し直された）場面を作る
        $this->spyOnHeavyWork(function () use ($sysPlayerId): void {
            DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $sysPlayerId)
                ->update(['password_hash' => password_hash('another-pass', PASSWORD_BCRYPT, ['cost' => 4])]);
        });
        $code = $this->issue();

        $this->assertBusinessError($this->transfer($code, 'wrong-pass'), GameErrorCode::TRANSFER_CODE_INVALID);

        $this->assertSame(0, $this->failedCount(), '古いパスワードへの間違いを、新しいコードの失敗として数えない');
    }

    #[Test]
    public function 照合のあとにコードが発行し直されたら_正しかった古い照合でも引き継げない(): void
    {
        $sysPlayerId = $this->sysPlayerId;
        $this->spyOnHeavyWork(function () use ($sysPlayerId): void {
            DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $sysPlayerId)
                ->update(['password_hash' => password_hash('another-pass', PASSWORD_BCRYPT, ['cost' => 4])]);
        });
        $code = $this->issue();

        $this->assertBusinessError($this->transfer($code, self::PASSWORD), GameErrorCode::TRANSFER_CODE_INVALID);

        // コードは消えていない（引き継ぎは起きていない）
        $this->assertSame(1, DB::connection('system')->table('sys_player_transfer_code')->where('sys_player_id', $this->sysPlayerId)->count());
    }
}
