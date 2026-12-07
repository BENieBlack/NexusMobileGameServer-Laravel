<?php

namespace App\Models\System;

/**
 * SysInformation Model
 *
 * お知らせテーブル（sys_information）。運営が DB へ直接登録する。読み取り専用（setter なし）
 *
 * @property int $id
 * @property string $title
 * @property string $category
 * @property string $url
 * @property int $display_order
 * @property string $start_at
 * @property ?string $end_at
 * @property ?string $created_at
 * @property ?string $updated_at
 */
class SysInformation extends _BaseSys
{
    protected $table = 'sys_information';

    /** @var list<string> */
    protected array $selectKeys = ['id'];

    /** @var list<string> */
    protected $fillable = [
        'title',
        'category',
        'url',
        'display_order',
        'start_at',
        'end_at',
    ];

    public function getId(): int
    {
        return (int) $this->getAttribute('id');
    }

    public function getTitle(): string
    {
        return (string) $this->getAttribute('title');
    }

    public function getCategory(): string
    {
        return (string) $this->getAttribute('category');
    }

    public function getUrl(): string
    {
        return (string) $this->getAttribute('url');
    }

    public function getDisplayOrder(): int
    {
        return (int) $this->getAttribute('display_order');
    }

    /**
     * 公開開始（Y-m-d H:i:s 形式・UTC）
     */
    public function getStartAt(): string
    {
        return (string) $this->getDateAttributeString('start_at');
    }

    /**
     * 公開終了（Y-m-d H:i:s 形式・UTC）。null = 無期限
     */
    public function getEndAt(): ?string
    {
        return $this->getDateAttributeString('end_at');
    }

    /**
     * 一覧の 1 件（本文・created_at・updated_at は含めない）
     *
     * @return array<string, mixed>
     */
    public function toResponseArray(): array
    {
        return [
            'sys_information_id' => $this->getId(),
            'title' => $this->getTitle(),
            'category' => $this->getCategory(),
            'url' => $this->getUrl(),
            'display_order' => $this->getDisplayOrder(),
            'start_at' => $this->getStartAt(),
            'end_at' => $this->getEndAt(),
        ];
    }
}
