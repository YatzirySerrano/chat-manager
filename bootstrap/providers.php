<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\OperationsServiceProvider;
use App\Providers\SynologySheetsServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    OperationsServiceProvider::class,
    SynologySheetsServiceProvider::class,
];
