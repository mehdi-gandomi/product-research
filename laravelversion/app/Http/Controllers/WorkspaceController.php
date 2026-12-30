<?php

namespace App\Http\Controllers;

use App\ChannelConnection;
use App\DailyReport;
use App\DirectYar;
use App\EstelamYar;
use App\Jobs\SendReply;
use App\Models\Order;
use App\Models\User;
use App\Modules\TamasYar\TamasYar;
use App\NobatYar;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class WorkspaceController extends Controller
{
    private function store(): Store
    {
        abort_unless(auth()->user()->shop_id, 403);

        return new Store(auth()->user()->shop_id);
    }

    public function index(Request $request)
    {
        $s = $this->store();
        $request->validate(['q' => 'nullable|string|max:150', 'tab' => 'nullable|string|in:orders,board,inbox,finance,team,inventory,estelam,direct,nobat,tamas,reports,new', 'chat' => 'nullable|integer', 'stage' => 'nullable|string|max:30', 'item' => 'nullable|integer']);
        abort_if($request->query('tab') === 'new' && auth()->user()->role === 'finance', 403);
        $tab = $request->query('tab') ?? 'orders';
        $members = $s->rows('users')->pluck('name', 'id');
        $viewData = ['tab' => $tab, 'members' => $members, 's' => $s, 'stages' => Order::stageLabels(), 'channels' => __('shop.channel_inputs')];
        if ($tab === 'board') {
            $boardOrders = Order::ledger($s->shop)->whereIn('stage', Order::OPEN_STAGES)->orderBy('due_at')->orderByDesc('id')->get();
            $boardCustomers = $s->rows('customers')->whereIn('id', $boardOrders->pluck('customer_id'))->get()->keyBy('id');
            $closedCounts = $s->rows('orders')->whereIn('stage', ['delivered', 'cancelled', 'returned'])
                ->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage');

            return view('store', $viewData + compact('boardOrders', 'boardCustomers', 'closedCounts'));
        }
        if ($tab === 'estelam') {
            $estelam = new EstelamYar($s);
            $priceLists = $s->rows('price_lists')->orderByDesc('id')->get();
            $priceItems = $s->rows('price_items')->orderBy('price_list_id')->orderBy('code')->get()
                ->groupBy('price_list_id');
            $estelamResults = $request->filled('q') && $estelam->enabled()
                ? $estelam->search($request->query('q'), 10) : collect();
            $historyItem = $request->filled('item')
                ? $s->rows('price_items')->find($request->integer('item')) : null;
            $priceHistory = $historyItem
                ? $s->rows('price_history')->where('price_item_id', $historyItem->id)->orderByDesc('id')->get()
                : collect();
            $unanswered = $s->rows('price_inquiries')
                ->whereIn('status', ['unanswered', 'ambiguous', 'needs_human'])
                ->orderByDesc('id')->limit(30)->get();
            $recentInquiries = $s->rows('price_inquiries')->orderByDesc('id')->limit(20)->get();
            $importPreview = session('estelam_import');

            return view('store', $viewData + compact(
                'estelam', 'priceLists', 'priceItems', 'estelamResults',
                'historyItem', 'priceHistory', 'unanswered', 'recentInquiries', 'importPreview'
            ));
        }
        if ($tab === 'direct') {
            $direct = new DirectYar($s);
            $directRules = $direct->rules();
            $directProducts = $s->rows('products')->where('active', 1)->orderBy('name')->get();
            $directStats = $direct->campaignStats();
            $directSessions = $s->rows('direct_sessions')->latest('id')->limit(20)->get();
            $simulator = session('direct_simulator');

            return view('store', $viewData + compact(
                'direct', 'directRules', 'directProducts', 'directStats', 'directSessions', 'simulator'
            ));
        }
        if ($tab === 'nobat') {
            $nobat = new NobatYar($s);
            $nobat->expireUnpaid();
            $bookingServices = $s->rows('booking_services')->orderBy('name')->get();
            $bookingProviders = $s->rows('booking_providers')->orderBy('name')->get();
            $bookingShifts = $s->rows('booking_shifts')->orderBy('provider_id')->orderBy('weekday')->orderBy('starts_at')->get();
            $providerServices = $s->rows('booking_provider_services')->get()->groupBy('provider_id');
            $bookings = $s->rows('bookings')->orderBy('starts_at')->orderByDesc('id')->limit(100)->get();
            $nobatReport = $nobat->report();
            $nobatPayment = $nobat->paymentSettings();
            $bookingLink = URL::temporarySignedRoute('booking.form', now()->addDays(30), ['shop' => $s->shop]);

            return view('store', $viewData + compact(
                'nobat', 'bookingServices', 'bookingProviders', 'bookingShifts',
                'providerServices', 'bookings', 'nobatReport', 'nobatPayment', 'bookingLink'
            ));
        }
        if ($tab === 'tamas') {
            $tamas = new TamasYar($s->shop);
            $tamasStatus = $request->query('call_status');
            $tamasAssignee = $request->query('call_assignee');
            $tamasSource = $request->query('call_source');
            $tamasSearch = $request->query('call_q');
            $tamasOverdue = $request->boolean('call_overdue');
            $tamasPeriod = in_array($request->query('call_period'), ['today', 'week', 'month'], true)
                ? $request->query('call_period') : 'all';
            $tamasCalls = $tamas->enabled() ? $tamas->queue(
                $tamasStatus,
                $tamasAssignee === null || $tamasAssignee === '' ? null : (int) $tamasAssignee,
                $tamasSource, $tamasSearch, $tamasOverdue,
            ) : collect();
            $tamasTemplates = $tamas->enabled() ? $tamas->templates() : collect();
            $tamasReport = $tamas->enabled() ? $tamas->report(match ($tamasPeriod) {
                'today' => now()->startOfDay(),
                'week' => now()->subDays(7),
                'month' => now()->subDays(30),
                default => null,
            }) : null;

            return view('store', $viewData + compact(
                'tamas', 'tamasCalls', 'tamasTemplates', 'tamasStatus',
                'tamasAssignee', 'tamasSource', 'tamasSearch', 'tamasOverdue',
                'tamasPeriod', 'tamasReport'
            ));
        }
        if ($tab === 'reports') {
            $daily = (new DailyReport($s->shop))->summary();

            return view('store', $viewData + compact('daily'));
        }
        if ($tab !== 'orders') {
            return view('store', $viewData);
        }
        $orders = Order::ledger($s->shop)->latest('id');
        if ($q = $request->query('q')) {
            $q = strtr($q, array_flip(array_combine(range(0, 9), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY))));

            $orders->where(fn ($builder) => $builder->whereLike('title', "%$q%")->orWhereLike('channel_kind', "%$q%")->orWhere('id', $q)->orWhereIn('customer_id', $s->rows('customers')->select('id')->where(fn ($customers) => $customers->whereLike('mobile', "%$q%")->orWhereLike('name', "%$q%"))));
        }
        if ($request->filled('stage')) {
            $orders->where('stage', $request->query('stage'));
        }

        $orders = $orders->paginate(20)->withQueryString();
        $ids = $orders->pluck('id');
        $customers = $s->rows('customers')->whereIn('id', $orders->pluck('customer_id'))->get()->keyBy('id');
        $payments = $s->rows('payments')->whereIn('order_id', $ids)->get()->groupBy('order_id');
        $lines = $s->rows('order_lines')->whereIn('order_id', $ids)->get()->groupBy('order_id');
        $expired = $s->rows('reservations')->whereIn('order_id', $ids)->where('status', 'expired')->pluck('order_id')->flip();
        $proposals = $s->rows('order_versions')->whereIn('order_id', $ids)->where('status', 'pending')->get()->groupBy('order_id');

        return view('store', $viewData + compact('orders', 'customers', 'payments', 'proposals', 'expired', 'lines'));
    }

    public function change(Request $request, string $action)
    {
        $s = $this->store();
        $role = auth()->user()->role;
        if ($action === 'connection') {
            $this->configureChannel($request, $s, $role);
        } elseif ($action === 'retry') {
            abort_unless($role === 'admin', 403);
            $id = $request->integer('id');
            DB::transaction(function () use ($s, $id) {
                $row = $s->rows('outbox')->where('kind', 'social')->find($id) ?? abort(404);
                $s->check($row->status === 'failed', __('shop.errors.retry_only_failed'));
                $s->rows('outbox')->where('id', $id)->update(['status' => 'pending']);
                SendReply::dispatch($s->shop, $id)->afterCommit();
            });
        } elseif ($action === 'shop') {
            abort_unless($role === 'admin', 403);
            $name = $request->validate(['name' => 'required|string|max:100']);
            DB::table('shops')->where('id', $s->shop)->update($name);
        } elseif ($action === 'attach') {
            abort_unless(in_array($role, ['sales', 'admin']), 403);
            $input = $request->validate(['event' => 'required|integer', 'id' => 'required|integer', 'amount' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid']);
            $event = $s->rows('inbox_events')->find($input['event']) ?? abort(404);
            abort_unless($event->conversation_id && str_starts_with($event->attachment ?? '', 'file-'), 404);
            $s->rows('orders')->where('conversation_id', $event->conversation_id)->find($input['id']) ?? abort(404);
            $s->apply('payment', $input + ['receipt_hash' => $event->attachment]);
        } elseif ($action === 'comment-rule') {
            abort_unless($role === 'admin', 403);
            $fields = $request->validate(['name' => 'required|string|max:60', 'keyword' => 'required|string|max:100', 'match_type' => 'required|in:exact,contains', 'media_id' => 'nullable|digits_between:1,32', 'reply_text' => 'required|string|max:900']);
            $s->add('ig_rules', $fields + ['kind' => 'keyword']);
        } elseif ($action === 'toggle-rule') {
            abort_unless($role === 'admin', 403);
            $fields = $request->validate(['id' => 'required|integer', 'active' => 'required|boolean']);
            $s->rows('ig_rules')->where('kind', 'keyword')->where('id', $fields['id'])->update(['active' => $fields['active']]);
        } elseif ($action === 'automation') {
            abort_if($role === 'finance', 403);
            $data = $request->validate(['id' => 'required|integer', 'paused' => 'required|boolean']);
            $s->rows('conversations')->where('id', $data['id'])->update(['automation_paused' => $data['paused']]);
        } elseif ($action === 'reply') {
            abort_if($role === 'finance', 403);
            $data = $request->validate(['id' => 'required|integer', 'body' => 'required|string|max:900', 'key' => 'required|uuid']);
            $chat = $s->rows('conversations')->find($data['id']) ?? abort(404);
            $s->check($chat->external_id && ! empty(ChannelConnection::read($s, $chat->channel_kind)['token']), __('shop.errors.channel_not_configured'));
            DB::transaction(function () use ($s, $chat, $data) {
                if ($s->rows('outbox')->where('dedupe_key', $data['key'])->exists()) {
                    return;
                }
                $current = $s->rows('conversations')->find($chat->id) ?? abort(404);
                $owner = $current->owner_user_id;
                $s->check(! $owner || $owner === auth()->id() || ! $s->rows('users')->where('id', $owner)->exists(), __('shop.errors.conversation_owned'));
                $s->rows('conversations')->where('id', $chat->id)->update(['automation_paused' => 1, 'owner_user_id' => auth()->id(), 'unread' => 0]);
                SendReply::enqueue($s, $chat->id, $data['body'], $data['key'], false);
            });
        } elseif ($action === 'team') {
            abort_unless($role === 'admin', 403);
            $fields = $request->validate(['email' => 'required|email|unique:users', 'name' => 'required|string|max:80', 'password' => 'required|string|min:12', 'role' => 'required|in:sales,finance,admin']);
            $user = new User;
            $user->forceFill($fields + ['shop_id' => $s->shop])->save();
        } else {
            $finance = in_array($action, ['review', 'refund']);
            abort_unless($role === 'admin' || ($role === 'finance' && $finance) || ($role === 'sales' && ! $finance), 403);
            $fields = $request->except('_token');
            if ($action === 'payment' && ! $request->hasFile('proof')) {
                $request->validate(['receipt_hash' => 'required|string|max:150|not_regex:/^file-/']);
            }
            if ($action === 'order') {
                $request->validate(['external_id' => 'required|uuid']);
            }
            if ($action === 'refund') {
                $request->validate(['receipt_hash' => 'required|string|max:150|not_regex:/^file-/']);
            }
            if ($action === 'payment' && $request->hasFile('proof')) {
                $s->rows('orders')->find($request->integer('id')) ?? abort(404);
                $request->validate(['proof' => 'file|mimes:png,jpg,jpeg,pdf|max:4096']);
                $proof = $request->file('proof');
                $fields['receipt_hash'] = 'file-'.hash_file('sha256', $proof->getRealPath());
                abort_unless($proof->storeAs('proofs/'.$s->shop, $fields['receipt_hash'], 'local'), 500);
            }
            $selected = $s->apply($action, $fields);
            if ($action === 'order') {
                return redirect()->route('store', ['q' => $selected])->with('success', __('shop.messages.order_registered'));
            }
            if (in_array($action, ['stage', 'payment', 'refund', 'revise', 'confirm', 'renew', 'return'])) {
                session()->flash('selected', $selected);
            }
        }

        return back()->with('success', __('shop.messages.saved'));
    }

    public function dashboard()
    {
        return ['orders' => Order::ledger($this->store()->shop)->latest('id')->get()];
    }

    public function photo(int $id)
    {
        $s = $this->store();
        $event = $s->rows('inbox_events')->find($id) ?? abort(404);
        abort_unless(preg_match('/^file-[a-f0-9]{64}$/D', $event->attachment ?? ''), 404);

        return Storage::disk('local')->response('proofs/'.$s->shop.'/'.$event->attachment, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function receipt(int $id)
    {
        $s = $this->store();
        $payment = $s->rows('payments')->find($id) ?? abort(404);
        abort_unless(preg_match('/^file-[a-f0-9]{64}$/D', $payment->receipt_hash ?? ''), 404);

        return Storage::disk('local')->download('proofs/'.$s->shop.'/'.$payment->receipt_hash, 'receipt.'.match (Storage::disk('local')->mimeType('proofs/'.$s->shop.'/'.$payment->receipt_hash)) {
            'application/pdf' => 'pdf','image/png' => 'png',default => 'jpg'
        });
    }

    public function label(int $id)
    {
        $store = $this->store();
        $order = Order::ledger($store->shop)->findOrFail($id);
        abort_if(in_array($order->stage, ['cancelled', 'returned']), 410);
        $version = $store->rows('order_versions')->where('order_id', $id)->where('version', $order->current_version)->where('status', 'confirmed')->first() ?? abort(409);
        $snapshot = json_decode($version->snapshot, true);
        abort_unless(($snapshot['title'] ?? null) === $order->title && (int) ($snapshot['amount'] ?? -1) === $order->amount, 409);
        $customer = $store->rows('customers')->find($order->customer_id);
        $lines = $store->rows('order_lines')->where('order_id', $id)->get();
        $quantity = $store->rows('reservations')->where('order_id', $id)->whereNotNull('product_id')->sum('qty');

        return response()->view('store.label', compact('order', 'customer', 'quantity', 'lines'))->header('Cache-Control', 'no-store');
    }

    public function export()
    {
        $shop = $this->store()->shop;

        return response()->streamDownload(function () use ($shop) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, __('shop.export.headers'), ',', '"', '');
            foreach (Order::ledger($shop)->cursor() as $o) {
                $row = [$o->id, $o->title, $o->channel_kind, $o->amount, $o->shipping_fee, $o->balance, $o->stage, in_array($o->stage, ['cancelled', 'returned']) ? 0 : $o->amount];
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^\s*[=+@-]/u', $v) ? "'".$v : $v, $row), ',', '"', '');
            }
        }, 'orders.csv');
    }

    public function dailyCsv()
    {
        $rows = (new DailyReport($this->store()->shop))->exportRows();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^\s*[=+@-]/u', $v) ? "'".$v : $v, $row), ',', '"', '');
            }
        }, 'daily-report-'.today()->toDateString().'.csv');
    }

    public function dailyExcel()
    {
        $rows = (new DailyReport($this->store()->shop))->exportRows();

        return response(DailyReport::xlsx($rows), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="daily-report-'.today()->toDateString().'.xlsx"',
        ]);
    }

    private function configureChannel(Request $request, Store $s, string $role): void
    {
        abort_unless($role === 'admin', 403);
        $channel = $request->input('channel');
        abort_unless(in_array($channel, ChannelConnection::CHANNELS, true), 404);
        $meta = in_array($channel, ['instagram', 'whatsapp'], true);
        $settings = [];
        if (! $request->boolean('disconnect')) {
            $settings = validator($request->only('token', 'secret', 'verify', 'endpoint', 'account'), [
                'token' => ['required', 'string', 'max:2048', 'regex:/^[A-Za-z0-9_:.=-]+$/D'],
                'secret' => ['required', 'string', 'min:16', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/D'],
                'verify' => $meta ? 'required|string|min:12|max:255' : 'prohibited',
                'account' => $meta ? 'required|string|digits_between:1,32' : 'prohibited',
                'endpoint' => $meta ? ['required', 'string', 'regex:~^https://graph\.(?:instagram|facebook)\.com/v[0-9]+\.[0-9]+/[0-9]+/messages$~D'] : ['prohibited'],
            ])->validate();
            if ($meta) {
                $s->check(str_ends_with($settings['endpoint'], '/'.$settings['account'].'/messages'), __('shop.errors.account_mismatch'));
            }
        }
        ChannelConnection::save($s, $channel, $settings);
    }
}
