<?php

namespace Modules\AgentApi\Http\Controllers;

use Illuminate\Routing\Controller;

class PingController extends Controller
{
    public function ping()
    {
        return response()->json(['status' => 'ok', 'module' => 'agentapi']);
    }
}
