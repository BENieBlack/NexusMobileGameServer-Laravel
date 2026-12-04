<?php

namespace Tests\Feature;

use App\Services\MasterArtifactStore;
use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * 成果物の disk を環境変数で local ⇄ s3 に切り替える設定（R24。db.md 6.5.3・api.md 15.2）のテスト。実 S3 には繋がない
 */
class MasterArtifactS3DiskTest extends TestCase
{
    private const CACHE_CONTROL = 'public, max-age=31536000, immutable';

    #[Test]
    public function 既定はどちらもlocal(): void
    {
        $disks = $this->disks([]);

        $this->assertSame('local', $disks['master_artifact']['driver']);
        $this->assertSame(public_path('masterdata'), $disks['master_artifact']['root']);
        $this->assertSame('local', $disks['master_artifact_upstream']['driver']);
        $this->assertArrayNotHasKey('options', $disks['master_artifact']);
    }

    #[Test]
    public function master_artifact_driverがs3ならs3でcachecontrolが入る(): void
    {
        $disks = $this->disks([
            'MASTER_ARTIFACT_DRIVER' => 's3',
            'MASTER_ARTIFACT_S3_KEY' => 'example-key',
            'MASTER_ARTIFACT_S3_SECRET' => 'example-secret',
            'MASTER_ARTIFACT_S3_REGION' => 'ap-northeast-1',
            'MASTER_ARTIFACT_S3_BUCKET' => 'example-bucket',
            'MASTER_ARTIFACT_S3_ENDPOINT' => 'http://minio.example:9000',
            'MASTER_ARTIFACT_S3_USE_PATH_STYLE_ENDPOINT' => 'true',
            // api の DynamoDB 用 AWS_* には落ちない
            'AWS_BUCKET' => 'other-bucket',
        ]);
        $disk = $disks['master_artifact'];

        $this->assertSame('s3_without_acl', $disk['driver']);
        $this->assertArrayNotHasKey('visibility', $disk);
        $this->assertSame('example-key', $disk['key']);
        $this->assertSame('example-secret', $disk['secret']);
        $this->assertSame('ap-northeast-1', $disk['region']);
        $this->assertSame('example-bucket', $disk['bucket']);
        $this->assertSame('http://minio.example:9000', $disk['endpoint']);
        $this->assertTrue($disk['use_path_style_endpoint']);
        $this->assertSame('masterdata', $disk['root']);
        $this->assertSame(['CacheControl' => self::CACHE_CONTROL], $disk['options']);
        $this->assertSame('local', $disks['master_artifact_upstream']['driver']);
    }

    #[Test]
    public function s3のとき書き込み用とupstreamの両方にroot_masterdataが付く(): void
    {
        $disks = $this->disks([
            'MASTER_ARTIFACT_DRIVER' => 's3',
            'MASTER_ARTIFACT_UPSTREAM_DRIVER' => 's3',
        ]);

        $this->assertSame('masterdata', $disks['master_artifact']['root']);
        $this->assertSame('masterdata', $disks['master_artifact_upstream']['root']);
    }

    #[Test]
    public function localのupstreamは別のrootのままで_masterdataにならない(): void
    {
        $disks = $this->disks(['MASTER_ARTIFACT_DRIVER' => 's3']);

        $this->assertSame('local', $disks['master_artifact_upstream']['driver']);
        $this->assertSame(storage_path('app/master_artifact_upstream'), $disks['master_artifact_upstream']['root']);
        $this->assertNotSame('masterdata', $disks['master_artifact_upstream']['root']);
    }

    #[Test]
    public function awsの環境変数だけでは専用の設定に落ちない(): void
    {
        $disk = $this->disks(['MASTER_ARTIFACT_DRIVER' => 's3', 'AWS_BUCKET' => 'other-bucket', 'AWS_DEFAULT_REGION' => 'us-east-1'])['master_artifact'];

        $this->assertNull($disk['bucket']);
        $this->assertNull($disk['region']);
    }

    #[Test]
    public function upstreamもs3に切り替えられ_cachecontrolは付けない(): void
    {
        $disks = $this->disks([
            'MASTER_ARTIFACT_UPSTREAM_DRIVER' => 's3',
            'MASTER_ARTIFACT_UPSTREAM_S3_REGION' => 'ap-northeast-1',
            'MASTER_ARTIFACT_UPSTREAM_S3_BUCKET' => 'example-upstream',
        ]);

        $this->assertSame('s3', $disks['master_artifact_upstream']['driver']);
        $this->assertSame('example-upstream', $disks['master_artifact_upstream']['bucket']);
        $this->assertArrayNotHasKey('options', $disks['master_artifact_upstream']);
        $this->assertSame('local', $disks['master_artifact']['driver']);
    }

    #[Test]
    public function s3でbucketが未設定なら環境変数名つきの例外で失敗する(): void
    {
        config(['filesystems.disks.master_artifact' => ['driver' => 's3_without_acl', 'region' => 'ap-northeast-1', 'bucket' => null]]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MASTER_ARTIFACT_S3_BUCKET');
        (new MasterArtifactStore)->isComplete('2026120101_abcdef0123456789');
    }

    #[Test]
    public function s3のupstreamでregionが未設定なら環境変数名つきの例外で失敗する(): void
    {
        config(['filesystems.disks.master_artifact_upstream' => ['driver' => 's3', 'region' => '', 'bucket' => 'example-upstream']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MASTER_ARTIFACT_UPSTREAM_S3_REGION');
        (new MasterArtifactStore('master_artifact_upstream'))->isComplete('2026120101_abcdef0123456789');
    }

    #[Test]
    public function s3への書き込みにcachecontrolが付き_キーはmasterdata付きで_manifestが最後でローカルパスに頼らない(): void
    {
        $requests = [];
        $handler = function (CommandInterface $command, RequestInterface $request) use (&$requests) {
            $requests[] = ['name' => $command->getName(), 'key' => $command['Key'] ?? null, 'cache' => $command['CacheControl'] ?? null, 'has_acl' => isset($command['ACL'])];

            return Create::promiseFor(new Result([]));
        };
        config(['filesystems.disks.master_artifact' => [
            'driver' => 's3_without_acl', 'key' => 'example-key', 'secret' => 'example-secret', 'region' => 'ap-northeast-1',
            'bucket' => 'example-bucket', 'root' => 'masterdata',
            'options' => ['CacheControl' => self::CACHE_CONTROL],
            'handler' => $handler, 'throw' => false,
        ]]);
        Storage::forgetDisk('master_artifact');

        $localDir = sys_get_temp_dir().'/s3-test-'.bin2hex(random_bytes(4));
        mkdir($localDir.'/data', 0755, true);
        file_put_contents($localDir.'/schema.json', '{}');
        file_put_contents($localDir.'/data/mst_a.ndjson', "{}\n");
        file_put_contents($localDir.'/manifest.json', '{"hash":"h"}');
        try {
            (new MasterArtifactStore)->put($localDir, '2026120101_abcdef0123456789');
        } finally {
            File::deleteDirectory($localDir);
            Storage::forgetDisk('master_artifact');
        }

        $puts = array_values(array_filter($requests, static fn (array $r): bool => $r['name'] === 'PutObject'));
        $this->assertCount(3, $puts);
        $this->assertSame('masterdata/2026120101_abcdef0123456789/manifest.json', $puts[2]['key']);
        foreach ($puts as $put) {
            $this->assertStringStartsWith('masterdata/2026120101_abcdef0123456789/', $put['key']);
        }
        foreach ($puts as $put) {
            $this->assertSame(self::CACHE_CONTROL, $put['cache']);
            // ACL 無効のバケットで運用するので、ACL は送らない（R24 の IAM の決定）
            $this->assertFalse($put['has_acl']);
        }
    }

    #[Test]
    public function マルチパートの開始とコピーのコマンドからもaclが外れる(): void
    {
        // 大きい成果物はマルチパートで書かれる（開始のコマンドに ACL が付く）。サイズの大きい本文を作るとテストのメモリが膨らむので、
        // ミドルウェアが外す対象のコマンドを S3 クライアントで直接実行して確かめる
        $sent = [];
        $handler = function (CommandInterface $command) use (&$sent) {
            $sent[$command->getName()] = isset($command['ACL']);

            return Create::promiseFor(new Result([]));
        };
        config(['filesystems.disks.master_artifact' => [
            'driver' => 's3_without_acl', 'key' => 'example-key', 'secret' => 'example-secret', 'region' => 'ap-northeast-1',
            'bucket' => 'example-bucket', 'root' => 'masterdata', 'handler' => $handler, 'throw' => false,
        ]]);
        Storage::forgetDisk('master_artifact');
        $client = Storage::disk('master_artifact')->getClient();

        $client->execute($client->getCommand('CreateMultipartUpload', ['Bucket' => 'example-bucket', 'Key' => 'k', 'ACL' => 'private']));
        $client->execute($client->getCommand('CopyObject', ['Bucket' => 'example-bucket', 'Key' => 'k2', 'CopySource' => 'example-bucket/k', 'ACL' => 'private']));
        $client->execute($client->getCommand('PutObject', ['Bucket' => 'example-bucket', 'Key' => 'k3', 'Body' => 'x', 'ACL' => 'private']));
        Storage::forgetDisk('master_artifact');

        $this->assertSame(['CreateMultipartUpload' => false, 'CopyObject' => false, 'PutObject' => false], $sent);
    }

    #[Test]
    public function 標準のs3ドライバーはaclを送る_s3_without_aclとの違いの確認(): void
    {
        $acls = [];
        $handler = function (CommandInterface $command) use (&$acls) {
            $acls[] = $command['ACL'] ?? null;

            return Create::promiseFor(new Result([]));
        };
        config(['filesystems.disks.plain_s3' => [
            'driver' => 's3', 'key' => 'example-key', 'secret' => 'example-secret', 'region' => 'ap-northeast-1',
            'bucket' => 'example-bucket', 'handler' => $handler, 'throw' => false,
        ]]);

        Storage::disk('plain_s3')->put('a.txt', 'x');

        $this->assertSame(['private'], $acls);
    }

    /**
     * 設定ファイルだけを別プロセスで読む（phpunit.xml の環境変数を引き継がない）
     *
     * @param  array<string, string>  $env
     * @return array<string, array<string, mixed>>
     */
    private function disks(array $env): array
    {
        $names = ['MASTER_ARTIFACT_DRIVER', 'MASTER_ARTIFACT_UPSTREAM_DRIVER', 'MASTER_ARTIFACT_UPSTREAM_ROOT', 'AWS_BUCKET', 'AWS_DEFAULT_REGION'];
        foreach (['MASTER_ARTIFACT_', 'MASTER_ARTIFACT_UPSTREAM_'] as $prefix) {
            foreach (['KEY', 'SECRET', 'REGION', 'BUCKET', 'ENDPOINT', 'USE_PATH_STYLE_ENDPOINT'] as $suffix) {
                $names[] = $prefix.'S3_'.$suffix;
            }
        }
        $code = 'require '.var_export(base_path('vendor/autoload.php'), true).';'
            .'new \\Illuminate\\Foundation\\Application('.var_export(base_path(), true).');'
            .'$c = require '.var_export(config_path('filesystems.php'), true).';'
            .'echo json_encode($c["disks"]);';

        $clear = array_fill_keys($names, false);
        $process = new Process([PHP_BINARY, '-r', $code], null, $env + $clear);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
