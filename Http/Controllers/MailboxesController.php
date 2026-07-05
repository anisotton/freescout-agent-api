<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Mailbox;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class MailboxesController extends Controller
{
    public function index()
    {
        $mailboxes = Mailbox::orderBy('id')->get()->map(function ($m) {
            return Format::mailbox($m);
        })->values()->toArray();

        return response()->json(['data' => $mailboxes]);
    }
}
