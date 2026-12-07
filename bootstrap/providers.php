<?php

use App\Providers\AgentsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\CollaborationServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\KnowledgeServiceProvider;
use App\Providers\NativeAgentsServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    CollaborationServiceProvider::class,
    AgentsServiceProvider::class,
    NativeAgentsServiceProvider::class,
    KnowledgeServiceProvider::class,
];
