<?php

namespace Tests\Feature\Mailbox;

use App\Domain\Mailbox\UseCases\ListUseCase;
use App\Domain\Mailbox\UseCases\OpenUseCase;
use App\Domain\Mailbox\UseCases\ReceiveAllUseCase;
use App\Domain\Mailbox\UseCases\ReceiveUseCase;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Http\Requests\Mailbox\ReceiveAllRequest;
use App\Models\Master\MstMailboxContent;
use App\Models\Shard\TrxMailbox;
use App\Persistence\ApiSession;
use App\Repositories\Shard\TrxMailboxRepository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Nexus\Core\Models\_BaseModel;
use Nexus\Core\ResourceDelivery\Contracts\ItemGranterInterface;
use Nexus\Core\UnitOfWork\Persistence\QueryManager;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * メールボックスの挙動の変更（C1〜C5・N7）のテスト
 *
 * 設計: docs/design/mailbox/api.md・sequence.md
 * - C1 期限切れの単体受け取りを MAILBOX_EXPIRED で拒否（判定は isExpired() に統一）
 * - C2 論理削除済みは receive / open / receive_all（ID 指定）で MAILBOX_NOT_FOUND
 * - C3 付与の失敗が 1 件でもあれば INTERNAL_ERROR で全体ロールバック
 * - C4 receive_all の重複 ID を畳む（二重付与しない・出現順）
 * - C5 一覧の amount は付与量
 * - N7 open / receive / receive_all（ID 指定）は FOR UPDATE で読む
 */
class MailboxApiFixesTest extends TestCase
{
    use RefreshMultipleDatabases;

    private const MST_MAILBOX_ID = 'mailbox_fixes_test';

    private const MST_MAILBOX_ID_EMPTY = 'mailbox_fixes_test_empty';

    // 受け取れない種別（custom）だけを添付に持つメール（MB-U1）
    private const MST_MAILBOX_ID_CUSTOM = 'mailbox_fixes_test_custom';

    // カテゴリ絞り込みの確認用（battle）。添付は custom
    private const MST_MAILBOX_ID_CUSTOM_BATTLE = 'mailbox_fixes_test_custom_battle';

    private int $sysPlayerId;

    private QueryManager $queryManager;

    public function beginDatabaseTransaction(): void
    {
        // UseCaseが自前でトランザクションを張るため自動ラップしない
    }

    protected function setUp(): void
    {
        parent::setUp();

        ClockUtility::setNow('2026-03-15 12:00:00');

        ['player' => $player] = $this->signUpPlayer();
        $this->sysPlayerId = $player->id;
        $this->deleteInitialGrant($this->sysPlayerId);
        ApiSession::setSysPlayerId($this->sysPlayerId);

        $this->queryManager = app(QueryManager::class);
        $this->queryManager->clear();
        $this->cleanUpMaster();
        $this->makeMstMailbox(self::MST_MAILBOX_ID);
        $this->makeMstMailbox(self::MST_MAILBOX_ID_EMPTY);
        $this->makeMstMailbox(self::MST_MAILBOX_ID_CUSTOM);
        $this->makeMstMailbox(self::MST_MAILBOX_ID_CUSTOM_BATTLE, 'battle');
    }

    protected function tearDown(): void
    {
        DB::connection($this->playerConnection($this->sysPlayerId))
            ->table('trx_mailbox')->where('sys_player_id', $this->sysPlayerId)->delete();
        $this->cleanUpMaster();
        ApiSession::clearForTest();
        ClockUtility::reset();
        $this->queryManager->clear();

        parent::tearDown();
    }

    // ---- C1 ----

    #[Test]
    public function 期限切れの単体受け取りは_mailbo_x_expire_dで拒否され付与されない(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $mailbox = $this->makeMailbox(expiresAt: '2026-03-15 11:59:59');

        $this->assertErrorCode(GameErrorCode::MAILBOX_EXPIRED, fn () => $this->receive($mailbox->id));

        $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_received);
        $this->assertSame(0, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function 期限の境界の秒は一覧とis_expiredと単体受け取りで一致する(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $boundary = $this->makeMailbox(expiresAt: '2026-03-15 12:00:00');
        $past = $this->makeMailbox(expiresAt: '2026-03-15 11:59:59');

        // 一覧: 境界の秒は期限内として出る・1 秒前は出ない
        $ids = array_column($this->list()['mailbox_list'], 'trx_mailbox_id');
        $this->assertContains($boundary->id, $ids);
        $this->assertNotContains($past->id, $ids);

        // 未読数も同じ境界（境界の 1 通だけが数に入る）
        $this->assertSame(1, $this->list()['total_unread']);

        // isExpired() も同じ
        $this->assertFalse($boundary->isExpired());
        $this->assertTrue($past->isExpired());

        // 単体受け取りも同じ
        $this->receive($boundary->id);
        $this->assertErrorCode(GameErrorCode::MAILBOX_EXPIRED, fn () => $this->receive($past->id));
    }

    #[Test]
    public function 判定の順は受け取り済みが期限切れより先(): void
    {
        $mailbox = $this->makeMailbox(isReceived: true, expiresAt: '2026-03-15 11:59:59');

        $this->assertErrorCode(GameErrorCode::MAILBOX_ALREADY_RECEIVED, fn () => $this->receive($mailbox->id));
    }

    #[Test]
    public function 無期限のメールは期限切れにならない(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $mailbox = $this->makeMailbox(expiresAt: null);

        $this->receive($mailbox->id);

        $this->assertTrue((bool) $this->findMailbox($mailbox->id)->is_received);
    }

    // ---- C2 ----

    #[Test]
    public function 削除済みのreceiveは_no_t_found(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $mailbox = $this->makeMailbox(isDelete: true);

        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receive($mailbox->id));

        $this->assertSame(0, $this->findWalletAmount('gold'));
        $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_received);
    }

    #[Test]
    public function 削除済みのopenは_no_t_foun_dで既読にならない(): void
    {
        $mailbox = $this->makeMailbox(isDelete: true);

        $this->assertErrorCode(
            GameErrorCode::MAILBOX_NOT_FOUND,
            fn () => app(OpenUseCase::class)->handle($this->sysPlayerId, $mailbox->id)
        );

        $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_opened);
    }

    #[Test]
    public function 削除済みはreceive_allの_i_d指定で黙って対象外になり全部削除済みなら_no_t_found(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $deleted = $this->makeMailbox(isDelete: true);
        $alive = $this->makeMailbox();

        $response = $this->receiveAll([$deleted->id, $alive->id]);

        $this->assertSame([$alive->id], $response['received_trx_mailbox_id_list']);
        $this->assertSame(100, $this->findWalletAmount('gold'));
        $this->assertFalse((bool) $this->findMailbox($deleted->id)->is_received);

        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receiveAll([$deleted->id]));
    }

    // ---- C3 ----

    #[Test]
    public function 付与側が例外を投げると投げ直され受け取り済みにならない(): void
    {
        $this->app->bind(ItemGranterInterface::class, fn () => $this->throwingItemGranter());
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('item', 'item_fail_001', 1, 1);
        $mailbox = $this->makeMailbox();

        $this->assertErrorCode(GameErrorCode::INTERNAL_ERROR, fn () => $this->receive($mailbox->id));

        // 全体ロールバック: gold も付与されず、受け取り済みにもならない
        $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_received);
        $this->assertSame(0, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function 一括受け取りも付与の失敗で全体ロールバックになる(): void
    {
        $this->app->bind(ItemGranterInterface::class, fn () => $this->throwingItemGranter());
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('item', 'item_fail_001', 1, 1);
        $first = $this->makeMailbox();
        $second = $this->makeMailbox();

        $this->assertErrorCode(GameErrorCode::INTERNAL_ERROR, fn () => $this->receiveAll(null));

        foreach ([$first, $second] as $mailbox) {
            $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_received, 'ループ内の受け取り済みも残らない');
        }
        $this->assertSame(0, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function ハンドラが無い種別が混ざると失敗し全体ロールバックになる(): void
    {
        // custom は配送ハンドラが無い。他の添付（gold）と混ざっても黙って落とさない
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('custom', 'custom_001', 1, 1);
        $mailbox = $this->makeMailbox();

        $this->assertErrorCode(GameErrorCode::INTERNAL_ERROR, fn () => $this->receive($mailbox->id));

        $this->assertFalse((bool) $this->findMailbox($mailbox->id)->is_received);
        $this->assertSame(0, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function 数量0の添付は付与の対象外で応答にも載らない(): void
    {
        // content_quantity × amount が 0 の添付（gold）と、通常の添付（item）
        $this->makeContent('gold', 'gold', 0, 5);
        DB::connection('master')->table('mst_item')->insert(['id' => 'item_mail_fix', 'type' => 'material', 'effect' => 'none', 'value' => 0]);
        $this->refreshMstCache();
        $this->makeContent('item', 'item_mail_fix', 1, 2);
        $mailbox = $this->makeMailbox();

        $response = $this->receive($mailbox->id);

        $this->assertSame([['type' => 'item', 'id' => 'item_mail_fix', 'amount' => 2]], $response['received_content_list']);
        $this->assertSame(0, $this->findWalletAmount('gold'));
        $this->assertTrue((bool) $this->findMailbox($mailbox->id)->is_received);

        DB::connection('master')->table('mst_item')->where('id', 'item_mail_fix')->delete();
        $this->refreshMstCache();
    }

    #[Test]
    public function 数量0の添付だけのメールは付与なしで受け取り済みになる(): void
    {
        $this->makeContent('gold', 'gold', 0, 5);
        $mailbox = $this->makeMailbox();

        $response = $this->receive($mailbox->id);

        $this->assertSame([], $response['received_content_list']);
        $this->assertTrue((bool) $this->findMailbox($mailbox->id)->is_received);

        // 一括でも同様（delivery_* は付かない）
        $second = $this->makeMailbox();
        $all = $this->receiveAll([$second->id]);
        $this->assertSame([$second->id], $all['received_trx_mailbox_id_list']);
        $this->assertArrayNotHasKey('delivery_content_list', $all);
        $this->assertArrayNotHasKey('delivery_summary', $all);
    }

    // ---- MB-U1: 受け取れないメールは一括の対象から外す ----

    #[Test]
    public function id指定なしの一括は受け取れないメールを外して残りを受け取る(): void
    {
        // 人の決定（MB-U1）: custom を含むメールが残っても、他のメールは受け取れる
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $normal = $this->makeMailbox();
        $unreceivable = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);

        $response = $this->receiveAll(null);

        $this->assertSame([$normal->id], $response['received_trx_mailbox_id_list']);
        $this->assertSame(1, $response['total_count']);
        $this->assertSame(1, $response['skipped_count']);
        $this->assertSame(100, $this->findWalletAmount('gold'));
        $this->assertTrue((bool) $this->findMailbox($normal->id)->is_received);
        $this->assertFalse((bool) $this->findMailbox($unreceivable->id)->is_received, '外したメールは受け取り済みにしない');
    }

    #[Test]
    public function id指定なしで受け取れるメールが無ければメールなしのエラーになる(): void
    {
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $unreceivable = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);

        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receiveAll(null));

        $this->assertFalse((bool) $this->findMailbox($unreceivable->id)->is_received);
    }

    #[Test]
    public function 受け取れない種別と普通の種別が同じメールにあっても一括の対象から外す(): void
    {
        // 1 通の中に gold と custom。メール単位で外す（gold だけ付与はしない）
        $this->makeContent('gold', 'gold', 1, 100, self::MST_MAILBOX_ID_CUSTOM);
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $mixed = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);

        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receiveAll(null));

        $this->assertFalse((bool) $this->findMailbox($mixed->id)->is_received);
        $this->assertSame(0, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function id指定の一括も受け取れないメールを外してskipped_countに数える(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $normal = $this->makeMailbox();
        $unreceivable = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);

        $response = $this->receiveAll([$unreceivable->id, $normal->id]);

        $this->assertSame([$normal->id], $response['received_trx_mailbox_id_list']);
        $this->assertSame(1, $response['total_count']);
        $this->assertSame(1, $response['skipped_count']);
        $this->assertFalse((bool) $this->findMailbox($unreceivable->id)->is_received);
        $this->assertSame(100, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function カテゴリ絞り込みと組み合わせても受け取れないメールだけ外れる(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $this->makeContent('custom', 'custom_002', 1, 1, self::MST_MAILBOX_ID_CUSTOM_BATTLE);
        $normal = $this->makeMailbox();
        $unreceivableSystem = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);
        $unreceivableBattle = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM_BATTLE);

        // system だけ: 普通のメールを受け取り、system の受け取れないメール 1 通を数える（battle は対象外なので数えない）
        $response = $this->receiveAll(null, 'system');

        $this->assertSame([$normal->id], $response['received_trx_mailbox_id_list']);
        $this->assertSame(1, $response['skipped_count']);
        $this->assertFalse((bool) $this->findMailbox($unreceivableSystem->id)->is_received);
        $this->assertFalse((bool) $this->findMailbox($unreceivableBattle->id)->is_received);

        // battle だけ: 受け取れるものが無いので NOT_FOUND
        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receiveAll(null, 'battle'));
    }

    #[Test]
    public function 単体receiveは受け取れないメールを今までどおり内部エラーにする(): void
    {
        $this->makeContent('custom', 'custom_001', 1, 1, self::MST_MAILBOX_ID_CUSTOM);
        $unreceivable = $this->makeMailbox(mstMailboxId: self::MST_MAILBOX_ID_CUSTOM);

        $this->assertErrorCode(GameErrorCode::INTERNAL_ERROR, fn () => $this->receive($unreceivable->id));

        $this->assertFalse((bool) $this->findMailbox($unreceivable->id)->is_received);
    }

    // ---- C4 ----

    #[Test]
    public function 重複_i_dでも二重に付与されない(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $mailbox = $this->makeMailbox();

        $response = $this->receiveAll([$mailbox->id, $mailbox->id]);

        $this->assertSame(1, $response['total_count']);
        $this->assertSame(0, $response['skipped_count']);
        $this->assertSame([$mailbox->id], $response['received_trx_mailbox_id_list']);
        $this->assertCount(1, $response['delivery_content_list']);
        $this->assertSame(100, $this->findWalletAmount('gold'));
    }

    #[Test]
    public function 処理順と応答はリクエストの出現順でロックは昇順(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $small = $this->makeMailbox();
        $mid = $this->makeMailbox();
        $big = $this->makeMailbox();

        $lockedIds = [];
        DB::listen(function (QueryExecuted $query) use (&$lockedIds) {
            if ($this->isMailboxForUpdateSelect($query->sql)) {
                $lockedIds[] = (int) $query->bindings[0];
            }
        });

        $response = $this->receiveAll([$big->id, $small->id, $big->id, $mid->id]);

        $this->assertSame([$big->id, $small->id, $mid->id], $response['received_trx_mailbox_id_list']);
        $this->assertSame([$small->id, $mid->id, $big->id], $lockedIds, '行ロックは ID の昇順で 1 回ずつ');
        $this->assertCount(3, $response['delivery_content_list']);
        $this->assertSame(300, $this->findWalletAmount('gold'));
    }

    // ---- C5 ----

    #[Test]
    public function content_quantityが1以外のとき一覧のamountは付与量になる(): void
    {
        $this->makeContent('gold', 'gold', 10, 3);
        $this->makeMailbox();

        $list = $this->list();

        $this->assertSame(30, $list['mailbox_list'][0]['content_list'][0]['amount']);
    }

    // ---- N7 ----

    #[Test]
    public function open_receive_receive_all_i_d指定はトランザクション内で_fo_r_updat_eで読む(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $forOpen = $this->makeMailbox();
        $forReceive = $this->makeMailbox();
        $forAll = $this->makeMailbox();

        $levels = [];
        DB::listen(function (QueryExecuted $query) use (&$levels) {
            if ($this->isMailboxForUpdateSelect($query->sql)) {
                $levels[(int) $query->bindings[0]] = $query->connection->transactionLevel();
            }
        });

        app(OpenUseCase::class)->handle($this->sysPlayerId, $forOpen->id);
        $this->receive($forReceive->id);
        $this->receiveAll([$forAll->id]);

        foreach ([$forOpen, $forReceive, $forAll] as $mailbox) {
            $this->assertArrayHasKey($mailbox->id, $levels);
            $this->assertGreaterThan(0, $levels[$mailbox->id], 'FOR UPDATE はトランザクション内で読む');
        }
    }

    #[Test]
    public function receive_allの_i_d指定なしは行ロックしない(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $this->makeMailbox();

        $locked = 0;
        DB::listen(function (QueryExecuted $query) use (&$locked) {
            if ($this->isMailboxForUpdateSelect($query->sql)) {
                $locked++;
            }
        });

        $this->receiveAll(null);

        $this->assertSame(0, $locked);
    }

    #[Test]
    public function バッチが先に削除したメールはロック読みで最新の削除済みと分かり_no_t_foun_dになる(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $mailbox = $this->makeMailbox(expiresAt: '2026-03-15 11:59:59');

        // 先に UseCase のキャッシュへ古い行（is_delete = 0）を載せておく
        app(TrxMailboxRepository::class)->selectById($mailbox->id);
        DB::connection($this->playerConnection($this->sysPlayerId))
            ->table('trx_mailbox')->where('id', $mailbox->id)->update(['is_delete' => true]);

        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receive($mailbox->id));
    }

    // ---- ID 指定の一括受け取りの上限・本人の行だけをロックする ----

    #[Test]
    public function receive_allの_i_d指定は100件まで_101件は検証で弾く(): void
    {
        $rules = (new ReceiveAllRequest)->rules();

        $this->assertSame(100, ReceiveAllRequest::MAX_TRX_MAILBOX_IDS);
        $this->assertFalse(Validator::make(['trx_mailbox_ids' => range(1, 100)], $rules)->fails());
        $this->assertTrue(Validator::make(['trx_mailbox_ids' => range(1, 101)], $rules)->fails());
        // ID 指定なし（null・空配列）は従来どおり通る
        $this->assertFalse(Validator::make(['trx_mailbox_ids' => null], $rules)->fails());
        $this->assertFalse(Validator::make(['trx_mailbox_ids' => []], $rules)->fails());
    }

    #[Test]
    public function 他人のメールは行ロックを取らず_receive_allでもreceiveでもnot_foundになる(): void
    {
        $this->makeContent('gold', 'gold', 1, 100);
        $others = $this->makeMailboxOfOtherPlayer();

        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks) {
            if ($this->isMailboxForUpdateSelect($query->sql)) {
                $locks[] = ['sql' => strtolower($query->sql), 'bindings' => $query->bindings];
            }
        });

        // ID 指定で他人の行だけを指定すると、読めず対象が 0 件になる
        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receiveAll([$others->id]));
        $this->assertErrorCode(GameErrorCode::MAILBOX_NOT_FOUND, fn () => $this->receive($others->id));

        $this->assertCount(2, $locks);
        foreach ($locks as $lock) {
            // 行ロックの SELECT が、持ち主（自分）の条件つきで、他人の行にはかからない
            $this->assertStringContainsString('sys_player_id', $lock['sql']);
            $this->assertContains($this->sysPlayerId, array_map('intval', $lock['bindings']));
        }
        // 他人の行は何も変わっていない
        $row = DB::connection($this->playerConnection($this->sysPlayerId))->table('trx_mailbox')->where('id', $others->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row->is_received);
    }

    // ---- helpers ----

    private function assertErrorCode(int $expected, \Closure $callback): void
    {
        try {
            $callback();
            $this->fail('GameException が投げられるはず');
        } catch (GameException $e) {
            $this->assertSame($expected, $e->getErrorCode());
        } finally {
            $this->queryManager->clear();
        }
    }

    /** @return array<string, mixed> */
    private function receive(int $id): array
    {
        $response = app(ReceiveUseCase::class)->handle($this->sysPlayerId, $id)->toArray();
        $this->flush();

        return $response;
    }

    /**
     * @param  array<int>|null  $ids
     * @return array<string, mixed>
     */
    private function receiveAll(?array $ids, ?string $category = null): array
    {
        $response = app(ReceiveAllUseCase::class)->handle($this->sysPlayerId, $ids, $category)->toArray();
        $this->flush();

        return $response;
    }

    /** @return array<string, mixed> */
    private function list(): array
    {
        $response = app(ListUseCase::class)->handle($this->sysPlayerId)->toArray();
        $this->queryManager->clear();

        return $response;
    }

    private function flush(): void
    {
        $this->queryManager->execAllQuery();
        $this->queryManager->clear();
    }

    private function throwingItemGranter(): ItemGranterInterface
    {
        return new class implements ItemGranterInterface
        {
            public function grantItem(int $sysPlayerId, string $mstItemId, int $amount, ?string $expireAt = null): void
            {
                throw new \RuntimeException('付与に失敗した');
            }
        };
    }

    private function isMailboxForUpdateSelect(string $sql): bool
    {
        $sql = strtolower($sql);

        return str_starts_with($sql, 'select') && str_contains($sql, 'trx_mailbox') && str_contains($sql, 'for update');
    }

    private function findWalletAmount(string $mstItemId): int
    {
        $row = DB::connection($this->playerConnection($this->sysPlayerId))
            ->table('trx_wallet')
            ->where('sys_player_id', $this->sysPlayerId)
            ->where('mst_item_id', $mstItemId)
            ->first();

        return $row ? (int) $row->free_amount + (int) $row->paid_amount : 0;
    }

    private function findMailbox(int $id): object
    {
        $row = DB::connection($this->playerConnection($this->sysPlayerId))
            ->table('trx_mailbox')->where('id', $id)->first();

        $this->assertNotNull($row);

        return $row;
    }

    /**
     * 別のプレイヤーのメール（同じシャードの行）を 1 通作る
     */
    private function makeMailboxOfOtherPlayer(): TrxMailbox
    {
        $connection = $this->playerConnection($this->sysPlayerId);

        return _BaseModel::allowDirectWrites(function () use ($connection) {
            $mailbox = new TrxMailbox([
                'sys_player_id' => $this->sysPlayerId + 100000,
                'mst_mailbox_id' => self::MST_MAILBOX_ID,
                'is_opened' => false,
                'is_received' => false,
                'is_delete' => false,
                'is_protected' => false,
                'expires_at' => '2026-04-14 12:00:00',
            ]);
            $mailbox->setConnection($connection);
            $mailbox->save();

            return $mailbox;
        });
    }

    private function makeMailbox(
        bool $isReceived = false,
        bool $isDelete = false,
        ?string $expiresAt = '2026-04-14 12:00:00',
        string $mstMailboxId = self::MST_MAILBOX_ID,
    ): TrxMailbox {
        $connection = $this->playerConnection($this->sysPlayerId);

        return _BaseModel::allowDirectWrites(function () use ($isReceived, $isDelete, $expiresAt, $mstMailboxId, $connection) {
            $mailbox = new TrxMailbox([
                'sys_player_id' => $this->sysPlayerId,
                'mst_mailbox_id' => $mstMailboxId,
                'is_opened' => false,
                'is_received' => $isReceived,
                'is_delete' => $isDelete,
                'is_protected' => false,
                'expires_at' => $expiresAt,
            ]);
            $mailbox->setConnection($connection);
            $mailbox->save();

            return $mailbox;
        });
    }

    private function makeMstMailbox(string $id, string $category = 'system'): void
    {
        DB::connection('master')->table('mst_mailbox')->insert([
            'id' => $id,
            'mst_message_id' => 'message_test_001',
            'category' => $category,
            'priority' => 'normal',
            'sender_type' => 'system',
            'expires_in_days' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->refreshMstCache();
    }

    private function makeContent(
        string $contentType,
        string $contentMstId,
        int $contentQuantity,
        int $amount,
        string $mstMailboxId = self::MST_MAILBOX_ID,
    ): void {
        DB::connection('master')->table('mst_mailbox_content')->insert([
            'id' => MstMailboxContent::makeId($mstMailboxId, $contentType, $contentMstId),
            'mst_mailbox_id' => $mstMailboxId,
            'content_type' => $contentType,
            'content_mst_id' => $contentMstId,
            'content_quantity' => $contentQuantity,
            'amount' => $amount,
            'is_highlight' => false,
            'sort_desc' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->refreshMstCache();
    }

    private function cleanUpMaster(): void
    {
        $mstMailboxIds = [
            self::MST_MAILBOX_ID,
            self::MST_MAILBOX_ID_EMPTY,
            self::MST_MAILBOX_ID_CUSTOM,
            self::MST_MAILBOX_ID_CUSTOM_BATTLE,
        ];

        DB::connection('master')->table('mst_mailbox_content')
            ->whereIn('mst_mailbox_id', $mstMailboxIds)->delete();
        DB::connection('master')->table('mst_mailbox')
            ->whereIn('id', $mstMailboxIds)->delete();
        DB::connection('master')->table('mst_item')->where('id', 'item_mail_fix')->delete();
        $this->refreshMstCache();
    }
}
