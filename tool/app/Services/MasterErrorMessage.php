<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * 利用者に出してよい例外の文言（状態を持たない）
 */
class MasterErrorMessage
{
    /**
     * 利用者に出してよい例外の文言。QueryException の message は SQL とバインド値（シートの値）を含むので、中の PDOException（DB の文言だけ）を使う
     */
    public static function safeMessage(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return mb_substr($e->getPrevious()?->getMessage() ?? 'DB がクエリを拒否しました', 0, 500);
        }

        return mb_substr($e->getMessage(), 0, 500);
    }
}
