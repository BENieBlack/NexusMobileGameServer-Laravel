<?php

namespace NexusEvent\Tests\Unit\Services;

use Nexus\Core\Utilities\ClockUtility;
use NexusEvent\Constants\EventContentType;
use NexusEvent\Contracts\EventMasterRepositoryInterface;
use NexusEvent\DataTransferObjects\Event;
use NexusEvent\DataTransferObjects\EventContent;
use NexusEvent\Services\EventService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EventService のテスト
 *
 * - 全イベントは開始日時、表示順、IDの順に並ぶ
 * - ID で 1 件を引く（無ければ null）
 * - 今開催中（プレイ期間または交換期間）のイベントを引く。時刻を省略したら ClockUtility の時刻を使う
 * - イベントに束ねられたコンテンツは、そのイベントのものだけを表示順に返す
 */
class EventServiceTest extends TestCase
{
    private FakeEventServiceMasterRepository $repository;

    private EventService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new FakeEventServiceMasterRepository;
        $this->service = new EventService($this->repository);
    }

    protected function tearDown(): void
    {
        ClockUtility::reset();

        parent::tearDown();
    }

    #[Test]
    public function all_events_are_sorted_by_start_at_then_sort_order_then_id(): void
    {
        $this->repository->events = [
            new Event('event_late', '2026-12-01 10:00:00', '2026-12-08 10:00:00', '2026-12-10 10:00:00', 0),
            new Event('event_b', '2026-11-10 10:00:00', '2026-11-17 10:00:00', '2026-11-20 10:00:00', 2),
            new Event('event_a', '2026-11-10 10:00:00', '2026-11-17 10:00:00', '2026-11-20 10:00:00', 1),
            new Event('event_c', '2026-11-10 10:00:00', '2026-11-17 10:00:00', '2026-11-20 10:00:00', 1),
        ];

        $ids = array_map(fn (Event $event) => $event->getId(), $this->service->selectAllEvents());

        // 開始日時が同じなら表示順、表示順も同じならIDの順
        $this->assertSame(['event_a', 'event_c', 'event_b', 'event_late'], $ids);
    }

    #[Test]
    public function select_event_by_id_returns_the_event_or_null(): void
    {
        $event = new Event('event_a', '2026-11-10 10:00:00', '2026-11-17 10:00:00', '2026-11-20 10:00:00', 0);
        $this->repository->events = [$event];

        $this->assertSame($event, $this->service->selectEventById('event_a'));
        $this->assertNull($this->service->selectEventById('missing'));
    }

    #[Test]
    public function find_current_event_returns_the_event_open_at_the_given_time(): void
    {
        $this->addEvents();

        // プレイ期間中
        $this->assertSame('event_a', $this->service->findCurrentEvent('2026-11-12 00:00:00')?->getId());
        // 交換期間中（プレイ期間は終わったが、交換所はまだ開いている）
        $this->assertSame('event_a', $this->service->findCurrentEvent('2026-11-18 00:00:00')?->getId());
    }

    #[Test]
    public function find_current_event_returns_null_when_no_event_is_open(): void
    {
        $this->addEvents();

        // 開始前（event_a の前）と、event_a の交換期間の後（event_b の前）
        $this->assertNull($this->service->findCurrentEvent('2026-11-01 00:00:00'));
        $this->assertNull($this->service->findCurrentEvent('2026-11-25 00:00:00'));
    }

    #[Test]
    public function find_current_event_uses_clock_utility_when_no_time_is_given(): void
    {
        $this->addEvents();
        ClockUtility::setNow('2026-12-03 12:00:00');

        $this->assertSame('event_b', $this->service->findCurrentEvent()?->getId());
    }

    #[Test]
    public function contents_of_an_event_are_only_those_of_that_event_in_sort_order(): void
    {
        $this->repository->contents = [
            new EventContent('event_a', EventContentType::GACHA, 'gacha_second', 2),
            new EventContent('event_b', EventContentType::GACHA, 'gacha_other', 1),
            new EventContent('event_a', EventContentType::TRADE, 'trade_first', 1),
        ];

        $ids = array_map(fn (EventContent $content) => $content->getContentMstId(), $this->service->selectContentsByEventId('event_a'));

        $this->assertSame(['trade_first', 'gacha_second'], $ids);
    }

    /**
     * event_a: 11/10〜11/17（プレイ）、交換は 11/20 まで
     * event_b: 12/01〜12/08（プレイ）、交換は 12/10 まで
     */
    private function addEvents(): void
    {
        $this->repository->events = [
            new Event('event_a', '2026-11-10 10:00:00', '2026-11-17 10:00:00', '2026-11-20 10:00:00', 0),
            new Event('event_b', '2026-12-01 10:00:00', '2026-12-08 10:00:00', '2026-12-10 10:00:00', 1),
        ];
    }
}

/**
 * メモリ上で完結する EventMasterRepositoryInterface 実装
 */
class FakeEventServiceMasterRepository implements EventMasterRepositoryInterface
{
    /** @var array<int, Event> */
    public array $events = [];

    /** @var array<int, EventContent> */
    public array $contents = [];

    public function selectAllEvents(): array
    {
        return $this->events;
    }

    public function selectAllContents(): array
    {
        return $this->contents;
    }
}
