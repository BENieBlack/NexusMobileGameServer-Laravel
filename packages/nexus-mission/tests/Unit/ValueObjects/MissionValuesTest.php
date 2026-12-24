<?php

namespace NexusMission\Tests\Unit\ValueObjects;

use InvalidArgumentException;
use NexusMission\DataTransferObjects\Mission;
use NexusMission\DataTransferObjects\MissionContent;
use NexusMission\DataTransferObjects\MissionReceipt;
use NexusMission\DataTransferObjects\Progress;
use NexusMission\ValueObjects\MissionStatus;
use NexusMission\ValueObjects\MissionTrigger;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ミッションの値（対象・進捗・達成の状態・出来事）のテスト
 *
 * - ミッションの対象（サブ対象）はタグ、タグが無ければ全体（all）
 * - 期間の付け替えは、期間だけを変えた新しい値を返す（元の値は変えない）
 * - 達成は目標に届いたとき。進捗の表示は目標で頭打ち
 * - 出来事は、種類と対象の両方が一致したときだけ同じ進捗とみなす
 */
class MissionValuesTest extends TestCase
{
    #[Test]
    public function a_mission_targets_its_tag_or_all_when_it_has_no_tag(): void
    {
        $tagged = new Mission('m_tag', 'battle', 'tag_x', 5, '2026-01-01 00:00:00', null, 0);
        $untagged = new Mission('m_all', 'battle', null, 5, '2026-01-01 00:00:00', null, 0);

        $this->assertSame('tag_x', $tagged->getSubTargetId());
        $this->assertSame(Progress::SUB_TARGET_ALL, $untagged->getSubTargetId());
    }

    #[Test]
    public function with_period_changes_only_the_period_and_keeps_the_original(): void
    {
        $original = new Mission('m_1', 'battle', 'tag_x', 5, '2026-01-01 00:00:00', '2026-01-31 00:00:00', 3);

        $moved = $original->withPeriod('2026-02-01 00:00:00', '2026-02-28 00:00:00');

        $this->assertSame('2026-02-01 00:00:00', $moved->getStartAt());
        $this->assertSame('2026-02-28 00:00:00', $moved->getEndAt());
        $this->assertSame('m_1', $moved->getId());
        $this->assertSame('battle', $moved->getTriggerType());
        $this->assertSame('tag_x', $moved->getMstTagId());
        $this->assertSame(5, $moved->getTargetValue());
        $this->assertSame(3, $moved->getSortOrder());
        // 元の値は変わらない
        $this->assertSame('2026-01-01 00:00:00', $original->getStartAt());
        $this->assertSame('2026-01-31 00:00:00', $original->getEndAt());
    }

    #[Test]
    public function with_period_can_remove_the_end(): void
    {
        $original = new Mission('m_1', 'battle', null, 5, '2026-01-01 00:00:00', '2026-01-31 00:00:00', 0);

        $this->assertNull($original->withPeriod('2026-02-01 00:00:00', null)->getEndAt());
    }

    #[Test]
    public function a_progress_is_for_only_the_same_trigger_and_sub_target(): void
    {
        $progress = new Progress(100, 'battle', 'tag_x', 5);

        $this->assertTrue($progress->isFor('battle', 'tag_x'));
        $this->assertFalse($progress->isFor('login', 'tag_x'));
        $this->assertFalse($progress->isFor('battle', 'tag_y'));
    }

    #[Test]
    public function a_trigger_looks_up_its_tags_then_all_without_duplicates(): void
    {
        $trigger = new MissionTrigger('battle', ['tag_a', 'tag_b', 'tag_a']);

        $this->assertSame(['tag_a', 'tag_b', Progress::SUB_TARGET_ALL], $trigger->findSubTargetIds());
    }

    #[Test]
    public function an_all_in_the_input_still_comes_last_exactly_once(): void
    {
        $trigger = new MissionTrigger('battle', [Progress::SUB_TARGET_ALL, 'tag_a', 'tag_b', 'tag_a']);

        $this->assertSame(['tag_a', 'tag_b', Progress::SUB_TARGET_ALL], $trigger->findSubTargetIds());
    }

    #[Test]
    public function a_trigger_without_tags_looks_up_only_all(): void
    {
        $this->assertSame([Progress::SUB_TARGET_ALL], (new MissionTrigger('login'))->findSubTargetIds());
    }

    #[Test]
    public function a_trigger_amount_must_be_at_least_one(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MissionTrigger('battle', [], 0);
    }

    #[Test]
    public function progress_shown_is_capped_at_the_target(): void
    {
        $status = $this->makeStatus(progressValue: 7, targetValue: 5);

        $this->assertSame(5, $status->getProgressValue());
        $this->assertTrue($status->isCompleted());
    }

    #[Test]
    public function a_mission_is_completed_only_when_the_target_is_reached(): void
    {
        $this->assertFalse($this->makeStatus(progressValue: 4, targetValue: 5)->isCompleted());
        $this->assertTrue($this->makeStatus(progressValue: 5, targetValue: 5)->isCompleted());
    }

    #[Test]
    public function status_to_array_shows_a_received_mission_with_its_time(): void
    {
        $status = $this->makeStatus(
            progressValue: 5,
            targetValue: 5,
            receipt: new MissionReceipt(100, 'm_1', '2026-10-15 12:00:00'),
        );

        $array = $status->toArray();

        $this->assertSame('m_1', $array['mst_mission_id']);
        $this->assertSame(5, $array['progress_value']);
        $this->assertSame(5, $array['target_value']);
        $this->assertTrue($array['is_completed']);
        $this->assertTrue($array['is_received']);
        $this->assertSame('2026-10-15 12:00:00', $array['received_at']);
        $this->assertSame([[
            'content_type' => 'gold',
            'content_mst_id' => 'gold',
            'content_quantity' => 10,
        ]], $array['content_list']);
    }

    #[Test]
    public function status_to_array_shows_a_mission_not_yet_received_without_a_time(): void
    {
        $array = $this->makeStatus(progressValue: 1, targetValue: 5)->toArray();

        $this->assertFalse($array['is_received']);
        $this->assertNull($array['received_at']);
        $this->assertFalse($array['is_completed']);
    }

    #[Test]
    public function a_content_to_array_has_the_reward_fields(): void
    {
        $content = new MissionContent('m_1', 'gold', 'gold', 10, 0);

        $this->assertSame([
            'content_type' => 'gold',
            'content_mst_id' => 'gold',
            'content_quantity' => 10,
        ], $content->toArray());
    }

    private function makeStatus(int $progressValue, int $targetValue, ?MissionReceipt $receipt = null): MissionStatus
    {
        return new MissionStatus(
            new Mission('m_1', 'battle', null, $targetValue, '2026-01-01 00:00:00', null, 0),
            $progressValue,
            $receipt,
            [new MissionContent('m_1', 'gold', 'gold', 10, 0)],
        );
    }
}
