<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Conversation;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class ConversationsController extends Controller
{
    public function index(Request $request)
    {
        $query = Conversation::where('state', Conversation::STATE_PUBLISHED);

        if ($request->filled('mailbox_id')) {
            $query->where('mailbox_id', (int) $request->input('mailbox_id'));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }
        if ($request->filled('assignee_id')) {
            $query->where('user_id', (int) $request->input('assignee_id'));
        }
        if ($request->filled('status')) {
            $code = Format::statusCode($request->input('status'));
            if ($code === null) {
                return response()->json(['error' => 'status inválido: use active|pending|closed|spam'], 422);
            }
            $query->where('status', $code);
        }
        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('subject', 'like', '%'.$q.'%')
                    ->orWhere('customer_email', 'like', '%'.$q.'%');
                if (ctype_digit($q)) {
                    $sub->orWhere('number', (int) $q);
                }
            });
        }

        $paginator = $query->orderBy('last_reply_at', 'desc')
            ->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::conversation($c);
        }));
    }

    public function show($id)
    {
        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $threads = $conversation->threads()
            ->whereIn('type', [\App\Thread::TYPE_CUSTOMER, \App\Thread::TYPE_MESSAGE, \App\Thread::TYPE_NOTE])
            ->where('state', \App\Thread::STATE_PUBLISHED)
            ->orderBy('created_at')
            ->get()
            ->map(function ($t) {
                return Format::thread($t);
            })->values()->toArray();

        $data = Format::conversation($conversation);
        $data['threads'] = $threads;

        return response()->json(['data' => $data]);
    }
}
