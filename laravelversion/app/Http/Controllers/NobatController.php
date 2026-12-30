<?php

namespace App\Http\Controllers;

use App\NobatYar;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class NobatController extends Controller
{
    private function module(Request $request, bool $adminOnly = false, bool $financeOk = false): NobatYar
    {
        abort_unless($request->user()?->shop_id, 403);
        $roles = $adminOnly ? ['admin'] : ($financeOk ? ['admin', 'finance'] : ['admin', 'sales']);
        abort_unless(in_array($request->user()->role, $roles, true), 403);

        return new NobatYar(new Store($request->user()->shop_id));
    }

    // ---- Panel ----

    public function toggle(Request $request)
    {
        $this->module($request, adminOnly: true)->setEnabled($request->boolean('enabled'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function policy(Request $request)
    {
        $fields = $request->validate([
            'cancel_hours' => 'required|integer|min:0|max:720',
            'late_forfeit_percent' => 'required|integer|min:0|max:100',
            'deposit_deadline_minutes' => 'required|integer|min:5|max:10080',
            'reminder_hours' => 'required|integer|min:1|max:720',
            'reminder_channel' => 'required|in:messenger,sms,both,off',
        ]);
        $this->module($request, adminOnly: true)->savePolicy(
            $fields['cancel_hours'], $fields['late_forfeit_percent'],
            $fields['deposit_deadline_minutes'], $fields['reminder_hours'],
            $fields['reminder_channel'],
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function payment(Request $request)
    {
        $fields = $request->validate([
            'gateway_url' => 'nullable|url:https|max:500',
            'gateway_verify_url' => 'nullable|url:https|max:500',
            'gateway_key' => 'nullable|string|max:500',
            'card_number' => 'nullable|string|max:32',
            'card_holder' => 'nullable|string|max:120',
            'sms_url' => 'nullable|url:https|max:500',
            'sms_key' => 'nullable|string|max:500',
            'sms_sender' => 'nullable|string|max:32',
        ]);
        $this->module($request, adminOnly: true)->savePaymentSettings($fields);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeService(Request $request)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:150',
            'duration_min' => 'required|integer|min:5|max:1440',
            'price' => 'required|integer|min:0|max:999999999999',
            'deposit_amount' => 'required|integer|min:0|max:999999999999',
        ]);
        $this->module($request)->createService(
            $fields['name'], $fields['duration_min'], $fields['price'], $fields['deposit_amount']
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleService(Request $request, int $id)
    {
        $this->module($request)->setServiceActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeProvider(Request $request)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:120',
            'mobile' => 'nullable|regex:/^09[0-9]{9}$/',
        ]);
        $this->module($request)->createProvider($fields['name'], $fields['mobile'] ?? null);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleProvider(Request $request, int $id)
    {
        $this->module($request)->setProviderActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function providerServices(Request $request, int $id)
    {
        $fields = $request->validate(['service_ids' => 'nullable|array', 'service_ids.*' => 'integer']);
        $this->module($request)->setProviderServices($id, $fields['service_ids'] ?? []);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeShift(Request $request)
    {
        $fields = $request->validate([
            'provider_id' => 'required|integer',
            'weekday' => 'required|integer|min:0|max:6',
            'starts_at' => 'required|date_format:H:i',
            'ends_at' => 'required|date_format:H:i',
        ]);
        $this->module($request)->addShift(
            $fields['provider_id'], $fields['weekday'], $fields['starts_at'], $fields['ends_at']
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function deleteShift(Request $request, int $id)
    {
        $this->module($request)->deleteShift($id);

        return back()->with('success', __('shop.messages.saved'));
    }

    /** Manual booking from the panel; automation always has a manual path. */
    public function storeBooking(Request $request)
    {
        $fields = $request->validate([
            'service_id' => 'required|integer',
            'provider_id' => 'required|integer',
            'starts_at' => 'required|date_format:Y-m-d\TH:i',
            'customer_name' => 'required|string|max:120',
            'mobile' => 'required|regex:/^09[0-9]{9}$/',
            'key' => 'required|uuid',
        ]);
        $this->module($request)->book($fields + [
            'channel' => 'phone', 'external_key' => 'panel:'.$fields['key'],
        ]);

        return back()->with('success', __('shop.nobat.booked_panel'));
    }

    public function bookingAction(Request $request, int $id)
    {
        $fields = $request->validate([
            'action' => 'required|in:cancel,no_show,completed,approve,reject,reschedule',
            'starts_at' => 'required_if:action,reschedule|nullable|date_format:Y-m-d\TH:i',
            'reason' => 'nullable|string|max:400',
        ]);
        $finance = in_array($fields['action'], ['approve', 'reject'], true);
        $module = $this->module($request, financeOk: $finance);
        match ($fields['action']) {
            'cancel' => $module->cancel($id, 'shop', $fields['reason'] ?? null),
            'no_show', 'completed' => $module->markOutcome($id, $fields['action']),
            'approve' => $module->reviewDeposit($id, true),
            'reject' => $module->reviewDeposit($id, false),
            'reschedule' => $module->reschedule($id, Carbon::parse($fields['starts_at'])),
        };

        return back()->with('success', __('shop.messages.saved'));
    }

    public function receiptFile(Request $request, int $id)
    {
        $module = $this->module($request, financeOk: true);
        $booking = $module->booking($id);
        abort_unless(preg_match('/^file-[a-f0-9]{64}$/D', $booking->receipt_hash ?? ''), 404);

        return Storage::disk('local')->download(
            'proofs/'.$module->store->shop.'/'.$booking->receipt_hash,
            'booking-receipt-'.$id.'.'.match (Storage::disk('local')->mimeType('proofs/'.$module->store->shop.'/'.$booking->receipt_hash)) {
                'application/pdf' => 'pdf', 'image/png' => 'png', default => 'jpg'
            }
        );
    }

    // ---- Public booking page (signed business link, no invite gate) ----

    private function publicModule(int $shop): NobatYar
    {
        $module = new NobatYar(new Store($shop));
        abort_unless($module->enabled(), 404);

        return $module;
    }

    public function form(Request $request, int $shop)
    {
        return $this->renderForm($shop, $this->publicModule($shop));
    }

    public function slots(Request $request, int $shop)
    {
        $module = $this->publicModule($shop);
        $fields = $request->validate([
            'service_id' => 'required|integer',
            'provider_id' => 'nullable|integer',
            'day' => 'nullable|date_format:Y-m-d',
        ]);

        return $this->renderForm($shop, $module, $fields);
    }

    private function renderForm(int $shop, NobatYar $module, array $choice = [])
    {
        $services = $module->services();
        $serviceId = (int) ($choice['service_id'] ?? $services->first()?->id ?? 0);
        $providers = $serviceId ? $module->providersFor($serviceId) : collect();
        $providerId = (int) ($choice['provider_id'] ?? $providers->first()?->id ?? 0);
        $days = $serviceId && $providerId
            ? $module->availableDays($serviceId, $providerId) : collect();
        $day = isset($choice['day']) ? Carbon::parse($choice['day']) : $days->first();
        $slots = $day && $serviceId && $providerId
            ? $module->slots($serviceId, $providerId, $day) : collect();

        return view('booking', [
            'shop' => $shop, 'module' => $module, 'booking' => null,
            'services' => $services, 'providers' => $providers, 'days' => $days,
            'serviceId' => $serviceId, 'providerId' => $providerId,
            'day' => $day, 'slots' => $slots,
            'slotsUrl' => URL::temporarySignedRoute('booking.slots', now()->addDays(7), ['shop' => $shop]),
            'bookUrl' => URL::temporarySignedRoute('booking.store', now()->addDays(7), ['shop' => $shop]),
        ]);
    }

    public function store(Request $request, int $shop)
    {
        $module = $this->publicModule($shop);
        $fields = $request->validate([
            'service_id' => 'required|integer',
            'provider_id' => 'required|integer',
            'starts_at' => 'required|date_format:Y-m-d H:i',
            'customer_name' => 'required|string|max:120',
            'mobile' => 'required|regex:/^09[0-9]{9}$/',
            'key' => 'required|uuid',
        ]);
        $booking = $module->book($fields + [
            'channel' => 'website', 'external_key' => 'web:'.$fields['key'],
        ]);

        return redirect(URL::temporarySignedRoute('booking.status', now()->addDays(7), [
            'shop' => $shop, 'booking' => $booking->id,
        ]));
    }

    public function status(Request $request, int $shop, int $booking)
    {
        $module = $this->publicModule($shop);
        $module->expireUnpaid();
        $row = $module->booking($booking);

        return view('booking', [
            'shop' => $shop, 'module' => $module, 'booking' => $row,
            'payUrl' => URL::temporarySignedRoute('booking.pay', now()->addDays(2), ['shop' => $shop, 'booking' => $booking]),
            'receiptUrl' => URL::temporarySignedRoute('booking.receipt', now()->addDays(2), ['shop' => $shop, 'booking' => $booking]),
            'cancelUrl' => URL::temporarySignedRoute('booking.cancel', now()->addDays(7), ['shop' => $shop, 'booking' => $booking]),
        ]);
    }

    public function pay(Request $request, int $shop, int $booking)
    {
        $url = $this->publicModule($shop)->gatewayLink($booking);

        return redirect()->away($url);
    }

    /**
     * Gateway callback. Not signed on purpose: the gateway appends its own
     * parameters, and the booking only confirms after server-side verify.
     */
    public function callback(Request $request, int $shop, int $booking)
    {
        $module = $this->publicModule($shop);
        $ref = (string) ($request->input('ref') ?? $request->input('authority') ?? '');
        $module->verifyGateway($booking, $ref);

        return redirect(URL::temporarySignedRoute('booking.status', now()->addDays(7), [
            'shop' => $shop, 'booking' => $booking,
        ]));
    }

    public function receipt(Request $request, int $shop, int $booking)
    {
        $module = $this->publicModule($shop);
        $request->validate(['proof' => 'required|file|mimes:png,jpg,jpeg,pdf|max:4096']);
        $proof = $request->file('proof');
        $hash = 'file-'.hash_file('sha256', $proof->getRealPath());
        abort_unless($proof->storeAs('proofs/'.$shop, $hash, 'local'), 500);
        $module->submitReceipt($booking, $hash);

        return redirect(URL::temporarySignedRoute('booking.status', now()->addDays(7), [
            'shop' => $shop, 'booking' => $booking,
        ]))->with('success', __('shop.nobat.receipt_sent'));
    }

    public function cancel(Request $request, int $shop, int $booking)
    {
        $this->publicModule($shop)->cancel($booking, 'customer');

        return redirect(URL::temporarySignedRoute('booking.status', now()->addDays(7), [
            'shop' => $shop, 'booking' => $booking,
        ]))->with('success', __('shop.nobat.cancelled_done'));
    }
}
