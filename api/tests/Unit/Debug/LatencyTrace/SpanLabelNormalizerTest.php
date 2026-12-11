<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use App\Debug\LatencyTrace\SpanLabelNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SpanLabelNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function labels(): array
    {
        return [
            'App\ は外す' => ['App\\Http\\Controllers\\Player\\PlayerController::execute', 'Http\\Controllers\\Player\\PlayerController::execute'],
            'メソッド無し' => ['App\\Domain\\Player\\PlayerMeUseCase', 'Domain\\Player\\PlayerMeUseCase'],
            'packages はそのまま' => ['Nexus\\Core\\Repositories\\Master\\FooRepository::queryOrMemory', 'Nexus\\Core\\Repositories\\Master\\FooRepository::queryOrMemory'],
            'NexusSecurity' => ['NexusSecurity\\Middleware\\VerifyAccessToken::handle', 'NexusSecurity\\Middleware\\VerifyAccessToken::handle'],
            '許可リスト外は先頭 1 セグメント' => ['Illuminate\\Routing\\Pipeline::handle', 'Illuminate…'],
            '無名クラス' => ["class@anonymous\0/Users/someone/app/Foo.php:12\$0::handle", '(anonymous)'],
            '無名クラス（名前空間付き）' => ["App\\Domain\\Foo@anonymous\0/srv/app/Foo.php:3\$1::handle", '(anonymous)'],
            'closure' => ['{closure}', '{closure}'],
            '絶対パス' => ['/Users/someone/app/Foo.php', '…'], // private-info:allow（テスト入力の例示。実在のパスではない）
            'パスを含む' => ['App\\Foo::bar in /srv/app/Foo.php', '…'],
            '値を含む' => ['foo:123', '…'],
            'パラメータ' => ['throttle:60,1', '…'],
            '空' => ['', '…'],
            '数字始まり' => ['123', '…'],
        ];
    }

    #[Test]
    #[DataProvider('labels')]
    public function ラベルは許可した形だけ通す(string $label, string $expected): void
    {
        $this->assertSame($expected, (new SpanLabelNormalizer)->normalize($label));
    }

    #[Test]
    public function 長すぎるラベルは落とす(): void
    {
        $this->assertSame('…', (new SpanLabelNormalizer)->normalize('App\\'.str_repeat('A', 300)));
    }

    #[Test]
    public function 出力はスキル側の許可形式に合う(): void
    {
        $pattern = '/^[A-Za-z_][A-Za-z0-9_\\\\]*(::[A-Za-z_][A-Za-z0-9_]*)?…?$/u';

        foreach (self::labels() as [$label]) {
            $out = (new SpanLabelNormalizer)->normalize($label);

            $this->assertTrue(in_array($out, ['(anonymous)', '{closure}', '…'], true) || preg_match($pattern, $out) === 1, $out);
        }
    }
}
