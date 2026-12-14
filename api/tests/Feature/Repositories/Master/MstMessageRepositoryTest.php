<?php

namespace Tests\Feature\Repositories\Master;

use App\Persistence\ApiSession;
use App\Repositories\Master\MstMessageRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * MstMessageRepository のテスト
 *
 * mst_message と mst_message__l10n を JOIN して読み、言語ごとのキーでキャッシュする
 * （設計: docs/design/free-diamond-item/db.md 10.7 節）。
 */
class MstMessageRepositoryTest extends TestCase
{
    use RefreshMultipleDatabases;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Cache::store('redis')->flush();
        // 既定言語は ja。前のテストの言語を持ち越さない
        ApiSession::setLanguage('ja');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        Cache::store('redis')->flush();

        parent::tearDown();
    }

    #[Test]
    public function リクエストの言語のタイトルと本文を読む(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名', '本文'], 'en' => ['Title', 'Body']]);

        ApiSession::setLanguage('en');
        $message = (new MstMessageRepository)->selectById('msg_a');

        $this->assertNotNull($message);
        $this->assertSame('Title', $message->getTitle());
        $this->assertSame('Body', $message->getBody());
    }

    #[Test]
    public function 言語ごとに別の文言を読み分ける(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名', '本文'], 'en' => ['Title', 'Body']]);
        $repository = new MstMessageRepository;

        // 同じインスタンスで言語が変わっても、前の言語のメモリを使い回さない
        ApiSession::setLanguage('ja');
        $this->assertSame('題名', $repository->selectById('msg_a')?->getTitle());

        ApiSession::setLanguage('en');
        $this->assertSame('Title', $repository->selectById('msg_a')?->getTitle());
    }

    #[Test]
    public function 該当言語の行が無ければ既定言語の行で埋める(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名', '本文']]);

        ApiSession::setLanguage('en');
        $message = (new MstMessageRepository)->selectById('msg_a');

        // title と body は同じ行（既定言語）から取る
        $this->assertSame('題名', $message?->getTitle());
        $this->assertSame('本文', $message?->getBody());
    }

    #[Test]
    public function 該当言語の行があるメッセージだけ既定言語に落ちない(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名A', '本文A'], 'en' => ['Title A', 'Body A']]);
        $this->makeMessage('msg_b', ['ja' => ['題名B', '本文B']]);

        ApiSession::setLanguage('en');
        $repository = new MstMessageRepository;

        $this->assertSame('Title A', $repository->selectById('msg_a')?->getTitle());
        $this->assertSame('題名B', $repository->selectById('msg_b')?->getTitle());
    }

    #[Test]
    public function l10nの行が1つも無いメッセージは空文字になる(): void
    {
        $this->makeMessage('msg_a', []);

        $this->assertSame('', (new MstMessageRepository)->selectById('msg_a')?->getTitle());
    }

    #[Test]
    public function キャッシュのキーに言語が入る(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名', '本文'], 'en' => ['Title', 'Body']]);
        $database = DB::connection('master')->getDatabaseName();

        ApiSession::setLanguage('en');
        (new MstMessageRepository)->queryOrMemory();

        $store = Cache::store('redis');
        $this->assertTrue($store->has("mst:{$database}:mst_message:en:all"));
        $this->assertFalse($store->has("mst:{$database}:mst_message:ja:all"));
        $this->assertFalse($store->has("mst:{$database}:mst_message:all"));
    }

    #[Test]
    public function clear_cacheは全サポート言語のキーを消す(): void
    {
        $this->makeMessage('msg_a', ['ja' => ['題名', '本文'], 'en' => ['Title', 'Body']]);
        $database = DB::connection('master')->getDatabaseName();
        $repository = new MstMessageRepository;
        $store = Cache::store('redis');

        // 現在の言語以外のキーも消えることを見るため、各言語のキーを先に置く
        foreach ((array) config('language.supported') as $language) {
            $store->put("mst:{$database}:mst_message:{$language}:all", [], 60);
        }
        ApiSession::setLanguage('en');
        $repository->queryOrMemory();

        $repository->clearCache();

        foreach ((array) config('language.supported') as $language) {
            $this->assertFalse($store->has("mst:{$database}:mst_message:{$language}:all"), "{$language} のキーが残っている");
        }
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $l10nByLanguage  言語 => [title, body]
     */
    private function makeMessage(string $id, array $l10nByLanguage): void
    {
        DB::connection('master')->table('mst_message')->insert(['id' => $id]);

        foreach ($l10nByLanguage as $language => [$title, $body]) {
            DB::connection('master')->table('mst_message__l10n')->insert([
                'mst_message_id' => $id, 'language' => $language, 'title' => $title, 'body' => $body,
            ]);
        }
    }

    private function cleanUp(): void
    {
        DB::connection('master')->table('mst_message__l10n')->where('mst_message_id', 'like', 'msg\\_%')->delete();
        DB::connection('master')->table('mst_message')->where('id', 'like', 'msg\\_%')->delete();
    }
}
