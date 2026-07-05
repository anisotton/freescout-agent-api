<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Mailbox;
use Illuminate\Routing\Controller;

class MailboxesController extends Controller
{
    public function index()
    {
        return response()->json(['data' => []]);
    }
}
