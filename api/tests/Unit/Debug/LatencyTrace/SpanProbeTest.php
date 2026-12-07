<?php

declare(strict_types=1);

namespace Tests\Unit\Debug\LatencyTrace;

use Closure;
use Nexus\Core\Tracing\SpanProbe;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SpanProbeTest extends TestCase
{
    protected function tearDown(): void
    {
        SpanProbe::reset();

        parent::tearDown();
    }

    #[Test]
    public function 無効なときは処理をそのまま実行して戻り値を返す(): void
    {
        $this->assertFalse(SpanProbe::isEnabled());
        $this->assertSame(42, SpanProbe::run('Foo::bar', fn () => 42));
        $this->assertNull(SpanProbe::enter('controller', 'Foo', 'bar'));
        SpanProbe::leave(null);
    }

    #[Test]
    public function 無効なときも例外はそのまま出る(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('boom');

        SpanProbe::run('Foo::bar', fn () => throw new \DomainException('boom'));
    }

    #[Test]
    public function 入れ子の区間は入った順に始まり逆順に閉じる(): void
    {
        $events = [];
        SpanProbe::setHandler(function (string $kind, string $label) use (&$events): Closure {
            $events[] = "enter:{$kind}:{$label}";

            return function () use (&$events, $label): void {
                $events[] = "leave:{$label}";
            };
        });

        $result = SpanProbe::run('A::a', fn () => SpanProbe::run('B::b', fn () => 'x', 'repository'), 'usecase');

        $this->assertSame('x', $result);
        $this->assertSame(['enter:usecase:A::a', 'enter:repository:B::b', 'leave:B::b', 'leave:A::a'], $events);
    }

    #[Test]
    public function enter_は_method_があるときだけ_class_と連結する(): void
    {
        $labels = [];
        SpanProbe::setHandler(function (string $kind, string $label) use (&$labels): ?Closure {
            $labels[] = $label;

            return null;
        });

        SpanProbe::enter('controller', 'Foo\\Bar', 'execute');
        SpanProbe::enter('custom', 'Foo\\Bar');

        $this->assertSame(['Foo\\Bar::execute', 'Foo\\Bar'], $labels);
    }

    #[Test]
    public function 包んだ処理が例外を投げても区間は閉じて例外はそのまま出る(): void
    {
        $left = [];
        SpanProbe::setHandler(function (string $kind, string $label) use (&$left): Closure {
            return function () use (&$left, $label): void {
                $left[] = $label;
            };
        });

        try {
            SpanProbe::run('Outer::o', fn () => SpanProbe::run('Inner::i', fn () => throw new \DomainException('boom')));
            $this->fail('例外が出ていない');
        } catch (\DomainException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['Inner::i', 'Outer::o'], $left);
    }

    #[Test]
    public function ハンドラが失敗しても包んだ処理は壊れない(): void
    {
        SpanProbe::setHandler(function (): Closure {
            throw new \RuntimeException('handler failure');
        });
        $this->assertSame(1, SpanProbe::run('A::a', fn () => 1));

        SpanProbe::setHandler(fn (): Closure => function (): void {
            throw new \RuntimeException('leave failure');
        });
        $this->assertSame(2, SpanProbe::run('A::a', fn () => 2));
    }

    #[Test]
    public function reset_でハンドラが_null_に戻る(): void
    {
        SpanProbe::setHandler(fn (): ?Closure => null);
        $this->assertTrue(SpanProbe::isEnabled());

        SpanProbe::reset();

        $this->assertFalse(SpanProbe::isEnabled());
    }
}
