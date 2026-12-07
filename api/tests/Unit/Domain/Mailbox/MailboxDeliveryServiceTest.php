<?php

namespace Tests\Unit\Domain\Mailbox;

use App\Domain\Mailbox\Services\MailboxDeliveryService;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Models\Master\MstMailboxContent;
use Nexus\Core\Resource\DataTransferObjects\Resource;
use Nexus\Core\Resource\Enums\ResourceType;
use Nexus\Core\ResourceDelivery\DataTransferObjects\ResourceDeliveryContent;
use Nexus\Core\ResourceDelivery\Handlers\ResourceDeliveryHandlerInterface;
use Nexus\Core\ResourceDelivery\Managers\ResourceDeliveryManager;
use Nexus\Core\ResourceDelivery\Services\ResourceDeliveryService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * MailboxDeliveryService のテスト（C3）
 *
 * 失敗の検知は件数ではなく unique_id の照合。
 * ハンドラが無い種別・ハンドラの例外は INTERNAL_ERROR、連鎖で増えた内容は照合の対象外。
 */
class MailboxDeliveryServiceTest extends TestCase
{
    private ResourceDeliveryManager $manager;

    private ResourceDeliveryService $delivery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = new ResourceDeliveryManager;
        $this->delivery = new ResourceDeliveryService($this->manager);
    }

    #[Test]
    public function 全件が配送されれば集計を返す(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);

        $summary = $this->service()->deliver(1, [Resource::item('item_a', 1), Resource::item('item_b', 2)], 'エラー');

        $this->assertSame(2, $summary->getTotalCount());
    }

    #[Test]
    public function ハンドラが無い種別が混ざると_interna_l_error(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);

        $this->assertInternalError(fn () => $this->service()->deliver(
            1,
            [Resource::item('item_a', 1), new Resource(ResourceType::CUSTOM, 'custom_a', 1)],
            'エラー'
        ));
    }

    #[Test]
    public function ハンドラの例外は_interna_l_erro_rになる(): void
    {
        $this->registerHandler([ResourceType::ITEM->value], throwFor: 'item_a');

        $this->assertInternalError(fn () => $this->service()->deliver(1, [Resource::item('item_a', 1)], 'エラー'));
    }

    #[Test]
    public function 連鎖で増えた内容は照合の対象外(): void
    {
        // item を配送するとハンドラが custom を追加する。custom のハンドラは無く集計にも載らないが、
        // 控えた unique_id（item だけ）は全て載っているので失敗にしない
        $this->registerHandler([ResourceType::ITEM->value], chain: fn () => $this->manager->addContent(
            ResourceDeliveryContent::fromResource(new Resource(ResourceType::CUSTOM, 'custom_chain', 1))
        ));

        $summary = $this->service()->deliver(1, [Resource::item('item_a', 1)], 'エラー');

        $this->assertSame(1, $summary->getTotalCount());
    }

    #[Test]
    public function 数量0の添付は変換の段階で除かれる(): void
    {
        $resources = $this->service()->toResources([
            new MstMailboxContent(['content_type' => 'gold', 'content_mst_id' => 'gold', 'content_quantity' => 0, 'amount' => 5]),
            new MstMailboxContent(['content_type' => 'gold', 'content_mst_id' => 'gold2', 'content_quantity' => 3, 'amount' => 0]),
            new MstMailboxContent(['content_type' => 'item', 'content_mst_id' => 'item_a', 'content_quantity' => 2, 'amount' => 3]),
        ]);

        $this->assertCount(1, $resources);
        $this->assertSame('item_a', $resources[0]->getId());
        $this->assertSame(6, $resources[0]->getAmount());
    }

    // ---- canReceive（MB-U1: 一括の対象にできるメールの判定） ----

    #[Test]
    public function ハンドラのある種別だけなら受け取れる(): void
    {
        $this->registerHandler([ResourceType::ITEM->value, ResourceType::GOLD->value]);

        $this->assertTrue($this->service()->canReceive([$this->content('item', 1, 1), $this->content('gold', 2, 3)]));
    }

    #[Test]
    public function ハンドラが無い種別を含むと受け取れない(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);

        $this->assertFalse($this->service()->canReceive([$this->content('item', 1, 1), $this->content('custom', 1, 1)]));
    }

    #[Test]
    public function 未知の種別は付与量0でも受け取れない(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);

        $this->assertFalse($this->service()->canReceive([$this->content('Unknown', 0, 0)]));
        $this->assertFalse($this->service()->canReceive([$this->content('Unknown', 1, 1)]));
    }

    #[Test]
    public function 付与量0のハンドラが無い種別はハンドラの有無を見ず受け取れる(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);

        $this->assertTrue($this->service()->canReceive([$this->content('custom', 0, 5)]));
        $this->assertTrue($this->service()->canReceive([$this->content('custom', 3, 0)]));
    }

    #[Test]
    public function 添付が無ければ受け取れる(): void
    {
        $this->assertTrue($this->service()->canReceive([]));
    }

    #[Test]
    public function ハンドラを足すとcustomも受け取れるようになる(): void
    {
        $this->registerHandler([ResourceType::ITEM->value]);
        $contents = [$this->content('custom', 1, 1)];
        $this->assertFalse($this->service()->canReceive($contents));

        $this->registerHandler([ResourceType::CUSTOM->value]);

        $this->assertTrue($this->service()->canReceive($contents));
    }

    private function content(string $type, int $quantity, int $amount): MstMailboxContent
    {
        return new MstMailboxContent([
            'content_type' => $type,
            'content_mst_id' => $type.'_id',
            'content_quantity' => $quantity,
            'amount' => $amount,
        ]);
    }

    private function service(): MailboxDeliveryService
    {
        return new MailboxDeliveryService($this->delivery);
    }

    private function assertInternalError(\Closure $callback): void
    {
        try {
            $callback();
            $this->fail('GameException が投げられるはず');
        } catch (GameException $e) {
            $this->assertSame(GameErrorCode::INTERNAL_ERROR, $e->getErrorCode());
        }
    }

    /**
     * @param  list<string>  $types
     */
    private function registerHandler(array $types, ?string $throwFor = null, ?\Closure $chain = null): void
    {
        $this->delivery->registerHandler(new class($types, $throwFor, $chain) implements ResourceDeliveryHandlerInterface
        {
            /** @param list<string> $types */
            public function __construct(private array $types, private ?string $throwFor, private ?\Closure $chain) {}

            public function handle(int $sysPlayerId, ResourceDeliveryContent $resourceDeliveryContent): void
            {
                if ($this->throwFor !== null && $resourceDeliveryContent->getId() === $this->throwFor) {
                    throw new \RuntimeException('配送に失敗した');
                }
                if ($this->chain !== null) {
                    ($this->chain)();
                }
            }

            public function supports(ResourceType|string $type): bool
            {
                return in_array($type instanceof ResourceType ? $type->value : $type, $this->types, true);
            }
        });
    }
}
