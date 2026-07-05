<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Conversation;
use App\Customer;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class CustomersController extends Controller
{
    use ValidatesRequests;

    public function index(Request $request)
    {
        $query = Customer::select('customers.*')->distinct()
            ->leftJoin('emails', 'emails.customer_id', '=', 'customers.id');

        if ($request->filled('email')) {
            $query->where('emails.email', $request->input('email'));
        } elseif ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('emails.email', 'like', '%'.$q.'%')
                    ->orWhere('customers.first_name', 'like', '%'.$q.'%')
                    ->orWhere('customers.last_name', 'like', '%'.$q.'%')
                    ->orWhere('customers.company', 'like', '%'.$q.'%');
            });
        }

        $paginator = $query->orderBy('customers.id')->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::customer($c);
        }));
    }

    public function store(Request $request)
    {
        $this->validate($request, [
            'email' => 'required|email',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
        ]);

        $customer = Customer::create(
            $request->input('email'),
            $request->only(['first_name', 'last_name', 'company'])
        );
        if (!$customer) {
            return response()->json(['error' => 'email inválido'], 422);
        }

        return response()->json(['data' => Format::customer($customer)], 201);
    }

    public function update(Request $request, $id)
    {
        $this->validate($request, [
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
        ]);

        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['error' => 'Cliente não encontrado'], 404);
        }

        $customer->setData($request->only(['first_name', 'last_name', 'company']), true, true);

        return response()->json(['data' => Format::customer($customer->fresh())]);
    }

    public function conversations(Request $request, $id)
    {
        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['error' => 'Cliente não encontrado'], 404);
        }

        $paginator = Conversation::where('customer_id', $customer->id)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->orderBy('last_reply_at', 'desc')
            ->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::conversation($c);
        }));
    }
}
