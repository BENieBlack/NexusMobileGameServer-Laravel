<?php

namespace NexusLogin\Tests\Unit\Services;

use ArrayObject;
use Nexus\Core\Resource\DataTransferObjects\Resource;
use NexusLogin\Contracts\LoginBonusStrategyInterface;
use NexusLogin\Services\LoginBonusOrchestrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * LoginBonusOrchestrator（複数の配布の実行）のテスト
 *
 * - 優先度の高いものから実行する（同じ優先度は登録の順）
 * - 対象外の配布は実行しない
 * - 通常（daily）と復帰（comeback）に分けて集める。復帰はクラス名で判定する
 */
class LoginBonusOrchestratorTest extends TestCase
{
    private LoginBonusOrchestrator $orchestrator;

    /** @var ArrayObject<int, string> 実行された順番 */
    private ArrayObject $runLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orchestrator = new LoginBonusOrchestrator;
        $this->runLog = new ArrayObject;
    }

    #[Test]
    public function strategies_run_by_priority_high_first_and_same_priority_in_registration_order(): void
    {
        $this->orchestrator->registerStrategy($this->strategy('low', rewards: []), 0);
        $this->orchestrator->registerStrategy($this->strategy('high', rewards: []), 5);
        $this->orchestrator->registerStrategy($this->strategy('middle', rewards: []), 3);
        $this->orchestrator->registerStrategy($this->strategy('low2', rewards: []), 0);

        $this->orchestrator->executeAll(100, null);

        $this->assertSame(['high', 'middle', 'low', 'low2'], $this->runLog->getArrayCopy());
    }

    #[Test]
    public function ineligible_strategies_are_not_run(): void
    {
        $this->orchestrator->registerStrategy($this->strategy('closed', rewards: [], eligible: false));
        $this->orchestrator->registerStrategy($this->strategy('open', rewards: []));

        $this->orchestrator->executeAll(100, null);

        $this->assertSame(['open'], $this->runLog->getArrayCopy());
    }

    #[Test]
    public function daily_and_comeback_rewards_are_collected_separately(): void
    {
        $this->orchestrator->registerStrategy($this->strategy('daily', rewards: [Resource::gold(10)]));
        $this->orchestrator->registerStrategy(new FakeComeBackLoginBonusService($this->runLog, [Resource::gold(99)]));

        $results = $this->orchestrator->executeAll(100, null);

        $this->assertSame([10], array_map(fn (Resource $r) => $r->getAmount(), $results['daily']));
        $this->assertSame([99], array_map(fn (Resource $r) => $r->getAmount(), $results['comeback']));
    }

    #[Test]
    public function rewards_from_several_daily_strategies_are_appended_in_run_order(): void
    {
        $this->orchestrator->registerStrategy($this->strategy('first', rewards: [Resource::gold(1)]), 2);
        $this->orchestrator->registerStrategy($this->strategy('second', rewards: [Resource::gold(2)]), 1);

        $results = $this->orchestrator->executeAll(100, null);

        $this->assertSame([1, 2], array_map(fn (Resource $r) => $r->getAmount(), $results['daily']));
    }

    #[Test]
    public function merged_puts_daily_before_comeback(): void
    {
        $this->orchestrator->registerStrategy(new FakeComeBackLoginBonusService($this->runLog, [Resource::gold(99)]), 10);
        $this->orchestrator->registerStrategy($this->strategy('daily', rewards: [Resource::gold(10)]), 0);

        $merged = $this->orchestrator->executeAllMerged(100, null);

        $this->assertSame([10, 99], array_map(fn (Resource $r) => $r->getAmount(), $merged));
    }

    #[Test]
    public function it_counts_and_clears_the_registered_strategies(): void
    {
        $this->orchestrator->registerStrategy($this->strategy('a', rewards: [Resource::gold(1)]));
        $this->orchestrator->registerStrategy($this->strategy('b', rewards: [Resource::gold(2)]));
        $this->assertSame(2, $this->orchestrator->getStrategyCount());

        $this->orchestrator->clearStrategies();

        $this->assertSame(0, $this->orchestrator->getStrategyCount());
        $this->assertSame([], $this->orchestrator->executeAllMerged(100, null));
        $this->assertSame([], $this->runLog->getArrayCopy());
    }

    /**
     * @param  array<int, resource>  $rewards
     */
    private function strategy(string $label, array $rewards, bool $eligible = true): LoginBonusStrategyInterface
    {
        return new FakeLoginBonusStrategy($label, $this->runLog, $rewards, $eligible);
    }
}

/**
 * テスト用の配布（呼ばれた順番を記録し、対象かどうかと報酬を決められる）
 */
class FakeLoginBonusStrategy implements LoginBonusStrategyInterface
{
    /**
     * @param  ArrayObject<int, string>  $runLog
     * @param  array<int, resource>  $rewards
     */
    public function __construct(
        private readonly string $label,
        private readonly ArrayObject $runLog,
        private readonly array $rewards,
        private readonly bool $eligible = true,
    ) {}

    public function isEligible(int $sysPlayerId, ?string $lastLoginAt): bool
    {
        return $this->eligible;
    }

    public function process(int $sysPlayerId, ?string $lastLoginAt): array
    {
        $this->runLog->append($this->label);

        return $this->rewards;
    }
}

/**
 * 復帰の配布（クラス名に ComeBackLoginBonusService を含むので、復帰として集められる）
 */
class FakeComeBackLoginBonusService implements LoginBonusStrategyInterface
{
    /**
     * @param  ArrayObject<int, string>  $runLog
     * @param  array<int, resource>  $rewards
     */
    public function __construct(
        private readonly ArrayObject $runLog,
        private readonly array $rewards,
    ) {}

    public function isEligible(int $sysPlayerId, ?string $lastLoginAt): bool
    {
        return true;
    }

    public function process(int $sysPlayerId, ?string $lastLoginAt): array
    {
        $this->runLog->append('comeback');

        return $this->rewards;
    }
}
