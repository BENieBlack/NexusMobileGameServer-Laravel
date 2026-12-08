<?php

namespace App\Domain\Guild\UseCases;

use App\Adapters\Guild\GuildAdapter;
use App\Domain\_BaseUseCase;
use App\Domain\Guild\Responses\DetailResponse;
use App\Exceptions\GameErrorCode;
use App\Exceptions\GameException;
use App\Repositories\System\SysGuildRepository;

/**
 * DetailUseCase
 *
 * ギルド詳細取得ユースケース
 */
class DetailUseCase extends _BaseUseCase
{
    public function __construct(
        private readonly SysGuildRepository $sysGuildRepository,
    ) {}

    /**
     * ギルド詳細取得処理を実行
     *
     * @param  int  $guildId  ギルドID
     *
     * @throws GameException
     */
    public function handle(int $guildId): DetailResponse
    {
        // 読み取りだけなのでトランザクションを張らない（全接続の BEGIN/COMMIT を省く）
        return $this->executeReadOnly(function () use ($guildId) {
            // RepositoryはModelを返すため、DTOへの変換はここで行う
            $guild = $this->sysGuildRepository->selectById($guildId);

            if ($guild === null) {
                throw new GameException(
                    GameErrorCode::GUILD_NOT_FOUND,
                    "Guild not found: {$guildId}"
                );
            }

            return DetailResponse::from(GuildAdapter::toDto($guild));
        });
    }
}
