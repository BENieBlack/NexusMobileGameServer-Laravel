<?php

namespace Tests\Feature\Recording;

use Database\Seeders\Recording\RecordingScenarioSeeder;
use Database\Seeders\Recording\RecordingSeeder;
use Database\Seeders\Recording\Scenarios\RecordingAgreementSeeder;
use Database\Seeders\Recording\Scenarios\RecordingInformationResetSeeder;
use Database\Seeders\Recording\Scenarios\RecordingInformationSeeder;
use Database\Seeders\Recording\Scenarios\RecordingLoginBonusDisabledSeeder;
use Database\Seeders\Recording\Scenarios\RecordingLoginBonusSeeder;
use Database\Seeders\Recording\Scenarios\RecordingMailboxResetSeeder;
use Database\Seeders\Recording\Scenarios\RecordingMailboxSeeder;
use Database\Seeders\Recording\Scenarios\RecordingMaintenanceOnSeeder;
use Database\Seeders\Recording\Scenarios\RecordingNotificationResetSeeder;
use Database\Seeders\Recording\Scenarios\RecordingResetSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Models\Master\_BaseMst;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Information\InformationTestHelpers;

/**
 * 種別ごとのリセット（RecordingNotificationResetSeeder・RecordingMailboxResetSeeder・RecordingInformationResetSeeder）のテスト。
 *
 * 確かめること: 対象の種別のマーカー付きの行だけが消え、他の種別・マーカーの無い行は残ること。
 * 全シャードから消えること。冪等であること。環境ガードが効くこと。
 * テストは既定のトランザクションで包まれ、終わると巻き戻る。件数は「マーカー付きの行」で見る。
 */
class RecordingResetByKindTest extends RecordingTestCase
{
    use InformationTestHelpers;

    /** シャードに依存しないよう、実在しないプレイヤー ID を直接使う（trx にプレイヤーへの外部キーは無い） */
    private const PLAYER_ID = 990000001;

    /** @return list<string> 全シャードの接続名 */
    private function shardConnections(): array
    {
        return DB::connection('system')->table('sys_sharding_node')->pluck('node_no')
            ->map(fn ($nodeNo) => 'shard'.$nodeNo)->all();
    }

    /** 全シャードに、録画用（[REC]）と録画用でない通知を 1 件ずつ入れる */
    private function insertNotifications(): void
    {
        foreach ($this->shardConnections() as $connection) {
            foreach (['[REC] 録画用の通知', '本物の通知'] as $title) {
                DB::connection($connection)->table('trx_notification')->insert([
                    'sys_player_id' => self::PLAYER_ID, 'type' => 'friend_apply_received', 'title' => $title,
                    'body' => '本文', 'payload' => null, 'is_read' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    /** @return array{marked: int, other: int} 全シャードの合計 */
    private function notificationCounts(): array
    {
        $marked = 0;
        $other = 0;
        foreach ($this->shardConnections() as $connection) {
            $query = DB::connection($connection)->table('trx_notification')->where('sys_player_id', self::PLAYER_ID);
            $marked += (clone $query)->where('title', 'like', '[REC]%')->count();
            $other += (clone $query)->where('title', 'not like', '[REC]%')->count();
        }

        return ['marked' => $marked, 'other' => $other];
    }

    /** mst のメール関連テーブルと、それぞれの id 列（接頭辞で絞る列） */
    private const MST_MAIL_TABLES = [
        'mst_message' => 'id',
        'mst_message__l10n' => 'mst_message_id',
        'mst_mailbox' => 'id',
        'mst_mailbox_content' => 'mst_mailbox_id',
    ];

    /** LIKE の `_` をエスケープしないと `rec_mail_` に当たってしまう近い名前（`_` が `X` に変わっただけ） */
    private const DECOY_ID = 'recXmail_x';

    /**
     * 全シャードに、録画用（rec_mail_）と録画用でない受信箱の行を 1 件ずつ入れる（mst は RecordingMailboxSeeder で入れる）。
     * `_` のエスケープの検証用に、`recXmail_x` の行も mst（4 テーブル）と全シャードの trx_mailbox に入れる。
     */
    private function insertMailboxes(): void
    {
        $this->runSeeder(RecordingMailboxSeeder::class);
        $now = now();
        _BaseMst::allowWrites(function () use ($now): void {
            $mst = DB::connection('master');
            $mst->table('mst_message')->insert(['id' => self::DECOY_ID, 'updated_at' => $now]);
            $mst->table('mst_message__l10n')->insert([
                'mst_message_id' => self::DECOY_ID, 'language' => 'ja', 'title' => 't', 'body' => 'b', 'updated_at' => $now,
            ]);
            $mst->table('mst_mailbox')->insert([
                'id' => self::DECOY_ID, 'mst_message_id' => self::DECOY_ID, 'category' => 'system', 'priority' => 'normal',
                'sender_type' => 'system', 'sender_id' => null, 'expires_in_days' => 30, 'is_bulk_distributable' => false,
                'updated_at' => $now,
            ]);
            $mst->table('mst_mailbox_content')->insert([
                'id' => self::DECOY_ID.'_c', 'mst_mailbox_id' => self::DECOY_ID, 'content_type' => 'Item', 'content_mst_id' => 'x',
                'content_option' => null, 'content_quantity' => 1, 'amount' => 1, 'is_highlight' => false, 'sort_desc' => 1,
                'updated_at' => $now,
            ]);
        });
        foreach ($this->shardConnections() as $connection) {
            foreach (['rec_mail_unread', 'other_mail', self::DECOY_ID] as $mstMailboxId) {
                DB::connection($connection)->table('trx_mailbox')->insert([
                    'sys_player_id' => self::PLAYER_ID, 'mst_mailbox_id' => $mstMailboxId, 'expires_at' => null,
                ]);
            }
        }
    }

    /**
     * trx は全シャードの合計（marked: rec_mail_ の行、other: それ以外の行〔近い名前を含む〕）。
     * mst は録画用（rec_mail_）の行の、4 テーブルごとの件数。mstOther は近い名前（recXmail_x）の行の件数。
     *
     * @return array{marked: int, other: int, mst: array<string, int>, mstOther: array<string, int>}
     */
    private function mailboxCounts(): array
    {
        $marked = 0;
        $other = 0;
        foreach ($this->shardConnections() as $connection) {
            $query = DB::connection($connection)->table('trx_mailbox')->where('sys_player_id', self::PLAYER_ID);
            $marked += (clone $query)->where('mst_mailbox_id', 'like', 'rec\\_mail\\_%')->count();
            $other += (clone $query)->where('mst_mailbox_id', 'not like', 'rec\\_mail\\_%')->count();
        }
        $mst = [];
        $mstOther = [];
        foreach (self::MST_MAIL_TABLES as $table => $column) {
            $mst[$table] = DB::connection('master')->table($table)->where($column, 'like', 'rec\\_mail\\_%')->count();
            $mstOther[$table] = DB::connection('master')->table($table)->where($column, self::DECOY_ID)->count();
        }

        return ['marked' => $marked, 'other' => $other, 'mst' => $mst, 'mstOther' => $mstOther];
    }

    private function informationCount(string $prefix): int
    {
        return DB::connection('system')->table('sys_information')->where('title', 'like', $prefix.'%')->count();
    }

    #[Test]
    public function 通知のリセットは全シャードの録画用の通知だけを消し_冪等(): void
    {
        $this->insertNotifications();
        $shards = count($this->shardConnections());
        $this->assertGreaterThan(0, $shards);
        $this->assertSame(['marked' => $shards, 'other' => $shards], $this->notificationCounts());

        // 他の種別（お知らせ・メール・規約）を用意しておき、残ることを確かめる
        $this->runSeeder(RecordingInformationSeeder::class);
        $this->runSeeder(RecordingMailboxSeeder::class);
        $this->runSeeder(RecordingAgreementSeeder::class);
        $information = $this->informationCount('[REC]');
        $mailbox = $this->mailboxCounts();

        $this->runSeeder(RecordingNotificationResetSeeder::class);
        $this->runSeeder(RecordingNotificationResetSeeder::class);

        $this->assertSame(['marked' => 0, 'other' => $shards], $this->notificationCounts());
        $this->assertSame($information, $this->informationCount('[REC]'));
        $this->assertSame($mailbox, $this->mailboxCounts());
        $this->assertSame(3, $this->countAgreements(markedOnly: true));
    }

    #[Test]
    public function メールのリセットはmstと全シャードの録画用のメールだけを消し_冪等(): void
    {
        $this->insertMailboxes();
        $this->insertNotifications();
        $shards = count($this->shardConnections());
        $before = $this->mailboxCounts();
        // 録画用の mst は 4 テーブルとも 1 件以上入っている（件数の固定値は持たず、入った分を基準にする）
        foreach ($before['mst'] as $table => $count) {
            $this->assertGreaterThan(0, $count, $table);
        }
        $this->assertSame(['marked' => $shards, 'other' => $shards * 2], ['marked' => $before['marked'], 'other' => $before['other']]);
        $this->assertSame(1, $before['mstOther']['mst_mailbox']);

        $this->runSeeder(RecordingMailboxResetSeeder::class);
        $this->runSeeder(RecordingMailboxResetSeeder::class);

        // 録画用だけが消え、近い名前（recXmail_x）の行と他のメールは mst・trx とも残る（`_` のエスケープの検証）
        $after = $this->mailboxCounts();
        $this->assertSame(['marked' => 0, 'other' => $shards * 2], ['marked' => $after['marked'], 'other' => $after['other']]);
        $this->assertSame(array_fill_keys(array_keys(self::MST_MAIL_TABLES), 0), $after['mst']);
        $this->assertSame($before['mstOther'], $after['mstOther']);
        $this->assertSame(['marked' => $shards, 'other' => $shards], $this->notificationCounts());
    }

    #[Test]
    public function お知らせのリセットは録画用とサンプルだけを消し_冪等(): void
    {
        $this->clearInformation();
        $other = $this->insertInformation('運営のお知らせ（目印なし）');
        $this->insertInformation('[REC] 録画用');
        $this->insertInformation('[SAMPLE] サンプル');
        $this->insertNotifications();
        $shards = count($this->shardConnections());

        $this->runSeeder(RecordingInformationResetSeeder::class);
        $this->runSeeder(RecordingInformationResetSeeder::class);

        $this->assertSame(0, $this->informationCount('[REC]'));
        $this->assertSame(0, $this->informationCount('[SAMPLE]'));
        $this->assertSame(1, DB::connection('system')->table('sys_information')->where('id', $other)->count());
        $this->assertSame(['marked' => $shards, 'other' => $shards], $this->notificationCounts());
    }

    #[Test]
    public function 種別ごとのリセットはメンテナンスとdaily_loginとキャッシュを変えない(): void
    {
        $this->runSeeder(RecordingLoginBonusSeeder::class);
        $this->runSeeder(RecordingLoginBonusDisabledSeeder::class);
        $this->runSeeder(RecordingMaintenanceOnSeeder::class);
        $redis = Cache::store('redis');
        $redis->put('sys:sys_maintenance:current_maintenance', 'sentinel', 60);
        $maintenance = $this->countMaintenance(markedOnly: true);
        $this->assertSame(1, $maintenance);

        foreach ([RecordingNotificationResetSeeder::class, RecordingMailboxResetSeeder::class, RecordingInformationResetSeeder::class] as $seeder) {
            $this->runSeeder($seeder);
        }

        $this->assertSame($maintenance, $this->countMaintenance(markedOnly: true));
        $this->assertSame(1, DB::connection('system')->table('sys_maintenance')->where('title', 'like', '[REC]%')->where('is_active', true)->count());
        $this->assertFalse((bool) DB::connection('master')->table('mst_login_bonus')->where('id', 'daily_login')->value('is_active'));
        $this->assertSame('sentinel', $redis->get('sys:sys_maintenance:current_maintenance'));
        $redis->forget('sys:sys_maintenance:current_maintenance');
    }

    #[Test]
    public function 全部まとめてのリセットは3種別とも消す(): void
    {
        $this->insertNotifications();
        $this->insertMailboxes();
        $this->insertInformation('[REC] 録画用');

        $this->runSeeder(RecordingResetSeeder::class);

        $shards = count($this->shardConnections());
        $this->assertSame(['marked' => 0, 'other' => $shards], $this->notificationCounts());
        $this->assertSame(array_fill_keys(array_keys(self::MST_MAIL_TABLES), 0), $this->mailboxCounts()['mst']);
        $this->assertSame(0, $this->informationCount('[REC]'));
    }

    #[Test]
    public function 許可されていない環境では種別ごとのリセットも例外で止まり行は残る(): void
    {
        $this->insertNotifications();
        $this->insertMailboxes();
        $this->insertInformation('[REC] 録画用');
        $notifications = $this->notificationCounts();
        $mailboxes = $this->mailboxCounts();

        $this->app->instance('env', 'production');

        foreach ([RecordingNotificationResetSeeder::class, RecordingMailboxResetSeeder::class, RecordingInformationResetSeeder::class] as $seeder) {
            try {
                $this->app->make($seeder)->run();
                $this->fail("{$seeder} が本番相当の環境で動いた");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('production', $e->getMessage());
            }
        }

        $this->assertSame($notifications, $this->notificationCounts());
        $this->assertSame($mailboxes, $this->mailboxCounts());
        $this->assertSame(1, $this->informationCount('[REC]'));
    }

    #[Test]
    public function 既定のシナリオには入らない(): void
    {
        foreach ([RecordingNotificationResetSeeder::class, RecordingMailboxResetSeeder::class, RecordingInformationResetSeeder::class] as $seeder) {
            $this->assertNotContains($seeder, RecordingSeeder::defaultScenarios());
            $this->assertInstanceOf(RecordingScenarioSeeder::class, new $seeder);
        }
    }
}
