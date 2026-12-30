<?php

namespace App;

use App\Jobs\SendReply;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Nobat Yar (نوبت‌یار): service booking with a deposit, beside the order
 * core. Services, providers and weekly shifts define the bookable slots;
 * a booking holds its slot while the deposit is pending and is released
 * automatically when the deposit deadline passes. Deposit is paid through
 * a panel-configured gateway link or card-to-card with a receipt reviewed
 * in the panel, exactly like an order payment. The module toggle defaults
 * off for existing shops, so order and webhook behaviour is unchanged
 * until a shop turns it on.
 */
class NobatYar
{
    public const MODULE_KEY = 'module.nobatyar';

    public const LIVE_STATUSES = ['pending_deposit', 'confirmed'];

    public function __construct(public readonly Store $store) {}

    public function enabled(): bool
    {
        return $this->setting(self::MODULE_KEY) === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->putSetting(self::MODULE_KEY, $enabled ? '1' : '0');
    }

    private function setting(string $key): ?string
    {
        return $this->store->rows('settings')->where('key', $key)->value('value');
    }

    private function putSetting(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(
            ['shop_id' => $this->store->shop, 'key' => $key],
            ['value' => $value]
        );
    }

    // ---- Policy: cancellation, deposit deadline, reminders ----

    /** Free cancellation until this many hours before the appointment. */
    public function cancelHours(): int
    {
        return max(0, (int) ($this->setting('nobatyar.cancel_hours') ?? 24));
    }

    /** Percent of a paid deposit kept on a late cancellation. */
    public function lateForfeitPercent(): int
    {
        return min(100, max(0, (int) ($this->setting('nobatyar.late_forfeit_percent') ?? 50)));
    }

    /** Minutes a slot is held while its deposit is unpaid. */
    public function depositDeadlineMinutes(): int
    {
        return max(5, (int) ($this->setting('nobatyar.deposit_deadline_minutes') ?? 120));
    }

    public function reminderHours(): int
    {
        return max(1, (int) ($this->setting('nobatyar.reminder_hours') ?? 24));
    }

    /** messenger | sms | both | off */
    public function reminderChannel(): string
    {
        $channel = $this->setting('nobatyar.reminder_channel') ?? 'messenger';

        return in_array($channel, ['messenger', 'sms', 'both', 'off'], true) ? $channel : 'messenger';
    }

    public function savePolicy(int $cancelHours, int $lateForfeitPercent, int $depositDeadlineMinutes, int $reminderHours, string $reminderChannel): void
    {
        $this->putSetting('nobatyar.cancel_hours', (string) $cancelHours);
        $this->putSetting('nobatyar.late_forfeit_percent', (string) $lateForfeitPercent);
        $this->putSetting('nobatyar.deposit_deadline_minutes', (string) $depositDeadlineMinutes);
        $this->putSetting('nobatyar.reminder_hours', (string) $reminderHours);
        $this->putSetting('nobatyar.reminder_channel', $reminderChannel);
    }

    // ---- Payment / SMS settings (encrypted in the panel, env fallback) ----

    /**
     * Gateway, card-to-card and SMS settings. Saved from the panel as one
     * encrypted settings row; the env names in .env.example are only a
     * fallback for a self-hosted single shop. Secrets never leave here.
     */
    public function paymentSettings(): array
    {
        $cipher = $this->setting('nobatyar.payment');
        if ($cipher !== null) {
            try {
                return json_decode(Crypt::decryptString($cipher), true) ?: [];
            } catch (DecryptException) {
                return [];
            }
        }

        return array_filter([
            'gateway_url' => config('services.nobatyar.gateway_url'),
            'gateway_verify_url' => config('services.nobatyar.gateway_verify_url'),
            'gateway_key' => config('services.nobatyar.gateway_key'),
            'card_number' => config('services.nobatyar.card_number'),
            'card_holder' => config('services.nobatyar.card_holder'),
            'sms_url' => config('services.nobatyar.sms_url'),
            'sms_key' => config('services.nobatyar.sms_key'),
            'sms_sender' => config('services.nobatyar.sms_sender'),
        ]);
    }

    /** Blank secret fields keep the previously saved value. */
    public function savePaymentSettings(array $values): void
    {
        $current = $this->paymentSettings();
        foreach (['gateway_url', 'gateway_verify_url', 'gateway_key', 'card_number', 'card_holder', 'sms_url', 'sms_key', 'sms_sender'] as $key) {
            $value = trim((string) ($values[$key] ?? ''));
            if ($value !== '') {
                $current[$key] = $value;
            }
        }
        $this->putSetting('nobatyar.payment', Crypt::encryptString(json_encode($current, JSON_THROW_ON_ERROR)));
    }

    public function gatewayConfigured(): bool
    {
        $settings = $this->paymentSettings();

        return ! empty($settings['gateway_url']) && ! empty($settings['gateway_key']);
    }

    public function cardConfigured(): bool
    {
        return ! empty($this->paymentSettings()['card_number']);
    }

    public function smsConfigured(): bool
    {
        $settings = $this->paymentSettings();

        return ! empty($settings['sms_url']) && ! empty($settings['sms_key']);
    }

    // ---- Catalog: services, providers, shifts ----

    public function createService(string $name, int $durationMin, int $price, int $depositAmount): int
    {
        $this->store->check($depositAmount <= $price || $price === 0, __('shop.nobat.errors.deposit_above_price'));

        return $this->store->add('booking_services', [
            'name' => $name, 'duration_min' => $durationMin, 'price' => $price,
            'deposit_amount' => $depositAmount, 'active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setServiceActive(int $serviceId, bool $active): void
    {
        $this->store->rows('booking_services')->find($serviceId) ?? abort(404);
        $this->store->rows('booking_services')->where('id', $serviceId)
            ->update(['active' => $active, 'updated_at' => now()]);
    }

    public function createProvider(string $name, ?string $mobile = null, ?int $conversationId = null): int
    {
        return $this->store->add('booking_providers', [
            'name' => $name, 'mobile' => $mobile, 'conversation_id' => $conversationId,
            'active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setProviderActive(int $providerId, bool $active): void
    {
        $this->store->rows('booking_providers')->find($providerId) ?? abort(404);
        $this->store->rows('booking_providers')->where('id', $providerId)
            ->update(['active' => $active, 'updated_at' => now()]);
    }

    /** Empty list = the provider offers every service. */
    public function setProviderServices(int $providerId, array $serviceIds): void
    {
        $this->store->rows('booking_providers')->find($providerId) ?? abort(404);
        DB::transaction(function () use ($providerId, $serviceIds) {
            $this->store->rows('booking_provider_services')->where('provider_id', $providerId)->delete();
            foreach (array_unique(array_map('intval', $serviceIds)) as $serviceId) {
                $this->store->rows('booking_services')->find($serviceId) ?? abort(404);
                $this->store->add('booking_provider_services', [
                    'provider_id' => $providerId, 'service_id' => $serviceId,
                ]);
            }
        });
    }

    public function addShift(int $providerId, int $weekday, string $startsAt, string $endsAt): int
    {
        $this->store->rows('booking_providers')->find($providerId) ?? abort(404);
        $this->store->check($endsAt > $startsAt, __('shop.nobat.errors.shift_range'));

        return $this->store->add('booking_shifts', [
            'provider_id' => $providerId, 'weekday' => $weekday,
            'starts_at' => $startsAt, 'ends_at' => $endsAt, 'active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function deleteShift(int $shiftId): void
    {
        $this->store->rows('booking_shifts')->find($shiftId) ?? abort(404);
        $this->store->rows('booking_shifts')->where('id', $shiftId)->delete();
    }

    public function services(): Collection
    {
        return $this->store->rows('booking_services')->where('active', 1)->orderBy('name')->get();
    }

    public function providersFor(int $serviceId): Collection
    {
        $linked = $this->store->rows('booking_provider_services')
            ->where('service_id', $serviceId)->pluck('provider_id');
        $restricted = $this->store->rows('booking_provider_services')
            ->distinct()->pluck('provider_id');

        return $this->store->rows('booking_providers')->where('active', 1)
            ->where(fn ($query) => $query->whereIn('id', $linked)->orWhereNotIn('id', $restricted))
            ->orderBy('name')->get();
    }

    private function providerServes(int $providerId, int $serviceId): bool
    {
        $links = $this->store->rows('booking_provider_services')->where('provider_id', $providerId);

        return ! $links->exists() || (clone $links)->where('service_id', $serviceId)->exists();
    }

    // ---- Availability ----

    /**
     * Free start times for one service/provider/day: the provider's shifts
     * that weekday, stepped by the service duration, minus past times and
     * live bookings (a pending-deposit booking holds its slot until its
     * deadline, then it is expired here before the check).
     *
     * @return Collection<int, Carbon>
     */
    public function slots(int $serviceId, int $providerId, Carbon $day): Collection
    {
        $service = $this->store->rows('booking_services')->where('active', 1)->find($serviceId);
        $provider = $this->store->rows('booking_providers')->where('active', 1)->find($providerId);
        if (! $service || ! $provider || ! $this->providerServes($providerId, $serviceId)) {
            return collect();
        }
        $this->expireUnpaid();
        $busy = $this->store->rows('bookings')->where('provider_id', $providerId)
            ->whereIn('status', self::LIVE_STATUSES)
            ->whereDate('starts_at', $day->toDateString())
            ->get(['starts_at', 'ends_at']);
        $slots = collect();
        $shifts = $this->store->rows('booking_shifts')->where('provider_id', $providerId)
            ->where('weekday', $day->dayOfWeek)->where('active', 1)->orderBy('starts_at')->get();
        foreach ($shifts as $shift) {
            $cursor = $day->copy()->setTimeFromTimeString($shift->starts_at);
            $shiftEnd = $day->copy()->setTimeFromTimeString($shift->ends_at);
            while ($cursor->copy()->addMinutes($service->duration_min)->lte($shiftEnd)) {
                $end = $cursor->copy()->addMinutes($service->duration_min);
                $taken = $busy->contains(fn ($booking) => $cursor->lt(Carbon::parse($booking->ends_at))
                    && $end->gt(Carbon::parse($booking->starts_at)));
                if ($cursor->gt(now()) && ! $taken) {
                    $slots->push($cursor->copy());
                }
                $cursor->addMinutes($service->duration_min);
            }
        }

        return $slots;
    }

    /** Days in the next $days that have at least one free slot. */
    public function availableDays(int $serviceId, int $providerId, int $days = 14): Collection
    {
        return collect(range(0, $days - 1))
            ->map(fn ($offset) => today()->addDays($offset))
            ->filter(fn (Carbon $day) => $this->slots($serviceId, $providerId, $day)->isNotEmpty())
            ->values();
    }

    // ---- Booking ----

    /**
     * Create a booking inside a transaction with the provider row locked;
     * the partial unique index on live (provider, starts_at) is the hard
     * guard when two requests race for the same slot.
     */
    public function book(array $input): object
    {
        return DB::transaction(function () use ($input) {
            if (! empty($input['external_key'])) {
                $prior = $this->store->rows('bookings')->where('external_key', $input['external_key'])->first();
                if ($prior) {
                    return $prior;
                }
            }
            $service = $this->store->rows('booking_services')->where('active', 1)
                ->find($input['service_id']) ?? abort(404);
            $provider = $this->store->rows('booking_providers')->where('active', 1)
                ->lockForUpdate()->find($input['provider_id']) ?? abort(404);
            $this->store->check($this->providerServes($provider->id, $service->id), __('shop.nobat.errors.provider_service'));
            $startsAt = Carbon::parse($input['starts_at']);
            $endsAt = $startsAt->copy()->addMinutes($service->duration_min);
            $this->store->check($startsAt->gt(now()), __('shop.nobat.errors.past_slot'));
            $this->checkWithinShift($provider->id, $startsAt, $endsAt);
            $this->expireUnpaid();
            $overlap = $this->store->rows('bookings')->where('provider_id', $provider->id)
                ->whereIn('status', self::LIVE_STATUSES)
                ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)
                ->lockForUpdate()->exists();
            $this->store->check(! $overlap, __('shop.nobat.errors.slot_taken'));

            $mobile = PersianText::normalize((string) $input['mobile']);
            $mobile = str_replace(' ', '', $mobile);
            $customer = $this->store->rows('customers')->where('mobile', $mobile)->first();
            $customerId = $customer?->id ?? $this->store->add('customers', [
                'name' => $input['customer_name'], 'mobile' => $mobile,
            ]);
            $deposit = (int) $service->deposit_amount;
            $id = $this->store->add('bookings', [
                'service_id' => $service->id, 'provider_id' => $provider->id,
                'customer_id' => $customerId,
                'conversation_id' => $input['conversation_id'] ?? null,
                'customer_name' => $input['customer_name'], 'mobile' => $mobile,
                'channel' => $input['channel'] ?? 'website',
                'starts_at' => $startsAt, 'ends_at' => $endsAt,
                'status' => $deposit > 0 ? 'pending_deposit' : 'confirmed',
                'deposit_amount' => $deposit,
                'deposit_status' => $deposit > 0 ? 'pending' : 'none',
                'deposit_due_at' => $deposit > 0 ? now()->addMinutes($this->depositDeadlineMinutes()) : null,
                'external_key' => $input['external_key'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->store->add('events', [
                'entity' => 'booking', 'entity_id' => $id, 'type' => 'booked',
                'payload' => json_encode(['channel' => $input['channel'] ?? 'website']),
            ]);
            $booking = $this->booking($id);
            $this->notifyProvider($booking, 'new');

            return $booking;
        }, 3);
    }

    public function booking(int $bookingId): object
    {
        return $this->store->rows('bookings')->find($bookingId) ?? abort(404);
    }

    private function checkWithinShift(int $providerId, Carbon $startsAt, Carbon $endsAt): void
    {
        $within = $this->store->rows('booking_shifts')->where('provider_id', $providerId)
            ->where('weekday', $startsAt->dayOfWeek)->where('active', 1)->get()
            ->contains(function ($shift) use ($startsAt, $endsAt) {
                $shiftStart = $startsAt->copy()->setTimeFromTimeString($shift->starts_at);
                $shiftEnd = $startsAt->copy()->setTimeFromTimeString($shift->ends_at);

                return $startsAt->gte($shiftStart) && $endsAt->lte($shiftEnd);
            });
        $this->store->check($within, __('shop.nobat.errors.outside_shift'));
    }

    /**
     * Cancel with the shop policy: free (full deposit refund) until
     * cancel_hours before the appointment; later, late_forfeit_percent of
     * a paid deposit is kept. Customer and provider are both notified.
     */
    public function cancel(int $bookingId, string $by = 'customer', ?string $reason = null): object
    {
        return DB::transaction(function () use ($bookingId, $by, $reason) {
            $booking = $this->store->rows('bookings')->lockForUpdate()->find($bookingId) ?? abort(404);
            $this->store->check(in_array($booking->status, self::LIVE_STATUSES, true), __('shop.nobat.errors.not_cancellable'));
            $late = now()->gt(Carbon::parse($booking->starts_at)->subHours($this->cancelHours()));
            $refund = 0;
            $depositStatus = $booking->deposit_status;
            if ($booking->deposit_status === 'paid') {
                $kept = $late ? intdiv($booking->deposit_amount * $this->lateForfeitPercent(), 100) : 0;
                $refund = $booking->deposit_amount - $kept;
                $depositStatus = $kept > 0 ? 'forfeited' : 'refunded';
            } elseif (in_array($booking->deposit_status, ['pending', 'review'], true)) {
                $depositStatus = 'none';
            }
            $this->store->rows('bookings')->where('id', $bookingId)->update([
                'status' => 'cancelled', 'deposit_status' => $depositStatus,
                'refund_amount' => $refund, 'cancel_reason' => $reason,
                'cancelled_at' => now(), 'updated_at' => now(),
            ]);
            $this->store->add('events', [
                'entity' => 'booking', 'entity_id' => $bookingId, 'type' => 'cancelled',
                'payload' => json_encode(['by' => $by, 'late' => $late, 'refund' => $refund]),
            ]);
            $booking = $this->booking($bookingId);
            $this->notifyCustomer($booking, 'cancelled');
            $this->notifyProvider($booking, 'cancelled');

            return $booking;
        }, 3);
    }

    public function reschedule(int $bookingId, Carbon $startsAt): object
    {
        return DB::transaction(function () use ($bookingId, $startsAt) {
            $booking = $this->store->rows('bookings')->lockForUpdate()->find($bookingId) ?? abort(404);
            $this->store->check(in_array($booking->status, self::LIVE_STATUSES, true), __('shop.nobat.errors.not_cancellable'));
            $service = $this->store->rows('booking_services')->find($booking->service_id) ?? abort(404);
            $endsAt = $startsAt->copy()->addMinutes($service->duration_min);
            $this->store->check($startsAt->gt(now()), __('shop.nobat.errors.past_slot'));
            $this->checkWithinShift($booking->provider_id, $startsAt, $endsAt);
            $overlap = $this->store->rows('bookings')->where('provider_id', $booking->provider_id)
                ->where('id', '!=', $bookingId)->whereIn('status', self::LIVE_STATUSES)
                ->where('starts_at', '<', $endsAt)->where('ends_at', '>', $startsAt)->exists();
            $this->store->check(! $overlap, __('shop.nobat.errors.slot_taken'));
            $this->store->rows('bookings')->where('id', $bookingId)->update([
                'starts_at' => $startsAt, 'ends_at' => $endsAt, 'updated_at' => now(),
            ]);
            $booking = $this->booking($bookingId);
            $this->notifyCustomer($booking, 'changed');
            $this->notifyProvider($booking, 'changed');

            return $booking;
        }, 3);
    }

    public function markOutcome(int $bookingId, string $outcome): object
    {
        $this->store->check(in_array($outcome, ['completed', 'no_show'], true), __('shop.nobat.errors.not_cancellable'));
        $booking = $this->booking($bookingId);
        $this->store->check($booking->status === 'confirmed', __('shop.nobat.errors.outcome_confirmed_only'));
        $this->store->rows('bookings')->where('id', $bookingId)
            ->update(['status' => $outcome, 'updated_at' => now()]);

        return $this->booking($bookingId);
    }

    // ---- Deposit: gateway link, card-to-card receipt, expiry ----

    /**
     * Ask the panel-configured gateway for a payment link. The gateway is
     * any HTTPS endpoint accepting {key, amount, callback_url, order_id}
     * and answering {url, ref}; the exact provider stays the shop's choice.
     */
    public function gatewayLink(int $bookingId): string
    {
        $booking = $this->booking($bookingId);
        $this->store->check($booking->status === 'pending_deposit', __('shop.nobat.errors.deposit_not_pending'));
        $settings = $this->paymentSettings();
        $this->store->check($this->gatewayConfigured(), __('shop.nobat.errors.gateway_not_configured'));
        $callback = URL::temporarySignedRoute('booking.callback', now()->addDays(2), [
            'shop' => $this->store->shop, 'booking' => $bookingId,
        ]);
        try {
            $response = Http::timeout(10)->acceptJson()->post($settings['gateway_url'], [
                'key' => $settings['gateway_key'],
                'amount' => (int) $booking->deposit_amount,
                'callback_url' => $callback,
                'order_id' => 'nobat-'.$bookingId,
                'description' => __('shop.nobat.deposit_description', ['id' => $bookingId]),
                'mobile' => $booking->mobile,
            ]);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['store' => __('shop.nobat.errors.gateway_unreachable')]);
        }
        $url = $response->json('url') ?? $response->json('payment_url');
        $this->store->check($response->successful() && is_string($url) && str_starts_with($url, 'https://'),
            __('shop.nobat.errors.gateway_unreachable'));
        $this->store->rows('bookings')->where('id', $bookingId)->update([
            'payment_method' => 'gateway',
            'payment_ref' => (string) ($response->json('ref') ?? $response->json('authority') ?? ''),
            'updated_at' => now(),
        ]);

        return $url;
    }

    /**
     * Server-side verification after the gateway callback: the booking is
     * only confirmed when the gateway itself confirms the payment.
     */
    public function verifyGateway(int $bookingId, string $ref): bool
    {
        $booking = $this->booking($bookingId);
        if ($booking->status === 'confirmed' && $booking->deposit_status === 'paid') {
            return true;
        }
        $settings = $this->paymentSettings();
        if (! $this->gatewayConfigured() || $booking->status !== 'pending_deposit') {
            return false;
        }
        try {
            $response = Http::timeout(10)->acceptJson()->post(
                $settings['gateway_verify_url'] ?? $settings['gateway_url'],
                ['key' => $settings['gateway_key'], 'ref' => $ref, 'amount' => (int) $booking->deposit_amount]
            );
        } catch (\Throwable) {
            return false;
        }
        $paid = $response->successful()
            && ($response->json('ok') === true || $response->json('status') === 'paid');
        if ($paid) {
            $this->markDepositPaid($bookingId, 'gateway', $ref);
        }

        return $paid;
    }

    public function submitReceipt(int $bookingId, string $receiptHash): object
    {
        return DB::transaction(function () use ($bookingId, $receiptHash) {
            $booking = $this->store->rows('bookings')->lockForUpdate()->find($bookingId) ?? abort(404);
            $this->store->check($booking->status === 'pending_deposit', __('shop.nobat.errors.deposit_not_pending'));
            $this->store->check(! $this->store->rows('bookings')
                ->where('receipt_hash', $receiptHash)->where('deposit_status', '!=', 'rejected')->exists(),
                __('shop.errors.duplicate_receipt'));
            $this->store->rows('bookings')->where('id', $bookingId)->update([
                'payment_method' => 'card_to_card', 'receipt_hash' => $receiptHash,
                'deposit_status' => 'review', 'updated_at' => now(),
            ]);
            $booking = $this->booking($bookingId);
            $this->notifyProvider($booking, 'receipt');

            return $booking;
        }, 3);
    }

    public function reviewDeposit(int $bookingId, bool $approved): object
    {
        $booking = $this->booking($bookingId);
        $this->store->check($booking->deposit_status === 'review', __('shop.errors.receipt_reviewed'));
        if ($approved) {
            return $this->markDepositPaid($bookingId, 'card_to_card', $booking->receipt_hash);
        }
        // Rejected receipt: back to pending with a fresh deadline.
        $this->store->rows('bookings')->where('id', $bookingId)->update([
            'deposit_status' => 'pending', 'receipt_hash' => null,
            'deposit_due_at' => now()->addMinutes($this->depositDeadlineMinutes()),
            'updated_at' => now(),
        ]);
        $booking = $this->booking($bookingId);
        $this->notifyCustomer($booking, 'receipt_rejected');

        return $booking;
    }

    private function markDepositPaid(int $bookingId, string $method, ?string $ref): object
    {
        $this->store->rows('bookings')->where('id', $bookingId)->update([
            'status' => 'confirmed', 'deposit_status' => 'paid',
            'payment_method' => $method, 'payment_ref' => $ref,
            'deposit_due_at' => null, 'updated_at' => now(),
        ]);
        $booking = $this->booking($bookingId);
        $this->notifyCustomer($booking, 'confirmed');
        $this->notifyProvider($booking, 'confirmed');

        return $booking;
    }

    /**
     * Release slots whose deposit deadline passed unpaid. A receipt under
     * review keeps its slot until the panel decides.
     */
    public function expireUnpaid(): int
    {
        $stale = $this->store->rows('bookings')->where('status', 'pending_deposit')
            ->where('deposit_status', 'pending')
            ->whereNotNull('deposit_due_at')->where('deposit_due_at', '<=', now())
            ->pluck('id');
        foreach ($stale as $bookingId) {
            $this->store->rows('bookings')->where('id', $bookingId)->update([
                'status' => 'expired', 'deposit_status' => 'none', 'updated_at' => now(),
            ]);
            $this->notifyCustomer($this->booking($bookingId), 'expired');
        }

        return $stale->count();
    }

    public static function expireAllUnpaid(): int
    {
        $count = 0;
        foreach (DB::table('bookings')->where('status', 'pending_deposit')
            ->where('deposit_status', 'pending')->where('deposit_due_at', '<=', now())
            ->distinct()->pluck('shop_id') as $shopId) {
            $count += (new self(new Store((int) $shopId)))->expireUnpaid();
        }

        return $count;
    }

    // ---- Reminders and notifications ----

    /**
     * One reminder per booking per day, on the configured channel
     * (messenger and/or SMS), for appointments starting within the
     * reminder window. Returns how many reminders were sent.
     */
    public function sendReminders(): int
    {
        if (! $this->enabled() || $this->reminderChannel() === 'off') {
            return 0;
        }
        $sent = 0;
        $due = $this->store->rows('bookings')->where('status', 'confirmed')
            ->where('starts_at', '>', now())
            ->where('starts_at', '<=', now()->addHours($this->reminderHours()))
            ->get();
        foreach ($due as $booking) {
            if ($this->notifyCustomer($booking, 'reminder')) {
                $sent++;
            }
        }

        return $sent;
    }

    public static function sendAllReminders(): int
    {
        $sent = 0;
        foreach (DB::table('settings')->where('key', self::MODULE_KEY)->where('value', '1')
            ->pluck('shop_id') as $shopId) {
            $sent += (new self(new Store((int) $shopId)))->sendReminders();
        }

        return $sent;
    }

    /**
     * Notify the customer once per kind per day. Messenger goes through the
     * existing outbox; SMS goes to the panel-configured SMS endpoint.
     * Returns true when at least one channel actually sent.
     */
    public function notifyCustomer(object $booking, string $kind): bool
    {
        $channel = $kind === 'reminder' ? $this->reminderChannel() : 'both';
        if ($channel === 'off') {
            return false;
        }
        $body = $this->messageFor($booking, $kind);
        $sent = false;
        if (in_array($channel, ['messenger', 'both'], true) && $booking->conversation_id) {
            $chat = $this->store->rows('conversations')->find($booking->conversation_id);
            if ($chat && in_array($chat->channel_kind, ChannelConnection::CHANNELS, true)
                && ! empty(ChannelConnection::read($this->store, $chat->channel_kind)['token'])
                && $this->recordNotice($booking, $kind, 'messenger')) {
                SendReply::enqueue($this->store, $chat->id, $body,
                    'nobat:'.$booking->id.':'.$kind.':'.today()->toDateString());
                $sent = true;
            }
        }
        if (in_array($channel, ['sms', 'both'], true) && $this->smsConfigured()
            && ($kind === 'reminder' || ! $sent)) {
            if ($this->recordNotice($booking, $kind, 'sms') && $this->sendSms($booking->mobile, $body)) {
                $sent = true;
            }
        }

        return $sent;
    }

    public function notifyProvider(object $booking, string $kind): void
    {
        $provider = $this->store->rows('booking_providers')->find($booking->provider_id);
        $body = $this->messageFor($booking, $kind, provider: true);
        if ($provider?->conversation_id) {
            $chat = $this->store->rows('conversations')->find($provider->conversation_id);
            if ($chat && ! empty(ChannelConnection::read($this->store, $chat->channel_kind)['token'])
                && $this->recordNotice($booking, $kind, 'provider')) {
                SendReply::enqueue($this->store, $chat->id, $body,
                    'nobat:'.$booking->id.':'.$kind.':provider:'.today()->toDateString());
            }
        }
        foreach (User::where('shop_id', $this->store->shop)->get() as $user) {
            Notification::make()
                ->title(__('shop.nobat.notify.'.$kind.'_title', ['id' => $booking->id]))
                ->body($body)
                ->sendToDatabase($user);
        }
    }

    private function recordNotice(object $booking, string $kind, string $channel): bool
    {
        return (bool) DB::table('booking_reminders')->insertOrIgnore([
            'shop_id' => $this->store->shop, 'booking_id' => $booking->id,
            'kind' => $kind, 'channel' => $channel,
            'sent_on' => today()->toDateString(), 'created_at' => now(),
        ]);
    }

    private function sendSms(string $mobile, string $body): bool
    {
        $settings = $this->paymentSettings();
        try {
            $response = Http::timeout(10)->acceptJson()->post($settings['sms_url'], [
                'api_key' => $settings['sms_key'],
                'sender' => $settings['sms_sender'] ?? null,
                'receptor' => $mobile,
                'message' => $body,
            ]);
        } catch (\Throwable) {
            return false;
        }

        return $response->successful();
    }

    public function summaryText(object $booking): string
    {
        $service = $this->store->rows('booking_services')->find($booking->service_id);
        $provider = $this->store->rows('booking_providers')->find($booking->provider_id);
        $startsAt = Carbon::parse($booking->starts_at);

        return __('shop.nobat.summary', [
            'id' => $booking->id,
            'service' => $service?->name ?? '',
            'provider' => $provider?->name ?? '',
            'day' => __('shop.nobat.weekdays.'.$startsAt->dayOfWeek).' '.$startsAt->format('Y/m/d'),
            'time' => $startsAt->format('H:i'),
        ]);
    }

    public function messageFor(object $booking, string $kind, bool $provider = false): string
    {
        $key = 'shop.nobat.notify.'.$kind.($provider ? '_provider' : '');
        $text = __($key, ['summary' => $this->summaryText($booking), 'id' => $booking->id]);
        if ($kind === 'cancelled' && $booking->refund_amount > 0) {
            $text .= "\n".__('shop.nobat.notify.refund_line', [
                'amount' => PersianText::faDigits(number_format($booking->refund_amount)),
            ]);
        }

        return $text;
    }

    public function depositInstructions(object $booking): string
    {
        if ($booking->deposit_amount <= 0) {
            return __('shop.nobat.no_deposit');
        }
        $lines = [__('shop.nobat.deposit_due', [
            'amount' => PersianText::faDigits(number_format($booking->deposit_amount)),
            'deadline' => $booking->deposit_due_at
                ? Carbon::parse($booking->deposit_due_at)->format('H:i') : '',
        ])];
        $settings = $this->paymentSettings();
        if ($this->cardConfigured()) {
            $lines[] = __('shop.nobat.card_line', [
                'card' => $settings['card_number'],
                'holder' => $settings['card_holder'] ?? '',
            ]);
        }
        $lines[] = URL::temporarySignedRoute('booking.status', now()->addDays(7), [
            'shop' => $this->store->shop, 'booking' => $booking->id,
        ]);

        return implode("\n", $lines);
    }

    // ---- Report ----

    public function report(): array
    {
        $bookings = $this->store->rows('bookings');

        return [
            'deposit_paid' => (int) (clone $bookings)->where('deposit_status', 'paid')->sum('deposit_amount'),
            'deposit_forfeited' => (int) (clone $bookings)->where('deposit_status', 'forfeited')
                ->sum(DB::raw('deposit_amount - refund_amount')),
            'deposit_refunded' => (int) (clone $bookings)->sum('refund_amount'),
            'pending_deposit' => (clone $bookings)->where('status', 'pending_deposit')->count(),
            'upcoming' => (clone $bookings)->where('status', 'confirmed')->where('starts_at', '>', now())->count(),
            'cancelled' => (clone $bookings)->where('status', 'cancelled')->count(),
            'no_show' => (clone $bookings)->where('status', 'no_show')->count(),
            'completed' => (clone $bookings)->where('status', 'completed')->count(),
            'expired' => (clone $bookings)->where('status', 'expired')->count(),
        ];
    }

    // ---- Telegram / Bale chat flow ----

    /**
     * Simple numbered flow: «نوبت» → service → provider → day → time →
     * mobile. Returns the reply, or null when the message is not ours so
     * the previous order commands keep working untouched.
     */
    public function handleChat(int $conversationId, string $text): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        $normalized = trim(PersianText::normalize($text));
        $session = $this->store->rows('booking_sessions')->where('conversation_id', $conversationId)->first();
        if ($session && Carbon::parse($session->updated_at)->lt(now()->subMinutes(30))) {
            $this->store->rows('booking_sessions')->where('id', $session->id)->delete();
            $session = null;
        }
        if (in_array($normalized, ['نوبت', 'رزرو نوبت', 'book'], true)) {
            return $this->chatStart($conversationId);
        }
        if (preg_match('/^(لغو نوبت|لغو)\s+(\d+)$/u', $normalized, $match)) {
            return $this->chatCancel($conversationId, (int) $match[2]);
        }
        if (! $session) {
            return null;
        }
        if (in_array($normalized, ['انصراف', 'لغو'], true)) {
            $this->store->rows('booking_sessions')->where('id', $session->id)->delete();

            return __('shop.nobat.chat.cancelled_flow');
        }
        $choice = PersianText::parseInteger($normalized);

        return match ($session->step) {
            'service' => $this->chatChooseService($session, $choice),
            'provider' => $this->chatChooseProvider($session, $choice),
            'day' => $this->chatChooseDay($session, $choice),
            'slot' => $this->chatChooseSlot($session, $choice),
            'mobile' => $this->chatFinish($session, $normalized),
            default => null,
        };
    }

    private function chatStart(int $conversationId): string
    {
        $services = $this->services();
        if ($services->isEmpty()) {
            return __('shop.nobat.chat.no_service');
        }
        $this->store->rows('booking_sessions')->updateOrInsert(
            ['shop_id' => $this->store->shop, 'conversation_id' => $conversationId],
            ['step' => 'service', 'service_id' => null, 'provider_id' => null,
                'day' => null, 'starts_at' => null, 'created_at' => now(), 'updated_at' => now()]
        );

        return __('shop.nobat.chat.choose_service')."\n".$this->numbered($services->map(
            fn ($service) => $service->name.' — '.PersianText::faDigits(number_format($service->price))
                .' '.__('shop.common.toman')
        ));
    }

    private function chatChooseService(object $session, ?int $choice): string
    {
        $service = $choice ? $this->services()->get($choice - 1) : null;
        if (! $service) {
            return __('shop.nobat.chat.invalid_choice');
        }
        $providers = $this->providersFor($service->id);
        if ($providers->isEmpty()) {
            return __('shop.nobat.chat.no_provider');
        }
        $this->updateSession($session, ['step' => 'provider', 'service_id' => $service->id]);

        return __('shop.nobat.chat.choose_provider')."\n".$this->numbered($providers->pluck('name'));
    }

    private function chatChooseProvider(object $session, ?int $choice): string
    {
        $provider = $choice ? $this->providersFor($session->service_id)->get($choice - 1) : null;
        if (! $provider) {
            return __('shop.nobat.chat.invalid_choice');
        }
        $days = $this->availableDays($session->service_id, $provider->id, 7);
        if ($days->isEmpty()) {
            return __('shop.nobat.chat.no_slot');
        }
        $this->updateSession($session, ['step' => 'day', 'provider_id' => $provider->id]);

        return __('shop.nobat.chat.choose_day')."\n".$this->numbered($days->map(
            fn (Carbon $day) => __('shop.nobat.weekdays.'.$day->dayOfWeek).' '.$day->format('Y/m/d')
        ));
    }

    private function chatChooseDay(object $session, ?int $choice): string
    {
        $days = $this->availableDays($session->service_id, $session->provider_id, 7);
        $day = $choice ? $days->get($choice - 1) : null;
        if (! $day) {
            return __('shop.nobat.chat.invalid_choice');
        }
        $slots = $this->slots($session->service_id, $session->provider_id, $day);
        if ($slots->isEmpty()) {
            return __('shop.nobat.chat.no_slot');
        }
        $this->updateSession($session, ['step' => 'slot', 'day' => $day->toDateString()]);

        return __('shop.nobat.chat.choose_slot')."\n".$this->numbered(
            $slots->map(fn (Carbon $slot) => $slot->format('H:i'))
        );
    }

    private function chatChooseSlot(object $session, ?int $choice): string
    {
        $slots = $this->slots($session->service_id, $session->provider_id, Carbon::parse($session->day));
        $slot = $choice ? $slots->get($choice - 1) : null;
        if (! $slot) {
            return __('shop.nobat.chat.invalid_choice');
        }
        $this->updateSession($session, ['step' => 'mobile', 'starts_at' => $slot]);

        return __('shop.nobat.chat.ask_mobile', ['time' => $slot->format('H:i')]);
    }

    private function chatFinish(object $session, string $normalized): string
    {
        $mobile = str_replace(' ', '', $normalized);
        if (! preg_match('/^09[0-9]{9}$/', $mobile)) {
            return __('shop.nobat.chat.invalid_mobile');
        }
        $chat = $this->store->rows('conversations')->find($session->conversation_id);
        try {
            $booking = $this->book([
                'service_id' => $session->service_id,
                'provider_id' => $session->provider_id,
                'starts_at' => $session->starts_at,
                'customer_name' => $chat?->customer_name ?: __('shop.messages.default_customer'),
                'mobile' => $mobile,
                'channel' => $chat?->channel_kind ?? 'telegram',
                'conversation_id' => $session->conversation_id,
                'external_key' => 'chat:'.$session->conversation_id.':'.$session->starts_at,
            ]);
        } catch (ValidationException $error) {
            return $error->getMessage();
        }
        $this->store->rows('booking_sessions')->where('id', $session->id)->delete();

        return __('shop.nobat.chat.booked', ['summary' => $this->summaryText($booking)])
            ."\n".$this->depositInstructions($booking)
            ."\n".__('shop.nobat.chat.cancel_hint', ['id' => $booking->id]);
    }

    private function chatCancel(int $conversationId, int $bookingId): ?string
    {
        $booking = $this->store->rows('bookings')->where('conversation_id', $conversationId)
            ->find($bookingId);
        if (! $booking) {
            return null;
        }
        try {
            $booking = $this->cancel($bookingId, 'customer');
        } catch (ValidationException $error) {
            return $error->getMessage();
        }

        return $this->messageFor($booking, 'cancelled');
    }

    private function updateSession(object $session, array $values): void
    {
        $this->store->rows('booking_sessions')->where('id', $session->id)
            ->update($values + ['updated_at' => now()]);
    }

    private function numbered(Collection $lines): string
    {
        return $lines->values()->map(
            fn ($line, $index) => PersianText::faDigits($index + 1).'. '.$line
        )->implode("\n");
    }
}
