<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterStartAtResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MasterStartAtResolver（明示された start_at の検査。db.md 3.6・I6）のテスト。現在時刻は 2026-11-23 12:00:00 UTC に固定する
 */
class MasterStartAtResolverTest extends TestCase
{
    private MasterStartAtResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 12:00:00');
        Config::set('master_deploy.start_at_past_grace', 60);
        Config::set('master_deploy.reject_past_start_at', false);
        Config::set('master_deploy.schedule_ttl', 60);
        $this->resolver = new MasterStartAtResolver;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function assertStartAtPast(string $input, string $messagePart): void
    {
        try {
            $this->resolver->resolve($input);
            $this->fail('例外が投げられるはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::START_AT_PAST, $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    #[Test]
    public function nullはすぐ(): void
    {
        $this->assertSame(['start_at' => null, 'warning_list' => []], $this->resolver->resolve(null));
    }

    #[Test]
    public function 形式が不正なら例外(): void
    {
        foreach (['2026-11-23T13:00:00', 'abc', '', '2026-02-30 00:00:00', '2026-11-23 13:00:00 '] as $input) {
            $this->assertStartAtPast($input, 'start_at の形式が不正です');
        }
    }

    #[Test]
    public function 十分先なら警告なしでそのまま返す(): void
    {
        $this->assertSame(
            ['start_at' => '2026-11-23 13:00:00', 'warning_list' => []],
            $this->resolver->resolve('2026-11-23 13:00:00'),
        );
    }

    #[Test]
    public function ttlの2倍より近ければ警告つき(): void
    {
        $out = $this->resolver->resolve('2026-11-23 12:01:59');
        $this->assertSame('2026-11-23 12:01:59', $out['start_at']);
        $this->assertSame(['start_at_too_soon'], array_column($out['warning_list'], 'code'));

        // ちょうど 2 * ttl 先は警告なし
        $this->assertSame([], $this->resolver->resolve('2026-11-23 12:02:00')['warning_list']);
    }

    #[Test]
    public function 許容幅の内側の過去は現在時刻に直して警告つき(): void
    {
        Config::set('master_deploy.reject_past_start_at', true);

        $out = $this->resolver->resolve('2026-11-23 11:59:00');

        $this->assertSame('2026-11-23 12:00:00', $out['start_at']);
        $this->assertSame(['start_at_too_soon'], array_column($out['warning_list'], 'code'));
    }

    #[Test]
    public function 許容幅を超えた過去は_rejectが有効なら例外(): void
    {
        Config::set('master_deploy.reject_past_start_at', true);

        $this->assertStartAtPast('2026-11-23 11:00:00', '許容幅 60 秒を超えています');
    }

    #[Test]
    public function 許容幅を超えた過去は_rejectが無効なら警告つきでそのまま返す(): void
    {
        $out = $this->resolver->resolve('2026-11-23 11:00:00');

        $this->assertSame('2026-11-23 11:00:00', $out['start_at']);
        $this->assertSame(['start_at_too_soon'], array_column($out['warning_list'], 'code'));
    }
}
