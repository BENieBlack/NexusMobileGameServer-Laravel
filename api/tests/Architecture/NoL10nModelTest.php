<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * アーキテクチャテスト: l10n のモデルを作らない
 *
 * `<親テーブル>__l10n` には Model を持たない。親の Repository が親テーブルと JOIN して読み、
 * 親と一緒にキャッシュする（.claude/database.md「l10n」、設計: docs/design/free-diamond-item/db.md 10.7 節）。
 * `*L10n` のクラスと、親の `l10n()` リレーションが再び現れないようにする。
 */
class NoL10nModelTest extends TestCase
{
    #[Test]
    public function test_app_models_have_no_l10n_class(): void
    {
        $violations = [];

        foreach ($this->modelFiles() as $file) {
            if (str_ends_with(basename($file, '.php'), 'L10n')) {
                $violations[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $violations,
            "App\\Models に *L10n のクラスは作れません:\n".implode("\n", $violations)."\n"
            .'親の Repository で親テーブルと __l10n を JOIN して読んでください（MstMessageRepository が見本）。'
        );
    }

    #[Test]
    public function test_app_models_have_no_l10n_relation(): void
    {
        $violations = [];

        foreach ($this->modelFiles() as $file) {
            if (preg_match('/function\s+l10n\s*\(/', (string) file_get_contents($file)) === 1) {
                $violations[] = basename($file);
            }
        }

        $this->assertSame(
            [],
            $violations,
            "親モデルに l10n() リレーションは作れません:\n".implode("\n", $violations)
        );
    }

    /**
     * @return list<string>
     */
    private function modelFiles(): array
    {
        $files = glob(dirname(__DIR__, 2).'/app/Models/*/*.php') ?: [];
        sort($files);

        return $files;
    }
}
