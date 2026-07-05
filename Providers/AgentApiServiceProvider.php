<?php

namespace Modules\AgentApi\Providers;

use Illuminate\Support\ServiceProvider;

class AgentApiServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'agentapi');
    }

    public function register()
    {
    }
}
