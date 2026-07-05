<?php

Route::group([
    'prefix' => 'api/agent',
    'namespace' => 'Modules\AgentApi\Http\Controllers',
], function () {
    Route::get('/ping', 'PingController@ping');

    Route::group(['middleware' => \Modules\AgentApi\Http\Middleware\AgentApiAuth::class], function () {
        Route::get('/mailboxes', 'MailboxesController@index');
        Route::get('/conversations', 'ConversationsController@index');
        Route::get('/conversations/{id}', 'ConversationsController@show');
        Route::post('/conversations', 'ConversationsController@store');
        Route::post('/conversations/{id}/reply', 'ConversationsController@reply');
        Route::post('/conversations/{id}/note', 'ConversationsController@note');
        Route::patch('/conversations/{id}', 'ConversationsController@update');
        Route::get('/customers', 'CustomersController@index');
        Route::post('/customers', 'CustomersController@store');
        Route::put('/customers/{id}', 'CustomersController@update');
        Route::get('/customers/{id}/conversations', 'CustomersController@conversations');
    });
});
