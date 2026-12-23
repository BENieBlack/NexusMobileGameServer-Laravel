<?php

namespace NexusLogin\Tests\Unit\Services;

use ArrayObject;
use Mockery;
use Mockery\MockInterface;
use Nexus\Core\Resource\DataTransferObjects\Resource;
use Nexus\Core\ResourceDelivery\DataTransferObjects\ResourceDeliverySummary;
use Nexus\Core\ResourceDelivery\Services\ResourceDeliveryService;
use Nexus\Core\Support\CustomCollection;
use NexusLogin\DataTransferObjects\LoginBonusContent;
use NexusLogin\Services\_BaseLoginBonusService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * _BaseLoginBonusService（配布の流れ）のテスト
 *
 * - 対象外（eligible でない）・ボーナスが無い・配布前のフックで止まったら、何も配らない
 * - 何日目かは、前回受け取った日の翌日。最後の日の次は 1 日目に戻る（ループする場合）
 * - 配ったら、配布し、履歴を残し、配布後のフックを呼ぶ
 */
class LoginBonusServiceTest extends TestCase
{
    /** @var MockInterface&ResourceDeliveryService */
    private MockInterface $delivery;

    private FakeLoginBonusService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->delivery = Mockery::mock(ResourceDeliveryService::class);
        $this->service = new FakeLoginBonusService($this->delivery);
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    #[Test]
    public function not_eligible_returns_nothing_and_delivers_nothing(): void
    {
        $this->service->eligible = false;
        $this->delivery->shouldNotReceive('addResources');
        $this->delivery->shouldNotReceive('deliver');

        $this->assertSame([], $this->service->process(100, null));
        $this->assertSame([], $this->service->requestedDays);
    }

    #[Test]
    public function the_first_login_is_day_one(): void
    {
        $this->service->lastReceivedDay = null;

        $this->service->process(100, null);

        $this->assertSame([1], $this->service->requestedDays);
    }

    #[Test]
    public function the_day_after_the_last_received_day_is_the_next_day(): void
    {
        $this->service->lastReceivedDay = 3;

        $this->service->process(100, null);

        $this->assertSame([4], $this->service->requestedDays);
    }

    #[Test]
    public function after_the_last_day_it_loops_back_to_day_one(): void
    {
        $this->service->lastReceivedDay = 5;
        $this->service->loopDays = 5;

        $this->service->process(100, null);

        $this->assertSame([1], $this->service->requestedDays);
    }

    #[Test]
    public function it_does_not_loop_when_looping_is_disabled(): void
    {
        $this->service->loop = false;
        $this->service->lastReceivedDay = 5;
        $this->service->loopDays = 5;

        $this->service->process(100, null);

        $this->assertSame([6], $this->service->requestedDays);
    }

    #[Test]
    public function without_bonus_data_nothing_is_granted(): void
    {
        $this->service->bonusData = null;
        $this->delivery->shouldNotReceive('addResources');
        $this->delivery->shouldNotReceive('deliver');

        $this->assertSame([], $this->service->process(100, null));
        $this->assertSame([], $this->service->recorded);
    }

    #[Test]
    public function when_before_grant_stops_it_nothing_is_granted(): void
    {
        $this->service->beforeGrantResult = false;
        $this->delivery->shouldNotReceive('addResources');
        $this->delivery->shouldNotReceive('deliver');

        $this->assertSame([], $this->service->process(100, null));
        $this->assertSame([], $this->service->recorded);
        $this->assertSame([], $this->service->afterGrants);
    }

    #[Test]
    public function with_no_contents_nothing_is_delivered_or_recorded(): void
    {
        $this->service->contentsToGrant = [];
        $this->delivery->shouldNotReceive('addResources');
        $this->delivery->shouldNotReceive('deliver');

        $this->assertSame([], $this->service->process(100, null));
        $this->assertSame([], $this->service->recorded);
    }

    #[Test]
    public function grants_the_rewards_delivers_them_records_history_and_calls_after_grant(): void
    {
        $this->service->contentsToGrant = [
            new LoginBonusContent('wallet', 'gold', null, 2, 5, false),
        ];

        // 呼ばれた順番を 1 本の記録に残す（配布 → 履歴 → 配布後のフックの順を固定する）
        $calls = new ArrayObject;
        $this->service->calls = $calls;

        $this->delivery->shouldReceive('addResources')
            ->once()
            ->with(Mockery::on(fn (array $resources) => count($resources) === 1
                && $resources[0]->getTypeValue() === 'gold'
                && $resources[0]->getAmount() === 10))
            ->andReturnUsing(function () use ($calls) {
                $calls->append('addResources');
            });
        $this->delivery->shouldReceive('deliver')
            ->once()
            ->with(100)
            ->andReturnUsing(function () use ($calls) {
                $calls->append('deliver');

                return Mockery::mock(ResourceDeliverySummary::class);
            });

        $rewards = $this->service->process(100, null);

        $this->assertCount(1, $rewards);
        $this->assertSame(10, $rewards[0]->getAmount());
        $this->assertCount(1, $this->service->recorded);
        $this->assertSame(100, $this->service->recorded[0][0]);
        $this->assertSame(1, $this->service->recorded[0][2]);
        $this->assertCount(1, $this->service->afterGrants[0]);
        $this->assertSame(['addResources', 'deliver', 'recordHistory', 'afterGrant'], $calls->getArrayCopy());
    }
}

/**
 * テスト用の配布（条件・日数・ボーナスの中身を差し替えられる）
 */
class FakeLoginBonusService extends _BaseLoginBonusService
{
    public bool $eligible = true;

    public ?int $lastReceivedDay = null;

    public ?int $loopDays = null;

    public bool $loop = true;

    public bool $beforeGrantResult = true;

    /** @var array<string, mixed>|null */
    public ?array $bonusData = ['bonus_id' => 'daily'];

    /** @var list<LoginBonusContent> */
    public array $contentsToGrant = [];

    /** @var list<int> process が受け取った「何日目」 */
    public array $requestedDays = [];

    /** @var list<array{int, array<string, mixed>, int, CustomCollection}> */
    public array $recorded = [];

    /** @var list<array<int, resource>> */
    public array $afterGrants = [];

    /** 呼ばれた順番の記録（テストが設定したときだけ残す） */
    public ?ArrayObject $calls = null;

    public function isEligible(int $sysPlayerId, ?string $lastLoginAt): bool
    {
        return $this->eligible;
    }

    protected function findLastReceivedDay(int $sysPlayerId): ?int
    {
        return $this->lastReceivedDay;
    }

    protected function findLoopDays(int $sysPlayerId): ?int
    {
        return $this->loopDays;
    }

    protected function shouldLoop(): bool
    {
        return $this->loop;
    }

    protected function findLoginBonusData(int $sysPlayerId, int $currentDay, ?string $lastLoginAt): ?array
    {
        $this->requestedDays[] = $currentDay;

        return $this->bonusData;
    }

    protected function findBonusContents(array $bonusData, int $currentDay): CustomCollection
    {
        return new CustomCollection($this->contentsToGrant);
    }

    protected function beforeGrant(int $sysPlayerId, array $bonusData, int $currentDay): bool
    {
        return $this->beforeGrantResult;
    }

    protected function recordHistory(int $sysPlayerId, array $bonusData, int $currentDay, CustomCollection $contents): void
    {
        $this->recorded[] = [$sysPlayerId, $bonusData, $currentDay, $contents];
        $this->calls?->append('recordHistory');
    }

    protected function afterGrant(int $sysPlayerId, array $bonusData, int $currentDay, array $rewards): void
    {
        $this->afterGrants[] = $rewards;
        $this->calls?->append('afterGrant');
    }
}
