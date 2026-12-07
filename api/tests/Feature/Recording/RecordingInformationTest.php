<?php

namespace Tests\Feature\Recording;

use App\Domain\Information\Contracts\InformationListInterface;
use Database\Seeders\Recording\RecordingScenarioSeeder;
use Database\Seeders\Recording\RecordingSeeder;
use Database\Seeders\Recording\Scenarios\RecordingInformationAddSeeder;
use Database\Seeders\Recording\Scenarios\RecordingInformationSampleSeeder;
use Database\Seeders\Recording\Scenarios\RecordingInformationSeeder;
use Database\Seeders\Recording\Scenarios\RecordingResetSeeder;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Utilities\ClockUtility;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Information\InformationTestHelpers;

/**
 * RecordingInformationSeeder・RecordingInformationAddSeeder（お知らせの確認・撮影用）のテスト。
 * 設計: docs/design/information/db.md 10 節。行と本文の対応・並びは Recording/README.md の「お知らせ」
 */
class RecordingInformationTest extends RecordingTestCase
{
    use InformationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        // テスト用 DB に残っている行があっても、一覧の期待が崩れないようにする（テストの終わりに巻き戻る）
        $this->clearInformation();
    }

    private function countMarked(): int
    {
        return DB::connection('system')->table('sys_information')->where('title', 'like', '[REC]%')->count();
    }

    /**
     * 現在の公開中の一覧（Contract と同じ読み取り）のタイトル
     *
     * @return list<string>
     */
    private function publishedTitles(): array
    {
        return array_map(
            fn ($row) => $row->getTitle(),
            app(InformationListInterface::class)->findPublishedList(ClockUtility::nowToString()),
        );
    }

    #[Test]
    public function 二回流しても18行のままでidは変わらない(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);
        $first = DB::connection('system')->table('sys_information')->orderBy('id')->pluck('title', 'id')->all();
        $this->runSeeder(RecordingInformationSeeder::class);
        $second = DB::connection('system')->table('sys_information')->orderBy('id')->pluck('title', 'id')->all();

        $this->assertCount(18, $first);
        $this->assertSame($first, $second);
        $this->assertSame(18, $this->countMarked());
    }

    #[Test]
    public function 一覧に出るのは14件で_上限超過の2件と公開前と公開終了は出ない(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);

        $titles = $this->publishedTitles();

        $this->assertCount(14, $titles);
        $this->assertNotContains('[REC] イベント 11', $titles);
        $this->assertNotContains('[REC] イベント 12', $titles);
        $this->assertNotContains('[REC] 重要なお知らせ（公開前）', $titles);
        $this->assertNotContains('[REC] メンテナンスのお知らせ（公開終了）', $titles);
        // event は 01〜10 の 10 件、他のカテゴリは全部出る
        $events = array_filter($titles, fn (string $t) => str_starts_with($t, '[REC] イベント'));
        $this->assertCount(10, $events);
    }

    #[Test]
    public function 全体の並びは設計の表のとおり(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);

        $this->assertSame([
            '[REC] 重要なお知らせ 1（長い本文）',
            '[REC] 重要なお知らせ 2',
            '[REC] イベント 01',
            '[REC] イベント 02',
            '[REC] メンテナンスのお知らせ',
            '[REC] イベント 03',
            '[REC] イベント 04',
            '[REC] イベント 05',
            '[REC] イベント 06',
            '[REC] イベント 07',
            '[REC] イベント 08',
            '[REC] イベント 09',
            '[REC] 不具合のお詫び',
            '[REC] イベント 10',
        ], $this->publishedTitles());
    }

    #[Test]
    public function 全カテゴリが出て_無期限と絶対urlを1行ずつ含む(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);

        $rows = DB::connection('system')->table('sys_information')->where('title', 'like', '[REC]%')->get();

        $this->assertEqualsCanonicalizing(
            ['important', 'event', 'maintenance', 'bug'],
            $rows->pluck('category')->unique()->values()->all(),
        );
        $this->assertTrue($rows->contains(fn ($r) => $r->category === 'important' && $r->end_at === null));
        $absolute = $rows->filter(fn ($r) => preg_match('#^https?://#', $r->url) === 1);
        $this->assertCount(1, $absolute);
        $this->assertSame('maintenance', $absolute->first()->category);
        // 解決できないホスト（予約済みの .invalid）
        $this->assertSame('rec-sample.invalid', parse_url($absolute->first()->url, PHP_URL_HOST));
    }

    #[Test]
    public function 相対のurlは_public_informationに実在し_許可された形式である(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);

        $urls = DB::connection('system')->table('sys_information')->where('title', 'like', '[REC]%')->pluck('url');

        foreach ($urls as $url) {
            if (preg_match('#^https?://#', (string) $url) === 1) {
                continue;
            }
            $this->assertMatchesRegularExpression('#^/information/rec-sample-information-[0-9]+\.html$#', (string) $url);
            $this->assertFileExists(public_path((string) $url));
        }
        // 3 種類の本文がすべて使われている
        $this->assertSame(
            [
                RecordingInformationSeeder::BODY_STANDARD,
                RecordingInformationSeeder::BODY_LONG,
                RecordingInformationSeeder::BODY_LINKS,
            ],
            collect([RecordingInformationSeeder::BODY_STANDARD, RecordingInformationSeeder::BODY_LONG, RecordingInformationSeeder::BODY_LINKS])
                ->filter(fn (string $body) => $urls->contains($body))->values()->all(),
        );
    }

    #[Test]
    public function 録画用の行だけを触り_他の行は消さない(): void
    {
        $other = $this->insertInformation('運営のお知らせ（目印なし）');

        $this->runSeeder(RecordingInformationSeeder::class);
        $this->runSeeder(RecordingResetSeeder::class);

        $this->assertSame(0, $this->countMarked());
        $this->assertSame(1, DB::connection('system')->table('sys_information')->where('id', $other)->count());
    }

    #[Test]
    public function ログイン後に公開する1行を足し_何度流しても1行でresetで消える(): void
    {
        $this->runSeeder(RecordingInformationSeeder::class);
        $before = $this->publishedTitles();
        $this->assertNotContains(RecordingInformationAddSeeder::TITLE, $before);

        $this->runSeeder(RecordingInformationAddSeeder::class);
        $id = DB::connection('system')->table('sys_information')->where('title', RecordingInformationAddSeeder::TITLE)->value('id');
        $this->runSeeder(RecordingInformationAddSeeder::class);

        $this->assertSame(19, $this->countMarked());
        $this->assertSame($id, DB::connection('system')->table('sys_information')->where('title', RecordingInformationAddSeeder::TITLE)->value('id'));
        // 先頭に出る（display_order 200）。他の 14 件は変わらない
        $after = $this->publishedTitles();
        $this->assertSame(RecordingInformationAddSeeder::TITLE, $after[0]);
        $this->assertSame($before, array_slice($after, 1));

        $this->runSeeder(RecordingResetSeeder::class);
        $this->assertSame(0, $this->countMarked());
    }

    #[Test]
    public function 既定のmake_seed_recordingには入らない(): void
    {
        $this->assertNotContains(RecordingInformationSeeder::class, RecordingSeeder::defaultScenarios());
        $this->assertNotContains(RecordingInformationAddSeeder::class, RecordingSeeder::defaultScenarios());
    }

    #[Test]
    public function 本番相当の環境では流れない(): void
    {
        $this->app->instance('env', 'production');

        foreach ([RecordingInformationSeeder::class, RecordingInformationAddSeeder::class] as $seeder) {
            try {
                $this->app->make($seeder)->run();
                $this->fail('本番相当の環境で動いた');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('production', $e->getMessage());
            }
        }
        $this->assertSame(0, $this->countMarked());
    }

    #[Test]
    public function マーカーの定数は録画用の接頭辞(): void
    {
        $this->assertSame('[REC]', RecordingScenarioSeeder::INFORMATION_TITLE_PREFIX);
    }

    #[Test]
    public function サンプルは4カテゴリが1件ずつ公開され_二回流しても4行でリセットで消える(): void
    {
        $this->runSeeder(RecordingInformationSampleSeeder::class);
        $first = DB::connection('system')->table('sys_information')->orderBy('id')->pluck('title', 'id')->all();
        $this->runSeeder(RecordingInformationSampleSeeder::class);
        $second = DB::connection('system')->table('sys_information')->orderBy('id')->pluck('title', 'id')->all();

        $this->assertCount(4, $first);
        $this->assertSame($first, $second);
        $categories = DB::connection('system')->table('sys_information')->pluck('category')->sort()->values()->all();
        $this->assertSame(['bug', 'event', 'important', 'maintenance'], $categories);
        foreach (RecordingInformationSampleSeeder::rows() as $row) {
            $this->assertFileExists(public_path($row['url']));
        }

        $this->assertNotContains(RecordingInformationSampleSeeder::class, RecordingSeeder::defaultScenarios());

        $this->runSeeder(RecordingResetSeeder::class);
        $this->assertSame(0, DB::connection('system')->table('sys_information')->count());
    }
}
