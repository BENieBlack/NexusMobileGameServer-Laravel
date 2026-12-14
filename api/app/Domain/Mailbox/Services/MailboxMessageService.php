<?php

namespace App\Domain\Mailbox\Services;

use App\Models\Shard\TrxMailbox;
use App\Repositories\Master\MstMessageRepository;
use Nexus\Core\Support\CustomCollection;

/**
 * MailboxMessageService
 *
 * メールの表示文言（タイトル・本文）を決める。
 * 多言語の文言の引き当てと、テンプレートのレンダリングだけを担う（業務・表示ロジック）。
 * API の形（キー名・ラベル・アイコンの付与）に整えるのは Response の責務なので、ここでは行わない。
 */
class MailboxMessageService
{
    public function __construct(
        private readonly TemplateEngine $templateEngine,
        private readonly MstMessageRepository $mstMessageRepository,
    ) {}

    /**
     * メールごとのタイトルと本文を、リクエストの言語でレンダリングして返す
     *
     * 言語の選択（該当言語の行が無ければ既定言語の行）は MstMessageRepository が JOIN で済ませている。
     *
     * @param  CustomCollection<int, TrxMailbox>  $trxMailboxCollection
     * @return array<int, array{title: string, body: string}> trx_mailbox.id をキーにした文言
     */
    public function renderMessages(CustomCollection $trxMailboxCollection): array
    {
        $messages = [];
        foreach ($trxMailboxCollection as $trxMailbox) {
            $messages[$trxMailbox->getId()] = $this->renderOne($trxMailbox);
        }

        return $messages;
    }

    /**
     * @return array{title: string, body: string}
     */
    private function renderOne(TrxMailbox $trxMailbox): array
    {
        // マスターのキャッシュから引く（SELECT は出ない）。メッセージが無ければ空文字
        $mstMessageId = $trxMailbox->mstMailbox?->getMstMessageId();
        $mstMessage = $mstMessageId === null ? null : $this->mstMessageRepository->selectById($mstMessageId);

        // テンプレートレンダリング用のコンテキスト（alliance, battle などは必要に応じて追加）
        $context = ['player' => $trxMailbox->trxPlayer ?? null];
        $customParams = $trxMailbox->getCustomParams() ?? [];

        return [
            'title' => $this->templateEngine->render($mstMessage?->getTitle() ?? '', $customParams, $context),
            'body' => $this->templateEngine->render($mstMessage?->getBody() ?? '', $customParams, $context),
        ];
    }
}
