<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Conversation;
use App\Customer;
use App\Events\ConversationStatusChanged;
use App\Events\ConversationUserChanged;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class ConversationsController extends Controller
{
    use ValidatesRequests;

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

    public function store(Request $request)
    {
        $this->validate($request, [
            'mailbox_id' => 'required|integer',
            'subject' => 'required|string|max:998',
            'body' => 'required|string',
            'customer_email' => 'required|email',
            'customer_name' => 'nullable|string',
            'assignee_id' => 'nullable|integer',
            'status' => 'nullable|in:active,pending,closed',
        ]);

        if (!Mailbox::find($request->input('mailbox_id'))) {
            return response()->json(['error' => 'mailbox_id inexistente'], 422);
        }

        $customer_data = [];
        if ($request->filled('customer_name')) {
            $parts = explode(' ', trim($request->input('customer_name')), 2);
            $customer_data['first_name'] = $parts[0];
            if (!empty($parts[1])) {
                $customer_data['last_name'] = $parts[1];
            }
        }
        $customer = Customer::create($request->input('customer_email'), $customer_data);
        if (!$customer) {
            return response()->json(['error' => 'customer_email inválido'], 422);
        }

        $data = [
            'type' => Conversation::TYPE_EMAIL,
            'subject' => $request->input('subject'),
            'mailbox_id' => (int) $request->input('mailbox_id'),
            'source_type' => Conversation::SOURCE_TYPE_API,
            'user_id' => $request->input('assignee_id'),
        ];
        if ($request->filled('status')) {
            $data['status'] = Format::statusCode($request->input('status'));
        }

        $threads = [[
            'type' => Thread::TYPE_MESSAGE,
            'body' => $request->input('body'),
            'created_by_user_id' => (int) config('agentapi.user_id'),
            'user_id' => $request->input('assignee_id'),
        ]];

        $result = Conversation::create($data, $threads, $customer);
        if (!$result) {
            return response()->json(['error' => 'Falha ao criar conversa'], 500);
        }

        return response()->json(['data' => Format::conversation($result['conversation'])], 201);
    }

    public function update(Request $request, $id)
    {
        $this->validate($request, [
            'status' => 'nullable|in:active,pending,closed,spam',
            'assignee_id' => 'nullable|integer',
        ]);

        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $api_user = User::find((int) config('agentapi.user_id'));

        if ($request->filled('status')) {
            $conversation->setStatus(Format::statusCode($request->input('status')), $api_user);
            $conversation->save();
            event(new ConversationStatusChanged($conversation));
        }

        if ($request->exists('assignee_id')) {
            $assignee_id = $request->input('assignee_id');
            if ($assignee_id !== null && !User::find((int) $assignee_id)) {
                return response()->json(['error' => 'assignee_id inexistente'], 422);
            }
            $conversation->setUser($assignee_id === null ? -1 : (int) $assignee_id);
            $conversation->save();
            if ($api_user) {
                event(new ConversationUserChanged($conversation, $api_user));
            }
        }

        return response()->json(['data' => Format::conversation($conversation->fresh())]);
    }

    public function reply(Request $request, $id)
    {
        return $this->addThread($request, $id, Thread::TYPE_MESSAGE);
    }

    public function note(Request $request, $id)
    {
        return $this->addThread($request, $id, Thread::TYPE_NOTE);
    }

    private function addThread(Request $request, $id, $type)
    {
        $this->validate($request, [
            'body' => 'required|string',
            'status' => 'nullable|in:active,pending,closed',
            'cc' => 'nullable|array',
            'bcc' => 'nullable|array',
        ]);

        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $data = [
            'type' => $type,
            'body' => $request->input('body'),
            'created_by_user_id' => (int) config('agentapi.user_id'),
        ];
        if ($type === Thread::TYPE_MESSAGE) {
            if ($request->filled('status')) {
                $data['status'] = Format::statusCode($request->input('status'));
            }
            if ($request->filled('cc')) {
                $data['cc'] = $request->input('cc');
            }
            if ($request->filled('bcc')) {
                $data['bcc'] = $request->input('bcc');
            }
        }

        $thread = Thread::createExtended($data, $conversation, $conversation->customer);
        if (!$thread) {
            return response()->json(['error' => 'Falha ao criar thread'], 500);
        }

        return response()->json(['data' => Format::thread($thread)], 201);
    }
}
