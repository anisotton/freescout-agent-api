<?php

namespace Modules\AgentApi\Http;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;

class Format
{
    public static function mailbox(Mailbox $mailbox)
    {
        return [
            'id' => $mailbox->id,
            'name' => $mailbox->name,
            'email' => $mailbox->email,
        ];
    }

    public static function conversation(Conversation $c)
    {
        return [
            'id' => $c->id,
            'number' => $c->number,
            'subject' => $c->subject,
            'status' => self::statusName((int) $c->status),
            'mailbox_id' => $c->mailbox_id,
            'customer_id' => $c->customer_id,
            'customer_email' => $c->customer_email,
            'assignee_id' => $c->user_id,
            'threads_count' => $c->threads_count,
            'last_reply_at' => (string) $c->last_reply_at,
            'created_at' => (string) $c->created_at,
        ];
    }

    public static function thread(Thread $t)
    {
        return [
            'id' => $t->id,
            'type' => self::threadTypeName((int) $t->type),
            'body' => $t->body,
            'from' => $t->from,
            'to' => $t->getToArray(),
            'cc' => $t->getCcArray(),
            'author' => $t->created_by_user_id
                ? ['kind' => 'user', 'id' => $t->created_by_user_id]
                : ['kind' => 'customer', 'id' => $t->created_by_customer_id],
            'created_at' => (string) $t->created_at,
        ];
    }

    public static function customer(Customer $customer)
    {
        return [
            'id' => $customer->id,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'company' => $customer->company,
            'emails' => $customer->emails()->pluck('email')->toArray(),
            'created_at' => (string) $customer->created_at,
        ];
    }

    public static function statusName($status)
    {
        $map = [
            Conversation::STATUS_ACTIVE => 'active',
            Conversation::STATUS_PENDING => 'pending',
            Conversation::STATUS_CLOSED => 'closed',
            Conversation::STATUS_SPAM => 'spam',
        ];

        return isset($map[$status]) ? $map[$status] : (string) $status;
    }

    public static function statusCode($name)
    {
        $map = [
            'active' => Conversation::STATUS_ACTIVE,
            'pending' => Conversation::STATUS_PENDING,
            'closed' => Conversation::STATUS_CLOSED,
            'spam' => Conversation::STATUS_SPAM,
        ];

        return isset($map[$name]) ? $map[$name] : null;
    }

    public static function threadTypeName($type)
    {
        $map = [
            Thread::TYPE_CUSTOMER => 'customer',
            Thread::TYPE_MESSAGE => 'message',
            Thread::TYPE_NOTE => 'note',
        ];

        return isset($map[$type]) ? $map[$type] : (string) $type;
    }

    public static function paginated($paginator, callable $formatter)
    {
        return [
            'data' => array_map($formatter, $paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public static function perPage($request)
    {
        return max(1, min(100, (int) $request->input('per_page', 25)));
    }
}
