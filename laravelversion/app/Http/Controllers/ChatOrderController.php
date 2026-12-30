<?php

namespace App\Http\Controllers;

use App\ChatOrder;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatOrderController extends Controller
{
    /**
     * Signed "order from chat" endpoint for a future Dadban Sales
     * connection. See App\ChatOrder for the signature contract.
     */
    public function store(Request $request, int $shop)
    {
        $chat = new ChatOrder(new Store($shop));
        abort_unless(DB::table('shops')->find($shop), 404);
        abort_unless($chat->configured(), 503, __('shop.chat_order.not_configured'));

        $timestamp = (string) $request->header('X-Chat-Order-Timestamp', '');
        $signature = (string) $request->header('X-Chat-Order-Signature', '');
        abort_unless($chat->verify($timestamp, $signature, $request->getContent()), 401, __('shop.chat_order.bad_signature'));

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $request->merge(['idempotency_key' => $idempotencyKey]);
        validator(['idempotency_key' => $idempotencyKey], [
            'idempotency_key' => 'required|string|min:8|max:100|regex:/^[A-Za-z0-9._-]+$/D',
        ])->validate();

        $payload = $request->json()->all();
        abort_unless(is_array($payload), 422);

        return response()->json($chat->create($payload, $idempotencyKey));
    }

    /** Panel setting (admin only): save or clear the encrypted secret. */
    public function settings(Request $request)
    {
        abort_unless(auth()->user()->shop_id && auth()->user()->role === 'admin', 403);
        $chat = new ChatOrder(new Store(auth()->user()->shop_id));
        if ($request->boolean('disconnect')) {
            $chat->saveSecret(null);
        } else {
            $data = validator($request->only('chat_secret'), [
                'chat_secret' => 'required|string|min:16|max:255',
            ])->validate();
            $chat->saveSecret($data['chat_secret']);
        }

        return back()->with('success', __('shop.chat_order.saved'));
    }
}
