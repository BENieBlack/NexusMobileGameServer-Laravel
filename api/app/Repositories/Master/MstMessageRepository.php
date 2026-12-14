<?php

namespace App\Repositories\Master;

use App\Models\Master\MstMessage;
use App\Persistence\ApiSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Nexus\Core\Support\CustomCollection;

/**
 * MstMessageRepository
 *
 * mst_message を、mst_message__l10n と JOIN して読み、親と一緒にキャッシュする。
 * l10n は L10n モデルを持たない方式（設計: docs/design/free-diamond-item/db.md 10.7 節）。
 *
 * - 読むのはリクエストの言語（ApiSession::getLanguage()）の行だけ。該当言語の行が無いときは
 *   既定言語（config('language.default')）の行で埋める。1 回の SELECT で済ませる
 * - タイトルと本文は属性 `l10n_title` / `l10n_body`（実在するカラムではない）に載せ、
 *   MstMessage::getTitle() / getBody() で読む
 * - キャッシュのキーに言語を含める: `mst:{DB名}:mst_message:{language}:all`
 *
 * @extends _BaseMstRepository<MstMessage>
 */
class MstMessageRepository extends _BaseMstRepository
{
    protected string $modelClass = MstMessage::class;

    /**
     * メモリ（$models）に載せている言語。言語が変わったらメモリを読み直す
     */
    private ?string $loadedLanguage = null;

    /**
     * 言語が変わっていたら、メモリに持っている別の言語の結果を捨ててから読む
     *
     * @return CustomCollection<int|string, MstMessage>
     */
    public function queryOrMemory(): CustomCollection
    {
        $language = ApiSession::getLanguage();

        if ($this->loadedLanguage !== $language) {
            $this->models = null;
            $this->loadedLanguage = $language;
        }

        return parent::queryOrMemory();
    }

    /**
     * mst_message と mst_message__l10n を JOIN して全行を読む
     *
     * 該当言語の行（l10n_req）を優先し、無ければ既定言語の行（l10n_def）を使う。
     * title と body は同じ行から取る（片方だけ別言語になるのを避ける）。
     *
     * 注意: l10n_title / l10n_body はモデルの属性として載るので toArray() / toResponseArray() にも出るが、
     * レスポンスには使わない（API の応答の文言は MailboxMessageService が getTitle() / getBody() から作る）。
     *
     * @return iterable<MstMessage>
     */
    protected function loadAllRecords(): iterable
    {
        $language = ApiSession::getLanguage();
        $defaultLanguage = (string) config('language.default');

        /** @var Builder<MstMessage> $query */
        $query = $this->modelClass::query();

        return $query
            ->leftJoin('mst_message__l10n as l10n_req', function (JoinClause $join) use ($language) {
                $join->on('l10n_req.mst_message_id', '=', 'mst_message.id')
                    ->where('l10n_req.language', '=', $language);
            })
            ->leftJoin('mst_message__l10n as l10n_def', function (JoinClause $join) use ($defaultLanguage) {
                $join->on('l10n_def.mst_message_id', '=', 'mst_message.id')
                    ->where('l10n_def.language', '=', $defaultLanguage);
            })
            ->select('mst_message.*')
            ->selectRaw('CASE WHEN l10n_req.mst_message_id IS NOT NULL THEN l10n_req.title ELSE l10n_def.title END AS l10n_title')
            ->selectRaw('CASE WHEN l10n_req.mst_message_id IS NOT NULL THEN l10n_req.body ELSE l10n_def.body END AS l10n_body')
            ->get();
    }

    /**
     * `mst:{DB名}:{テーブル名}:{言語}:all`
     */
    protected function buildCacheKey(string $tableName): string
    {
        return $this->buildLanguageCacheKey($tableName, ApiSession::getLanguage());
    }

    /**
     * 全サポート言語のキーを消す（別言語のキーが古いまま残る取りこぼしを避ける）
     *
     * @return list<string>
     */
    protected function cacheKeysToClear(string $tableName): array
    {
        /** @var list<string> $languages */
        $languages = array_values((array) config('language.supported'));

        return array_map(
            fn (string $language): string => $this->buildLanguageCacheKey($tableName, $language),
            $languages
        );
    }

    private function buildLanguageCacheKey(string $tableName, string $language): string
    {
        $databaseName = DB::connection($this->connection)->getDatabaseName();

        return "{$this->cachePrefix}:{$databaseName}:{$tableName}:{$language}:all";
    }
}
