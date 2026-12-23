<?php

namespace Tests\Feature\Information;

use App\Domain\Information\Constants\InformationCategory;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * POST /api/information/list のテスト（設計: docs/design/information/api.md・db.md）
 */
class InformationListEndpointTest extends TestCase
{
    use InformationTestHelpers;
    use RefreshMultipleDatabases;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        // トークンは発行時刻（nbf）以降でしか通らない。ユーザー登録より前に時刻を決める
        ClockUtility::setNow(self::NOW);
        ['token' => $this->token] = $this->signUpPlayer();
        $this->clearInformation();
        // 公開判定は ApiSession::getNow()（リクエスト開始時の ClockUtility::now()）。デバッグ時刻に従うことの確認も兼ねる
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listInformation(): array
    {
        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/information/list');
        $response->assertOk();

        return $response->json('information_list');
    }

    #[Test]
    public function 公開開始ちょうどは公開で_1秒前は非公開(): void
    {
        $this->insertInformation('開始ちょうど', startAt: self::NOW);
        $this->insertInformation('開始の1秒前', startAt: '2026-12-05 12:00:01');

        $this->assertSame(['開始ちょうど'], $this->titles($this->listInformation()));
    }

    #[Test]
    public function 公開終了ちょうどは非公開で_1秒前は公開_nullは無期限で公開(): void
    {
        $this->insertInformation('終了ちょうど', endAt: self::NOW);
        $this->insertInformation('終了の1秒前', endAt: '2026-12-05 12:00:01');
        $this->insertInformation('無期限', endAt: null);

        $titles = $this->titles($this->listInformation());

        $this->assertEqualsCanonicalizing(['終了の1秒前', '無期限'], $titles);
    }

    #[Test]
    public function カテゴリごとに上位10件だけ出て_他のカテゴリに影響しない(): void
    {
        // 4 カテゴリすべてに公開中を 12 件ずつ入れる。display_order は 12〜1（01 が最も高い）
        foreach (InformationCategory::cases() as $category) {
            for ($i = 1; $i <= 12; $i++) {
                $this->insertInformation(sprintf('%s %02d', $category->value, $i), $category, 13 - $i);
            }
        }
        // event だけ 2 件足す。他のカテゴリの 10 件は変わらない
        $this->insertInformation('event 13', InformationCategory::EVENT, 0);
        $this->insertInformation('event 14', InformationCategory::EVENT, -5);

        $list = $this->listInformation();

        $this->assertCount(40, $list);
        foreach (InformationCategory::cases() as $category) {
            $inCategory = array_values(array_filter($list, fn (array $row) => $row['category'] === $category->value));
            $this->assertCount(10, $inCategory, $category->value.' は最大 10 件');
            $orders = array_column($inCategory, 'display_order');
            $this->assertSame(range(12, 3), $orders, $category->value.' は display_order の上位 10 件（12〜3）');
        }
        $this->assertNotContains('event 11', $this->titles($list));
        $this->assertNotContains('event 13', $this->titles($list));
    }

    #[Test]
    public function 公開前や公開終了の行は上限の件数に数えない(): void
    {
        // 公開中 10 件に、display_order がより高い公開前・公開終了の行を混ぜても、公開中 10 件が全部出る
        for ($i = 1; $i <= 10; $i++) {
            $this->insertInformation(sprintf('公開中 %02d', $i), InformationCategory::EVENT, $i);
        }
        $this->insertInformation('公開前', InformationCategory::EVENT, 999, startAt: '2099-01-01 00:00:00');
        $this->insertInformation('公開終了', InformationCategory::EVENT, 999, endAt: '2026-01-02 00:00:00');

        $this->assertCount(10, $this->listInformation());
    }

    #[Test]
    public function 並びはdisplay_order降順_start_at降順_id降順で_カテゴリをまたいで並べ直す(): void
    {
        $a = $this->insertInformation('A order10 古い', InformationCategory::EVENT, 10, '2026-01-01 00:00:00');
        $b = $this->insertInformation('B order10 新しい', InformationCategory::MAINTENANCE, 10, '2026-06-01 00:00:00');
        $c = $this->insertInformation('C order10 同時刻 id小', InformationCategory::BUG, 10, '2026-03-01 00:00:00');
        $d = $this->insertInformation('D order10 同時刻 id大', InformationCategory::BUG, 10, '2026-03-01 00:00:00');
        $this->insertInformation('E order99', InformationCategory::IMPORTANT, 99);
        $this->insertInformation('F order-1 負の値', InformationCategory::IMPORTANT, -1);
        $this->assertLessThan($d, $c);
        $this->assertGreaterThan($a, $b);

        $this->assertSame(
            ['E order99', 'B order10 新しい', 'D order10 同時刻 id大', 'C order10 同時刻 id小', 'A order10 古い', 'F order-1 負の値'],
            $this->titles($this->listInformation()),
        );
    }

    #[Test]
    public function enumにないカテゴリの行は出ず_エラーにもならない(): void
    {
        $this->insertInformation('綴りの誤り', 'importnat');
        $this->insertInformation('正しい', InformationCategory::IMPORTANT);

        $this->assertSame(['正しい'], $this->titles($this->listInformation()));
    }

    #[Test]
    public function 廃止したgachaカテゴリで入った過去の行は出ない(): void
    {
        // 廃止前に gacha で登録された行が DB に残っていても、enum にないので一覧に出ない（エラーにもならない）
        $this->insertInformation('過去のガチャ', 'gacha', 999);
        $this->insertInformation('正しい', InformationCategory::EVENT);

        $this->assertNull(InformationCategory::tryFrom('gacha'));
        $this->assertSame(['正しい'], $this->titles($this->listInformation()));
    }

    #[Test]
    public function 公開中が0件のときは空の配列で返る(): void
    {
        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/information/list');

        $response->assertOk();
        $this->assertSame([], $response->json('information_list'));
        // JSON でも [] （オブジェクト {} や null ではない）
        $this->assertSame('{"information_list":[]}', $response->getContent());
    }

    #[Test]
    public function 認証なしは401(): void
    {
        $this->postJson('/api/information/list')->assertStatus(401);
    }

    #[Test]
    public function 応答のキー_型_nullが設計どおりで_本文は含まれない(): void
    {
        $withEnd = $this->insertInformation('期限あり', InformationCategory::EVENT, 5, '2026-11-20 03:00:00', '2099-01-01 00:00:00', 'https://cdn.example.invalid/x.html');
        $noEnd = $this->insertInformation('期限なし', InformationCategory::EVENT, 4, '2026-11-20 03:00:00', null);

        $list = $this->listInformation();

        $this->assertSame([
            'sys_information_id' => $withEnd,
            'title' => '期限あり',
            'category' => 'event',
            'url' => 'https://cdn.example.invalid/x.html',
            'display_order' => 5,
            'start_at' => '2026-11-20 03:00:00',
            'end_at' => '2099-01-01 00:00:00',
        ], $list[0]);
        $this->assertSame($noEnd, $list[1]['sys_information_id']);
        $this->assertNull($list[1]['end_at']);
        $this->assertSame('/information/rec-sample-information-1.html', $list[1]['url']);
        foreach ($list as $row) {
            $this->assertArrayNotHasKey('body', $row);
            $this->assertArrayNotHasKey('created_at', $row);
            $this->assertArrayNotHasKey('updated_at', $row);
        }
    }

    #[Test]
    public function キャッシュを通さず_行を更新した直後の一覧に反映される(): void
    {
        $id = $this->insertInformation('取り下げる');
        $this->assertCount(1, $this->listInformation());

        DB::connection('system')->table('sys_information')->where('id', $id)->update(['end_at' => '2026-12-05 11:59:59']);

        $this->assertSame([], $this->listInformation());
    }

    #[Test]
    public function 冪等キーなしは毎回読み_同じキーを付けると保存済みの古い応答が返る(): void
    {
        $this->insertInformation('最初');
        $headers = $this->authHeaders($this->token);

        // キーなし: 毎回 DB から読む
        $this->withHeaders($headers)->postJson('/api/information/list')->assertOk();
        $this->insertInformation('追加');
        $this->assertCount(2, $this->listInformation());

        // キーあり: 2 回目は保存済みの応答（クライアントはキーを付けてはならない根拠）
        $keyed = $headers + ['X-Unique-Request-Identifier' => 'information-test-'.uniqid()];
        $first = $this->withHeaders($keyed)->postJson('/api/information/list');
        $first->assertOk();
        $this->insertInformation('さらに追加');
        $second = $this->withHeaders($keyed)->postJson('/api/information/list');
        $second->assertOk();
        $second->assertHeader('X-Idempotency-Cache', 'HIT');
        $this->assertCount(2, $second->json('information_list'));
    }

    #[Test]
    public function 入力は検証せず_余計なキーを送られても無視する(): void
    {
        $this->insertInformation('一件');

        $response = $this->withHeaders($this->authHeaders($this->token))
            ->postJson('/api/information/list', ['category' => 'event', 'limit' => 1]);

        $response->assertOk();
        $this->assertCount(1, $response->json('information_list'));
    }
}
