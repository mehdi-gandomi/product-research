<?php

namespace App\Modules\TamasYar\Http\Controllers;

use App\Modules\TamasYar\Contracts\TeamDirectory;
use App\Modules\TamasYar\TamasYar;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

class TamasController extends Controller
{
    private function module(Request $request, bool $adminOnly = false): TamasYar
    {
        abort_unless($request->user()?->shop_id, 403);
        abort_unless(in_array($request->user()->role, $adminOnly ? ['admin'] : ['admin', 'sales'], true), 403);

        return new TamasYar((int) $request->user()->shop_id);
    }

    /** Panel actions other than the toggle need the module switched on. */
    private function enabledModule(Request $request): TamasYar
    {
        $module = $this->module($request);
        abort_unless($module->enabled(), 403, __('tamasyar::tamasyar.errors.module_off'));

        return $module;
    }

    // ---- Panel ----

    public function toggle(Request $request)
    {
        $this->module($request, adminOnly: true)->setEnabled($request->boolean('enabled'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function settings(Request $request)
    {
        $fields = $request->validate([
            'dedupe_window_hours' => 'required|integer|min:1|max:720',
            'sla_minutes' => 'required|integer|min:1|max:10080',
            'business_start' => 'required|date_format:H:i',
            'business_end' => 'required|date_format:H:i',
            'business_days' => 'nullable|array',
            'business_days.*' => 'integer|min:0|max:6',
            'tamas_secret' => 'nullable|string|min:16|max:255',
        ]);
        $module = $this->module($request, adminOnly: true);
        $module->savePolicy(
            $fields['dedupe_window_hours'], $fields['sla_minutes'],
            $fields['business_start'], $fields['business_end'],
            array_map('intval', $fields['business_days'] ?? []),
        );
        if ($request->boolean('disconnect')) {
            $module->saveSecret(null);
        } elseif (! empty($fields['tamas_secret'])) {
            $module->saveSecret($fields['tamas_secret']);
        }

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeCall(Request $request)
    {
        $fields = $request->validate([
            'caller_number' => 'required|string|max:30',
            'caller_name' => 'nullable|string|max:120',
            'called_at' => 'nullable|date',
            'note' => 'nullable|string|max:500',
        ]);
        $result = $this->enabledModule($request)->ingest($fields, 'manual');

        return back()->with('success', __($result['merged']
            ? 'tamasyar::tamasyar.messages.merged' : 'tamasyar::tamasyar.messages.registered'));
    }

    public function import(Request $request)
    {
        $request->validate([
            'csv_file' => 'nullable|file|max:2048',
            'csv_text' => 'nullable|string|max:200000',
        ]);
        $csv = $request->hasFile('csv_file')
            ? (string) file_get_contents($request->file('csv_file')->getRealPath())
            : (string) $request->input('csv_text', '');
        abort_if(trim($csv) === '', 422, __('tamasyar::tamasyar.errors.empty_csv'));
        $counts = $this->enabledModule($request)->importCsv($csv);

        return back()->with('success', __('tamasyar::tamasyar.messages.imported', $counts));
    }

    public function simulate(Request $request)
    {
        $fields = $request->validate([
            'caller_number' => 'nullable|string|max:30',
            'caller_name' => 'nullable|string|max:120',
            'minutes_ago' => 'nullable|integer|min:0|max:10080',
        ]);
        $this->enabledModule($request)->simulate(
            $fields['caller_number'] ?? null,
            $fields['caller_name'] ?? null,
            now()->subMinutes($fields['minutes_ago'] ?? 0),
        );

        return back()->with('success', __('tamasyar::tamasyar.messages.simulated'));
    }

    public function assign(Request $request, int $id)
    {
        $fields = $request->validate(['assignee_user_id' => 'nullable|integer']);
        $this->enabledModule($request)->assign($id, $fields['assignee_user_id'] ?? null, $request->user()->id);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function status(Request $request, int $id)
    {
        $fields = $request->validate([
            'status' => 'required|in:'.implode(',', TamasYar::STATUSES),
            'note' => 'nullable|string|max:500',
        ]);
        $this->enabledModule($request)->setStatus($id, $fields['status'], $request->user()->id, $fields['note'] ?? null);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function attempt(Request $request, int $id)
    {
        $fields = $request->validate([
            'kind' => 'required|in:call,message,note',
            'outcome' => 'nullable|string|max:60',
            'body' => 'nullable|string|max:1000',
        ]);
        $this->enabledModule($request)->logAttempt(
            $id, $fields['kind'], $fields['outcome'] ?? null, $fields['body'] ?? null, $request->user()->id
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeTemplate(Request $request)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:120',
            'channel' => 'required|in:'.implode(',', TamasYar::TEMPLATE_CHANNELS),
            'body' => 'required|string|max:1000',
        ]);
        $this->enabledModule($request)->saveTemplate($fields['name'], $fields['channel'], $fields['body']);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleTemplate(Request $request, int $id)
    {
        $this->enabledModule($request)->setTemplateActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function updateTemplate(Request $request, int $id)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:120',
            'channel' => 'required|in:'.implode(',', TamasYar::TEMPLATE_CHANNELS),
            'body' => 'required|string|max:1000',
        ]);
        $this->enabledModule($request)->updateTemplate($id, $fields['name'], $fields['channel'], $fields['body']);

        return back()->with('success', __('shop.messages.saved'));
    }

    /** Identity, auto-send rules and channel keys (admin, encrypted). */
    public function messaging(Request $request)
    {
        $rules = [
            'business_name' => 'nullable|string|max:120',
            'link' => 'nullable|url:http,https|max:500',
            'auto_channel' => 'required|in:'.implode(',', TamasYar::TEMPLATE_CHANNELS),
            'daily_cap' => 'required|integer|min:1|max:20',
        ];
        foreach (TamasYar::TEMPLATE_CHANNELS as $channel) {
            $rules[$channel.'_url'] = 'nullable|url:http,https|max:500';
            $rules[$channel.'_key'] = 'nullable|string|max:500';
            $rules[$channel.'_sender'] = 'nullable|string|max:60';
        }
        $fields = $request->validate($rules);
        $module = $this->module($request, adminOnly: true);
        $module->saveMessagingPolicy(
            $fields['business_name'] ?? '', $fields['link'] ?? '',
            $request->boolean('auto_send'), $fields['auto_channel'], $fields['daily_cap'],
        );
        $module->saveMessengerSettings($fields, $request->boolean('clear_keys'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function autoSend(Request $request)
    {
        $counts = $this->enabledModule($request)->autoSendDue();

        return back()->with('success', __('tamasyar::tamasyar.messages.auto_sent', $counts));
    }

    public function send(Request $request, int $id)
    {
        $fields = $request->validate([
            'template_id' => 'nullable|integer',
            'channel' => 'nullable|in:'.implode(',', TamasYar::TEMPLATE_CHANNELS),
        ]);
        $message = $this->enabledModule($request)->sendMessage(
            $id, $fields['template_id'] ?? null, $fields['channel'] ?? null, $request->user()->id
        );

        return back()->with('success', __('tamasyar::tamasyar.messages.send_'.$message->status));
    }

    public function reply(Request $request, int $id)
    {
        $fields = $request->validate(['note' => 'nullable|string|max:500']);
        $this->enabledModule($request)->markReplied($id, $request->user()->id, $fields['note'] ?? null);

        return back()->with('success', __('tamasyar::tamasyar.messages.replied'));
    }

    public function callback(Request $request, int $id)
    {
        $fields = $request->validate([
            'callback_at' => 'nullable|date',
            'note' => 'nullable|string|max:500',
        ]);
        $this->enabledModule($request)->scheduleCallback(
            $id,
            ! empty($fields['callback_at']) ? Carbon::parse($fields['callback_at']) : null,
            $request->user()->id, $fields['note'] ?? null,
        );

        return back()->with('success', __('tamasyar::tamasyar.messages.callback_saved'));
    }

    public function convert(Request $request, int $id)
    {
        $fields = $request->validate([
            'title' => 'nullable|string|max:255',
            'amount' => 'required|integer|min:1|max:999999999999',
            'qty' => 'nullable|integer|min:1|max:100000',
            'note' => 'nullable|string|max:500',
        ]);
        $call = $this->enabledModule($request)->convertToOrder($id, $fields, $request->user()->id);

        return back()->with('success', __('tamasyar::tamasyar.messages.converted', ['order' => $call->order_id]));
    }

    // ---- Signed Issabel/Asterisk webhook ----

    /**
     * POST /hooks/calls/{shop} — see App\TamasYar for the signature
     * contract. Module off is rejected before anything is stored;
     * answered calls are acknowledged and ignored.
     */
    public function webhook(Request $request, int $shop)
    {
        // Soft shop reference: the host adapter confirms the shop exists.
        abort_unless(app(TeamDirectory::class)->shopExists($shop), 404);
        $module = new TamasYar($shop);
        abort_unless($module->enabled(), 403, __('tamasyar::tamasyar.errors.module_off'));
        abort_unless($module->configured(), 503, __('tamasyar::tamasyar.errors.not_configured'));

        $timestamp = (string) $request->header('X-Tamas-Timestamp', '');
        $signature = (string) $request->header('X-Tamas-Signature', '');
        abort_unless($module->verify($timestamp, $signature, $request->getContent()),
            401, __('tamasyar::tamasyar.errors.bad_signature'));

        $payload = $request->json()->all();
        abort_unless(is_array($payload) && $payload !== [], 422);
        $data = TamasYar::fromWebhook($payload);
        if ($data === null) {
            return response()->json(['ignored' => true]);
        }
        $result = $module->ingest($data, 'webhook');
        $call = $result['call'];

        return response()->json([
            'id' => (int) $call->id,
            'status' => $call->status,
            'duplicate' => $result['duplicate'],
            'merged' => $result['merged'],
            'repeat_count' => (int) $call->repeat_count,
            'due_at' => $call->due_at ? Carbon::parse($call->due_at)->toIso8601String() : null,
        ], $result['duplicate'] || $result['merged'] ? 200 : 201);
    }
}
