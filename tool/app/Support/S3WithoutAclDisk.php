<?php

namespace App\Support;

use Aws\CommandInterface;
use Aws\Middleware;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * ACL を送らない s3 の disk（driver 名 `s3_without_acl`。R24 の IAM の決定。api.md 15.2）
 *
 * Laravel の標準の s3 ドライバー（Flysystem の AWS アダプター）は、書き込みのたびに `ACL`（既定は `private`）を必ず付ける。
 * 成果物のバケットは ACL 無効（BucketOwnerEnforced）で運用し、権限はバケットポリシーで決めるので、ACL を送らないようにする。
 * 標準のドライバーで作った disk の S3 クライアントに、コマンドから `ACL` を外す処理を足すだけで、ほかは標準のドライバーと同じ
 * （資格情報・root・options・endpoint などの設定の読み方も同じ）。
 */
final class S3WithoutAclDisk
{
    public const DRIVER = 's3_without_acl';

    /** ACL を受け取り、Flysystem が付けてくる S3 のコマンド（マルチパートの開始とコピーも含む） */
    private const COMMANDS = ['PutObject', 'CreateMultipartUpload', 'CopyObject'];

    /**
     * @param  array<string, mixed>  $config  disk の設定（`driver` 以外は標準の s3 と同じ）
     */
    public static function create(FilesystemManager $manager, array $config): FilesystemAdapter
    {
        $disk = $manager->createS3Driver($config);
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new RuntimeException('s3 の disk を作れませんでした（想定外の型: '.$disk::class.'）。');
        }

        // 'init' の段階（リクエストを組み立てる前）でコマンドから外す
        $disk->getClient()->getHandlerList()->appendInit(
            Middleware::mapCommand(static function (CommandInterface $command): CommandInterface {
                if (in_array($command->getName(), self::COMMANDS, true) && isset($command['ACL'])) {
                    unset($command['ACL']);
                }

                return $command;
            }),
            'without_acl',
        );

        return $disk;
    }
}
