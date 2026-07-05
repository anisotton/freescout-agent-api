<?php

Route::group([
    'prefix' => 'api/agent',
    'namespace' => 'Modules\AgentApi\Http\Controllers',
], function () {
    Route::get('/ping', 'PingController@ping');
});
