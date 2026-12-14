<?php

namespace Tests\Feature;

use App\Exceptions\MasterDeployRunException;
use App\Services\MasterArtifactStore;
use App\Services\MasterArtifactVerifier;
use App\Services\MasterVersionDatabase;
use App\Services\MasterVersionDatabaseProvisioner;
use App\Services\MasterVersionRestorer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;

/**
 * MasterVersionRestorer（版の復元。db.md 4.8・6.6）のテスト。実物の MySQL（db-core のテスト用 DB）に、実物の build で版を作って確かめる。
 * 基底の状態（phase・一時ディレクトリ・beginCreate）は Closure で受けるので、呼ばれた順と引数で確かめる
 */
class MasterVersionRestorerTest extends MasterVersionedTestCase
{
    private MasterVersionRestorer $restorer;

    /** @var list<string> Closure が呼ばれた記録 */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $databases = new MasterVersionDatabase;
        $this->restorer = new MasterVersionRestorer($databases, new MasterVersionDatabaseProvisioner($databases), new MasterArtifactStore, new MasterArtifactVerifier);
        $this->calls = [];
    }

    private function master(int $id): object
    {
        $master = DB::connection('system')->table('sys_deploy_master')->where('id', $id)->first();
        $this->assertNotNull($master);

        return $master;
    }

    /**
     * @return array{0: \Closure, 1: \Closure, 2: \Closure}
     */
    private function hooks(): array
    {
        return [
            function (string $phase): void {
                $this->calls[] = 'phase:'.$phase;
            },
            function (): string {
                $this->calls[] = 'tempDir';
                $dir = sys_get_temp_dir().'/nexus-restorer-test-'.bin2hex(random_bytes(4));
                mkdir($dir, 0755, true);
                $this->beforeApplicationDestroyed(static fn () => is_dir($dir) && File::deleteDirectory($dir));

                return $dir;
            },
            function (string $name): void {
                $this->calls[] = 'create:'.$name;
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ensure(object $master, string $unavailable, string $mismatch, bool $dryRun): array
    {
        [$phase, $tempDir, $before] = $this->hooks();

        return $this->restorer->ensureUsable($master, $unavailable, $mismatch, $dryRun, $phase, $tempDir, $before);
    }

    #[Test]
    public function 使える既存のdbはそのまま使いclosureは呼ばない(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);

        $result = $this->ensure($master, MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, MasterDeployRunException::SCHEMA_MISMATCH, false);

        $this->assertFalse($result['restored']);
        $this->assertSame($a['mst_database'], $result['mst_database']);
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function 使えなければ成果物から作り直し_phaseと作る直前の名前をclosureで渡す(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        $this->dropDatabase($a['mst_database']);

        $result = $this->ensure($master, MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, MasterDeployRunException::SCHEMA_MISMATCH, false);

        $this->assertTrue($result['restored']);
        $this->assertSame($a['mst_database'], $result['mst_database']);
        $this->assertTrue($this->databaseExists($result['mst_database']));
        $this->assertSame(2, DB::connection('master')->table($result['mst_database'].'.mst_item')->count());
        $this->assertSame(['phase:version_db', 'tempDir', 'create:'.$a['mst_database']], $this->calls);
    }

    #[Test]
    public function dry_runはdbを作らず復元後の名前だけ返す(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        $this->dropDatabase($a['mst_database']);

        $result = $this->ensure($master, MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, MasterDeployRunException::SCHEMA_MISMATCH, true);

        $this->assertTrue($result['restored']);
        $this->assertSame($a['mst_database'], $result['mst_database']);
        $this->assertFalse($this->databaseExists($a['mst_database']));
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function 成果物も無ければ渡されたunavailableのコードで投げる_422(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        $this->dropDatabase($a['mst_database']);
        Storage::disk(MasterArtifactStore::DISK)->deleteDirectory($a['artifact_dir']);

        try {
            $this->ensure($master, MasterDeployRunException::ACTIVATE_TARGET_DROPPED, MasterDeployRunException::ACTIVATE_TARGET_DROPPED, false);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::ACTIVATE_TARGET_DROPPED, $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
        }
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function 成果物が検証に通らなければunavailableのコードに包み直して元をpreviousに残す(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        $this->dropDatabase($a['mst_database']);
        $disk = Storage::disk(MasterArtifactStore::DISK);
        $file = collect($disk->files($a['artifact_dir']))->first(static fn (string $f): bool => ! str_ends_with($f, 'manifest.json'));
        $this->assertNotNull($file);
        $disk->delete($file);

        try {
            $this->ensure($master, MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, MasterDeployRunException::SCHEMA_MISMATCH, false);
            $this->fail('例外が出るはず');
        } catch (MasterDeployRunException $e) {
            $this->assertSame(MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertStringContainsString('検証に通らない', $e->getMessage());
            $this->assertInstanceOf(MasterDeployRunException::class, $e->getPrevious());
        }
        $this->assertFalse($this->databaseExists($a['mst_database']));
    }

    #[Test]
    public function スキーマ版が合わなければ渡されたコードで投げ_schema_mismatchは422_それ以外は409(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        DB::connection('master')->statement('ALTER TABLE mst_empty ADD COLUMN note VARCHAR(10) NULL');

        foreach ([[MasterDeployRunException::SCHEMA_MISMATCH, 422], [MasterDeployRunException::ACTIVATE_TARGET_DROPPED, 409]] as [$code, $status]) {
            try {
                $this->ensure($master, MasterDeployRunException::ROLLBACK_TARGET_UNAVAILABLE, $code, false);
                $this->fail('例外が出るはず');
            } catch (MasterDeployRunException $e) {
                $this->assertSame($code, $e->errorCode);
                $this->assertSame($status, $e->httpStatus);
            }
        }
        $this->assertSame([], $this->calls);
    }

    #[Test]
    public function verify_artifactとis_usableとmanifest_tables(): void
    {
        $a = $this->buildVersion(2026112201);
        $master = $this->master((int) $a['sys_deploy_master_id']);
        $manifest = (new MasterArtifactStore)->manifest((string) $a['artifact_dir']);
        $this->assertNotNull($manifest);
        $base = (new MasterVersionDatabase)->inspector->schemaFingerprint((new MasterVersionDatabase)->connection(), $this->baseDatabaseName());

        $this->assertTrue($this->restorer->isUsable($master, $manifest, $base));
        $this->assertTrue($this->restorer->isUsable($master, null, $base));
        $this->assertFalse($this->restorer->isUsable($master, $manifest, str_repeat('0', 64)));
        $this->assertSame((string) $manifest['hash'], (string) $this->restorer->verifyArtifact($master)['hash']);
        $this->assertSame(array_column((array) $manifest['tables'], 'name'), array_column($this->restorer->manifestTables($manifest), 'name'));
    }
}
