<?php

namespace Tests\Feature\Console;

use App\Console\Commands\ShardStatusCommand;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * shard:status のテスト
 *
 * 実際にマイグレーションを流すとテスト用DBを壊すため、
 * 内部で呼ぶ Artisan::call を差し替えて、どのシャードへ
 * どのオプションを渡しているかを検証する。
 * シャードの一覧は ShardMapper（DB_SHARD_COUNT。テストでは 2）から決まる。
 */
class ShardStatusCommandTest extends TestCase
{
    /** @var list<array{0: string, 1: array<string, mixed>}> Artisan::call の呼び出し記録 */
    private array $calls = [];

    private int $exitCodeToReturn = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calls = [];
        $this->exitCodeToReturn = 0;
    }

    #[Test]
    public function ステータスは全シャード分を表示する(): void
    {
        $this->fakeArtisan();
        $output = new BufferedOutput;

        $this->assertSame(ShardStatusCommand::SUCCESS, $this->runCommand(ShardStatusCommand::class, [], $output));

        $text = $output->fetch();
        $this->assertStringContainsString('Checking migration status for 2 shard(s)', $text);
        $this->assertStringContainsString('Migration status for: shard1', $text);
        $this->assertStringContainsString('Migration status for: shard2', $text);

        $this->assertSame(['migrate:status', 'migrate:status'], array_column($this->calls, 0));
    }

    #[Test]
    public function ステータスは接続を指定すればそのシャードだけ見る(): void
    {
        $this->fakeArtisan();
        $output = new BufferedOutput;

        $this->runCommand(ShardStatusCommand::class, ['--database' => 'shard2', '--pending' => true], $output);

        $this->assertStringNotContainsString('Migration status for: shard1', $output->fetch());
        $this->assertCount(1, $this->calls);
        $this->assertSame('shard2', $this->calls[0][1]['--database']);
        $this->assertTrue($this->calls[0][1]['--pending']);
    }

    /**
     * Artisan::call を記録するだけの実装に差し替える
     *
     * この差し替えの後は $this->artisan() が使えないため、
     * コマンドは直接組み立てて実行する。
     */
    private function fakeArtisan(): void
    {
        Artisan::shouldReceive('call')->andReturnUsing(function (string $command, array $options = []) {
            $this->calls[] = [$command, $options];

            return $this->exitCodeToReturn;
        });
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function runCommand(
        string $commandClass,
        array $options = [],
        ?BufferedOutput $output = null,
        ?ArrayInput $input = null
    ): int {
        $command = $this->app->make($commandClass);
        $command->setLaravel($this->app);

        $input ??= new ArrayInput($options);
        // 確認プロンプトで止まらないよう非対話で走らせる（既定値=いいえ が使われる）
        $input->setInteractive(false);

        return $command->run($input, $output ?? new BufferedOutput);
    }
}
