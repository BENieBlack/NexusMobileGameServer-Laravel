<?php

namespace App\Services;

use App\Exceptions\MasterDeployRunException;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * 版ごとの mst DB（版の DB・作業用 DB・基底 DB）の命名と、命名に関わる設定の検査（DB には触れない。状態を持たない）
 *
 * 設計: docs/design/master-distribution/db.md 4.1・4.2・4.6
 *
 * - DB 名: 版の DB は `{APP_NAME}-{env}-master-{deploy_key}-{hash の先頭 16 文字}`、作業用 DB は
 *   `{APP_NAME}-{env}-master-work-{UTC の YYYYMMDDHHMMSS}-{ランダム 4 文字}`。基底 DB は `{APP_NAME}-{env}-master`
 * - `MasterVersionDatabase` が `naming` として公開し、呼び出し側が直接使う。`DROP` の保護（`assertOwnName`）の例外は `MasterVersionDatabase` が投げる
 */
class MasterDatabaseNaming
{
    /** DB 名に使う hash の長さ（先頭 16 文字。決定） */
    public const HASH_LENGTH = 16;

    /** `len(APP_NAME) + len(env)` の上限（hash 16 文字が 64 文字の名前に収まる条件。db.md 4.2） */
    public const NAME_BASE_MAX = 28;

    public function appName(): string
    {
        return (string) config('app.name');
    }

    public function env(): string
    {
        return (string) config('app.env');
    }

    /** 基底 DB の期待する名前 `{APP_NAME}-{env}-master` */
    public function expectedBaseDatabase(): string
    {
        return $this->appName().'-'.$this->env().'-master';
    }

    /** tool の `mst` 接続が指す DB（基底 DB） */
    public function baseDatabase(): string
    {
        return (string) config('database.connections.master.database');
    }

    /** 自環境の版の DB・作業用 DB の接頭辞（末尾のハイフンを含む） */
    public function prefix(): string
    {
        return $this->expectedBaseDatabase().'-';
    }

    public function versionName(int $deployKey, string $hash): string
    {
        return $this->prefix().$deployKey.'-'.substr($hash, 0, self::HASH_LENGTH);
    }

    public function workName(?CarbonInterface $now = null): string
    {
        $time = ($now ?? now())->copy()->utc()->format('YmdHis');

        return $this->prefix().'work-'.$time.'-'.Str::lower(Str::random(4));
    }

    /** 自環境の版の DB・作業用 DB の名前か（接頭辞が付き、接頭辞だけ・基底 DB でなく、使える文字だけ。db.md 4.6） */
    public function isOwnName(string $database): bool
    {
        $prefix = $this->prefix();

        return str_starts_with($database, $prefix) && strlen($database) > strlen($prefix)
            && $database !== $this->baseDatabase() && $database !== $this->expectedBaseDatabase()
            && preg_match('/^[A-Za-z0-9_-]+$/D', $database) === 1;
    }

    /**
     * build・import の最初（排他の前）の設定の検査
     *
     * @throws MasterDeployRunException mst_database_name_too_long・base_database_mismatch
     */
    public function assertConfiguration(): void
    {
        $length = strlen($this->appName()) + strlen($this->env());
        if ($length > self::NAME_BASE_MAX) {
            throw new MasterDeployRunException(
                MasterDeployRunException::MST_DATABASE_NAME_TOO_LONG,
                'APP_NAME と APP_ENV の長さの合計が '.self::NAME_BASE_MAX.' 文字を超えています（版の DB の名前が 64 文字に収まりません）: '.$length,
                500,
            );
        }
        if ($this->baseDatabase() !== $this->expectedBaseDatabase()) {
            throw new MasterDeployRunException(
                MasterDeployRunException::BASE_DATABASE_MISMATCH,
                "tool の master 接続の database（{$this->baseDatabase()}）が {APP_NAME}-{APP_ENV}-master（{$this->expectedBaseDatabase()}）と一致しません。api と tool の APP_NAME・APP_ENV・DB_MASTER_DATABASE を揃えてください。",
                500,
            );
        }
    }

    /** 識別子（DB 名・表名・列名）をバッククォートで引用する（中のバッククォートは二重にする） */
    public static function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
