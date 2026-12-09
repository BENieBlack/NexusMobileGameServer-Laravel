<?php

namespace Tests\Fixtures\PHPStan\Domain\Sample\UseCases;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DirectWriteInUseCase
{
    public function violates(Model $model): void
    {
        DB::table('trx_item')->where('id', 1)->update(['a' => 1]);
        DB::connection('shard1')->statement('delete from trx_item');
        DB::transaction(fn () => 1);
        SampleWriteModel::insert([]);
        SampleWriteModel::query()->update(['a' => 1]);
        $model->increment('a');
        $model->newQuery()->delete();
    }

    public function allowed(Model $model): void
    {
        DB::select('select 1');
        SampleWriteModel::query()->where('id', 1)->get();
        $model->getKey();
    }
}

class SampleWriteModel extends Model {}
