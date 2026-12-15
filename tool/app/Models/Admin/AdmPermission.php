<?php

namespace App\Models\Admin;

use Illuminate\Database\Eloquent\Model;

/**
 * ロールに許可するページ（許可リスト）。行が有る組み合わせだけが許可で、行が無ければ許可しない。
 */
class AdmPermission extends Model
{
    protected $connection = 'admin';

    protected $table = 'adm_permission';

    protected $fillable = ['adm_role_id', 'adm_page_id'];
}
