<?php

use App\Debug\LatencyTrace\LatencyTraceServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\DomainServiceProvider;
use App\Providers\RepositoryServiceProvider;

return [
    AppServiceProvider::class,
    RepositoryServiceProvider::class,
    DomainServiceProvider::class,
    // local / testing だけ記録の仕組みを登録する（中で環境を見る）
    LatencyTraceServiceProvider::class,
    // All package ServiceProviders are auto-discovered via composer.json extra.laravel.providers
];
