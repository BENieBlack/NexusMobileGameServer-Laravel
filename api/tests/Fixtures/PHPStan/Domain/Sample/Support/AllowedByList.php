<?php

namespace Tests\Fixtures\PHPStan\Domain\Sample\Support;

use Illuminate\Support\Facades\DB;

class AllowedByList
{
    public function allowed(): void
    {
        DB::connection('system')->table('sys_sharding_node')->increment('current_player_count');
    }
}

class NotAllowed
{
    public function violates(): void
    {
        DB::connection('system')->table('sys_sharding_node')->increment('current_player_count');
    }
}
