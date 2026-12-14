<?php

namespace App\Models\Master;

/**
 * MstMessage Model
 *
 * @property int $deploy_key
 * @property string $id
 * @property string $created_at
 * @property string $updated_at
 */
class MstMessage extends _BaseMst
{
    public $table = 'mst_message';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'deploy_key',
        'id',
    ];

    /**
     * @var array<string, string>
     */
    /** @var array<string, string> */
    protected $casts = [
        'deploy_key' => 'integer',
    ];

    public $timestamps = true;

    /**
     * リクエストの言語のタイトル（該当言語の行が無ければ既定言語の行）
     *
     * l10n の列は mst_message の実在するカラムではない。MstMessageRepository が
     * mst_message__l10n を JOIN して属性に載せたものを読む（載っていなければ空文字）。
     */
    public function getTitle(): string
    {
        return (string) $this->getAttribute('l10n_title');
    }

    /**
     * リクエストの言語の本文（該当言語の行が無ければ既定言語の行）
     */
    public function getBody(): string
    {
        return (string) $this->getAttribute('l10n_body');
    }

    /**
     * レスポンス用配列に変換
     */
    public function toResponseArray(): array
    {
        return parent::toResponseArray();
    }
}
