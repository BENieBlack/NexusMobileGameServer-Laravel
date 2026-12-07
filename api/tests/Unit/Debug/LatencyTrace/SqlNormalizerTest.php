<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\SqlNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SqlNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sqls(): array
    {
        return [
            '?のバインドと識別子は残す' => [
                'select * from `trx_unit` where `sys_player_id` = ? and `id` in (?, ?)',
                'select * from `trx_unit` where `sys_player_id` = ? and `id` in (?, ?)',
            ],
            'DB::raw で数値が直書きされた更新' => [
                'update `trx_x` set `current_progress` = current_progress + 12345 where `id` = ?',
                'update `trx_x` set `current_progress` = current_progress + ? where `id` = ?',
            ],
            '文字列の直書き' => [
                "select * from `sys_player` where `name` = 'secret-xyz' and x = \"also-secret\"",
                'select * from `sys_player` where `name` = ? and x = ?',
            ],
            'エスケープされた引用符' => [
                "select 'it''s secret' as a, 'back\\'slash' as b",
                'select ? as a, ? as b',
            ],
            '小数と limit' => [
                'select * from `t` where `rate` > 0.25 limit 10 offset 20',
                'select * from `t` where `rate` > ? limit ? offset ?',
            ],
            '識別子の中の数字は残す' => [
                'select `col1`, shard1.`trx_x2` from `shard1`.`trx_x2` where utf8mb4 = 1',
                'select `col1`, shard1.`trx_x2` from `shard1`.`trx_x2` where utf8mb4 = ?',
            ],
            'バッククォートの中の引用符' => [
                "select `it's` from t where a = 'x'",
                "select `it's` from t where a = ?",
            ],
            '16進' => [
                'select * from t where a = 0xDEADBEEF',
                'select * from t where a = ?',
            ],
        ];
    }

    #[Test]
    #[DataProvider('sqls')]
    public function リテラルは疑問符になる(string $sql, string $expected): void
    {
        $this->assertSame($expected, (new SqlNormalizer)->normalize($sql));
    }

    #[Test]
    public function 不正な文字列でも中身を出さない(): void
    {
        $result = (new SqlNormalizer)->normalize("select '\xB1\x31' as a");

        $this->assertStringNotContainsString("\xB1", $result);
    }
}
