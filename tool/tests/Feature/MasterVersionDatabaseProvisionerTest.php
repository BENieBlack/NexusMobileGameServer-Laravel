<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterArtifactStore;
use App\Services\MasterVersionDatabase;
use App\Services\MasterVersionDatabaseProvisioner;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * MasterVersionDatabaseProvisioner（版の DB の採否・作成。db.md 6.6）のテスト。実物の MySQL（db-core のテスト用 DB）に、
 * 実物の build で版を 1 つ作り、その DB を投入元（`copyRows`）・成果物の期待値（manifest）にする（MasterVersionedTestCase）
 */
class MasterVersionDatabaseProvisionerTest extends MasterVersionedTestCase
{
    private MasterVersionDatabase $databases;

    private MasterVersionDatabaseProvisioner $provisioner;

    /** @var array<string, mixed> */
    private array $deploy;

    /** @var list<array{name: string, row_count: int, data_sha256: string}> */
    private array $tables;

    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databases = new MasterVersionDatabase;
        $this->provisioner = new MasterVersionDatabaseProvisioner($this->databases);
        $this->deploy = $this->buildVersion(2026112201);
        $manifest = (new MasterArtifactStore)->manifest((string) $this->deploy['artifact_dir']);
        $this->assertNotNull($manifest);
        $this->tables = array_map(static fn (array $t): array => ['name' => (string) $t['name'], 'row_count' => (int) $t['row_count'], 'data_sha256' => (string) $t['data_sha256']], (array) $manifest['tables']);
        $this->fingerprint = (string) $manifest['schema_fingerprint'];
    }

    /**
     * 呼ばれた名前の記録（ArrayObject）と、$beforeCreate
     *
     * @return array{0: \ArrayObject<int, string>, 1: \Closure(string): void}
     */
    private function recorder(): array
    {
        $calls = new \ArrayObject;

        return [$calls, static function (string $name) use ($calls): void {
            $calls[] = $name;
        }];
    }

    private function copyFromBuilt(): \Closure
    {
        return fn (string $name) => $this->databases->rows->copyRows($this->databases->connection(), (string) $this->deploy['mst_database'], $name);
    }

    private function orphan(bool $withRows): string
    {
        $name = $this->databases->naming->workName();
        $this->databases->createFromBase($name);
        if ($withRows) {
            $this->databases->rows->copyRows($this->databases->connection(), (string) $this->deploy['mst_database'], $name);
        }

        return $name;
    }

    #[Test]
    public function 無ければ作って投入し往復検査を通す(): void
    {
        $name = $this->databases->naming->workName();
        [$calls, $before] = $this->recorder();

        $result = $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, $this->copyFromBuilt(), $before);

        $this->assertSame(['name' => $name, 'adopted' => false], $result);
        $this->assertSame([$name], $calls->getArrayCopy());
        $this->assertTrue($this->databaseExists($name));
        $this->assertTrue($this->databases->rows->roundTripMatches($this->databases->connection(), $name, $this->tables));
    }

    #[Test]
    public function 行の無い孤児で中身が合えば採用し作らない(): void
    {
        $name = $this->orphan(true);
        [$calls, $before] = $this->recorder();
        $loaded = false;

        $result = $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, function () use (&$loaded): void {
            $loaded = true;
        }, $before);

        $this->assertSame(['name' => $name, 'adopted' => true], $result);
        $this->assertSame([], $calls->getArrayCopy());
        $this->assertFalse($loaded);
    }

    #[Test]
    public function 中身が合わない孤児は_collision(): void
    {
        $name = $this->orphan(false);

        try {
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, $this->copyFromBuilt(), $this->recorder()[1]);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::MST_DATABASE_COLLISION, $e->errorCode);
            $this->assertTrue($this->databaseExists($name));
        }
    }

    #[Test]
    public function スキーマ版が違う孤児は_collision(): void
    {
        $name = $this->orphan(true);

        $this->expectException(MasterDeployRunException::class);
        $this->expectExceptionMessage('同じ名前の版の DB が既にあり');
        $this->provisioner->provision($name, str_repeat('0', 64), $this->tables, null, $this->copyFromBuilt(), $this->recorder()[1]);
    }

    #[Test]
    public function sys_に行がある_db_は採用行_id_が_null_なら_collision_同じ_id_なら採用(): void
    {
        $name = (string) $this->deploy['mst_database'];
        $id = (int) $this->deploy['sys_deploy_master_id'];

        try {
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, $this->copyFromBuilt(), $this->recorder()[1]);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::MST_DATABASE_COLLISION, $e->errorCode);
        }

        $this->assertSame(
            ['name' => $name, 'adopted' => true],
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, $id, $this->copyFromBuilt(), $this->recorder()[1]),
        );
        try {
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, $id + 100, $this->copyFromBuilt(), $this->recorder()[1]);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::MST_DATABASE_COLLISION, $e->errorCode);
        }
    }

    #[Test]
    public function 投入の失敗は_load_failed_で安全な文言になる(): void
    {
        $name = $this->databases->naming->workName();

        try {
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, static function (): void {
                throw new RuntimeException('投入元の事情');
            }, $this->recorder()[1]);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::LOAD_FAILED, $e->errorCode);
            $this->assertStringStartsWith('DB への投入に失敗しました: ', $e->getMessage());
            $this->assertSame(500, $e->httpStatus);
            // 作った DB の掃除は呼び出し側（created に入っている）の役目
            $this->assertTrue($this->databaseExists($name));
        }
    }

    #[Test]
    public function 往復検査の不一致は_load_failed(): void
    {
        $name = $this->databases->naming->workName();

        try {
            $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, static function (): void {}, $this->recorder()[1]);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::LOAD_FAILED, $e->errorCode);
            $this->assertStringContainsString('往復検査の不一致', $e->getMessage());
        }
    }

    #[Test]
    public function force_create_は同名の判定をせず作る(): void
    {
        $name = $this->databases->naming->workName();
        [$calls, $before] = $this->recorder();

        $result = $this->provisioner->provision($name, $this->fingerprint, $this->tables, null, $this->copyFromBuilt(), $before, true);

        $this->assertSame(['name' => $name, 'adopted' => false], $result);
        $this->assertSame([$name], $calls->getArrayCopy());
    }

    #[Test]
    public function is_usable_は_4_条件を見て_manifest_が_null_なら往復検査を省く(): void
    {
        $base = $this->databases->inspector->schemaFingerprint($this->databases->connection(), $this->databases->naming->baseDatabase());
        $master = DB::connection('system')->table('sys_deploy_master')->where('id', $this->deploy['sys_deploy_master_id'])->first();
        $this->assertNotNull($master);

        $this->assertTrue($this->provisioner->isUsable($master, $this->tables, $base));
        $this->assertTrue($this->provisioner->isUsable($master, null, $base));
        $this->assertFalse($this->provisioner->isUsable($master, $this->tables, str_repeat('0', 64)));
        $this->assertFalse($this->provisioner->isUsable($master, [['name' => 'mst_item', 'row_count' => 99, 'data_sha256' => 'x'], ...$this->tables], $base));
        $this->assertTrue($this->provisioner->isUsable($master, null, $base));

        $dropped = clone $master;
        $dropped->mst_dropped_at = '2026-11-23 12:00:00';
        $this->assertFalse($this->provisioner->isUsable($dropped, null, $base));

        $this->dropDatabase((string) $master->mst_database);
        $this->assertFalse($this->provisioner->isUsable($master, null, $base));
    }
}
