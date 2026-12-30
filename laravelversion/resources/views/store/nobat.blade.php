@php $enabled = $nobat->enabled(); $canEdit = in_array($role, ['admin', 'sales']); @endphp
<article>
  <h2>{{ __('shop.nobat.title') }}</h2>
  <p>{{ __('shop.nobat.subtitle') }}</p>
  <p><strong>{{ $enabled ? __('shop.nobat.module_on') : __('shop.nobat.module_off') }}</strong></p>
  <p><small>{{ __('shop.nobat.toggle_hint') }}</small></p>
  @if($role === 'admin')
  <form method="post" action="{{ route('nobat.toggle') }}">@csrf
    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
    <button>{{ $enabled ? __('shop.nobat.disable') : __('shop.nobat.enable') }}</button>
  </form>
  @endif
  @if($enabled)
  <p>{{ __('shop.nobat.public_link') }}<br>
  <input readonly dir="ltr" value="{{ $bookingLink }}" onclick="this.select()" style="width:100%">
  <small>{{ __('shop.nobat.public_link_hint') }}</small></p>
  @endif
</article>

@if($enabled)
<article>
  <h2>{{ __('shop.nobat.report_title') }}</h2>
  <div class="daily-cards">
    <article><span>{{ __('shop.nobat.report_deposit_paid') }}</span><b>{{ $fa($nobatReport['deposit_paid']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_forfeited') }}</span><b>{{ $fa($nobatReport['deposit_forfeited']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_refunded') }}</span><b>{{ $fa($nobatReport['deposit_refunded']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_pending') }}</span><b>{{ $fa($nobatReport['pending_deposit']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_upcoming') }}</span><b>{{ $fa($nobatReport['upcoming']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_cancelled') }}</span><b>{{ $fa($nobatReport['cancelled']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_no_show') }}</span><b>{{ $fa($nobatReport['no_show']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_completed') }}</span><b>{{ $fa($nobatReport['completed']) }}</b></article>
    <article><span>{{ __('shop.nobat.report_expired') }}</span><b>{{ $fa($nobatReport['expired']) }}</b></article>
  </div>
</article>

<article>
  <h2>{{ __('shop.nobat.bookings_title') }}</h2>
  <p><small>{{ __('shop.nobat.bookings_hint') }}</small></p>
  @forelse($bookings->groupBy(fn ($booking) => substr((string) $booking->starts_at, 0, 10)) as $day => $dayBookings)
  <h3>{{ __('shop.nobat.weekdays.'.\Illuminate\Support\Carbon::parse($day)->dayOfWeek) }} {{ $day }}</h3>
  @foreach($dayBookings as $booking)
  <div class="row">
    <p><strong>{{ substr((string) $booking->starts_at, 11, 5) }}</strong> · {{ $booking->customer_name }} · <span dir="ltr">{{ $booking->mobile }}</span><br>
    <small>{{ $bookingServices->firstWhere('id', $booking->service_id)?->name }} · {{ $bookingProviders->firstWhere('id', $booking->provider_id)?->name }}
    · {{ __('shop.nobat.statuses.'.$booking->status) }} · {{ __('shop.nobat.deposit_statuses.'.$booking->deposit_status) }}
    @if($booking->deposit_amount > 0) · {{ $fa($booking->deposit_amount) }} {{ __('shop.common.toman') }}@endif
    @if($booking->refund_amount > 0) · {{ __('shop.nobat.report_refunded') }}: {{ $fa($booking->refund_amount) }}@endif</small></p>
    <div class="actions">
      @if($booking->receipt_hash)
      <a href="{{ route('nobat.bookings.receipt', $booking->id) }}">{{ __('shop.nobat.receipt_view') }}</a>
      @endif
      @if($booking->deposit_status === 'review' && in_array($role, ['admin', 'finance']))
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="approve"><button>{{ __('shop.nobat.action_approve') }}</button>
      </form>
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="reject"><button>{{ __('shop.nobat.action_reject') }}</button>
      </form>
      @endif
      @if($canEdit && in_array($booking->status, ['pending_deposit', 'confirmed'], true))
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="reschedule">
        <input type="datetime-local" name="starts_at" required>
        <button>{{ __('shop.nobat.action_reschedule') }}</button>
      </form>
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="cancel"><button>{{ __('shop.nobat.action_cancel') }}</button>
      </form>
      @endif
      @if($canEdit && $booking->status === 'confirmed')
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="no_show"><button>{{ __('shop.nobat.action_no_show') }}</button>
      </form>
      <form method="post" action="{{ route('nobat.bookings.action', $booking->id) }}">@csrf
        <input type="hidden" name="action" value="completed"><button>{{ __('shop.nobat.action_completed') }}</button>
      </form>
      @endif
    </div>
  </div>
  @endforeach
  @empty
  <p>{{ __('shop.nobat.empty_bookings') }}</p>
  @endforelse
  @if($canEdit)
  <h3>{{ __('shop.nobat.manual_title') }}</h3>
  <form method="post" action="{{ route('nobat.bookings.store') }}" class="create">@csrf
    <input type="hidden" name="key" value="{{ Str::uuid() }}">
    <label>{{ __('shop.nobat.choose_service') }}
      <select name="service_id" required>
        @foreach($bookingServices->where('active', 1) as $service)<option value="{{ $service->id }}">{{ $service->name }}</option>@endforeach
      </select>
    </label>
    <label>{{ __('shop.nobat.choose_provider') }}
      <select name="provider_id" required>
        @foreach($bookingProviders->where('active', 1) as $provider)<option value="{{ $provider->id }}">{{ $provider->name }}</option>@endforeach
      </select>
    </label>
    <label>{{ __('shop.nobat.starts_at') }}<input type="datetime-local" name="starts_at" required></label>
    <label>{{ __('shop.nobat.customer_name') }}<input name="customer_name" required maxlength="120"></label>
    <label>{{ __('shop.nobat.mobile') }}<input name="mobile" required pattern="09[0-9]{9}" placeholder="09xxxxxxxxx"></label>
    <button>{{ __('shop.nobat.book_now') }}</button>
  </form>
  @endif
</article>

<article>
  <h2>{{ __('shop.nobat.services_title') }}</h2>
  @foreach($bookingServices as $service)
  <div class="row">
    <p><strong>{{ $service->name }}</strong> · {{ $service->active ? __('shop.nobat.active') : __('shop.nobat.inactive') }}<br>
    <small>{{ $fa($service->duration_min) }} {{ __('shop.nobat.duration_min') }} · {{ $fa($service->price) }} {{ __('shop.common.toman') }} · {{ __('shop.nobat.deposit_amount') }}: {{ $fa($service->deposit_amount) }}</small></p>
    @if($canEdit)
    <form method="post" action="{{ route('nobat.services.toggle', $service->id) }}">@csrf
      <input type="hidden" name="active" value="{{ $service->active ? 0 : 1 }}">
      <button>{{ $service->active ? __('shop.nobat.deactivate') : __('shop.nobat.activate') }}</button>
    </form>
    @endif
  </div>
  @endforeach
  @if($canEdit)
  <form method="post" action="{{ route('nobat.services.store') }}" class="create">@csrf
    <label>{{ __('shop.nobat.service_name') }}<input name="name" required maxlength="150"></label>
    <label>{{ __('shop.nobat.duration_min') }}<input name="duration_min" type="number" min="5" max="1440" value="30" required></label>
    <label>{{ __('shop.nobat.price') }}<input name="price" type="number" min="0" required></label>
    <label>{{ __('shop.nobat.deposit_amount') }}<input name="deposit_amount" type="number" min="0" value="0" required></label>
    <button>{{ __('shop.nobat.add_service') }}</button>
  </form>
  @endif
</article>

<article>
  <h2>{{ __('shop.nobat.providers_title') }}</h2>
  @foreach($bookingProviders as $provider)
  <div class="row">
    <p><strong>{{ $provider->name }}</strong> · {{ $provider->active ? __('shop.nobat.active') : __('shop.nobat.inactive') }}
    @if($provider->mobile)<br><small dir="ltr">{{ $provider->mobile }}</small>@endif</p>
    @if($canEdit)
    <form method="post" action="{{ route('nobat.providers.toggle', $provider->id) }}">@csrf
      <input type="hidden" name="active" value="{{ $provider->active ? 0 : 1 }}">
      <button>{{ $provider->active ? __('shop.nobat.deactivate') : __('shop.nobat.activate') }}</button>
    </form>
    @endif
  </div>
  @if($canEdit)
  <form method="post" action="{{ route('nobat.providers.services', $provider->id) }}" class="create">@csrf
    <label>{{ __('shop.nobat.provider_services') }} — {{ $provider->name }}
      <select name="service_ids[]" multiple size="{{ max(2, min(6, $bookingServices->count())) }}">
        @foreach($bookingServices as $service)
        <option value="{{ $service->id }}" @selected(($providerServices[$provider->id] ?? collect())->contains('service_id', $service->id))>{{ $service->name }}</option>
        @endforeach
      </select>
    </label>
    <button>{{ __('shop.nobat.save') }}</button>
  </form>
  <p><small>{{ __('shop.nobat.provider_services_hint') }}</small></p>
  @endif
  @endforeach
  @if($canEdit)
  <form method="post" action="{{ route('nobat.providers.store') }}" class="create">@csrf
    <label>{{ __('shop.nobat.provider_name') }}<input name="name" required maxlength="120"></label>
    <label>{{ __('shop.nobat.mobile') }}<input name="mobile" pattern="09[0-9]{9}" placeholder="09xxxxxxxxx"></label>
    <button>{{ __('shop.nobat.add_provider') }}</button>
  </form>
  @endif
</article>

<article>
  <h2>{{ __('shop.nobat.shifts_title') }}</h2>
  @foreach($bookingShifts as $shift)
  <div class="row">
    <p>{{ $bookingProviders->firstWhere('id', $shift->provider_id)?->name }} · {{ __('shop.nobat.weekdays.'.$shift->weekday) }} · {{ $shift->starts_at }}–{{ $shift->ends_at }}</p>
    @if($canEdit)
    <form method="post" action="{{ route('nobat.shifts.delete', $shift->id) }}">@csrf
      <button>{{ __('shop.nobat.delete') }}</button>
    </form>
    @endif
  </div>
  @endforeach
  @if($canEdit)
  <form method="post" action="{{ route('nobat.shifts.store') }}" class="create">@csrf
    <label>{{ __('shop.nobat.choose_provider') }}
      <select name="provider_id" required>
        @foreach($bookingProviders->where('active', 1) as $provider)<option value="{{ $provider->id }}">{{ $provider->name }}</option>@endforeach
      </select>
    </label>
    <label>{{ __('shop.nobat.weekday') }}
      <select name="weekday" required>
        @foreach(__('shop.nobat.weekdays') as $weekday => $name)<option value="{{ $weekday }}">{{ $name }}</option>@endforeach
      </select>
    </label>
    <label>{{ __('shop.nobat.shift_start') }}<input type="time" name="starts_at" value="09:00" required></label>
    <label>{{ __('shop.nobat.shift_end') }}<input type="time" name="ends_at" value="17:00" required></label>
    <button>{{ __('shop.nobat.add_shift') }}</button>
  </form>
  @endif
</article>

@if($role === 'admin')
<article>
  <h2>{{ __('shop.nobat.policy_title') }}</h2>
  <p><small>{{ __('shop.nobat.policy_hint') }}</small></p>
  <form method="post" action="{{ route('nobat.policy') }}" class="create">@csrf
    <label>{{ __('shop.nobat.cancel_hours') }}<input name="cancel_hours" type="number" min="0" max="720" value="{{ $nobat->cancelHours() }}" required></label>
    <label>{{ __('shop.nobat.late_forfeit_percent') }}<input name="late_forfeit_percent" type="number" min="0" max="100" value="{{ $nobat->lateForfeitPercent() }}" required></label>
    <label>{{ __('shop.nobat.deposit_deadline_minutes') }}<input name="deposit_deadline_minutes" type="number" min="5" max="10080" value="{{ $nobat->depositDeadlineMinutes() }}" required></label>
    <label>{{ __('shop.nobat.reminder_hours') }}<input name="reminder_hours" type="number" min="1" max="720" value="{{ $nobat->reminderHours() }}" required></label>
    <label>{{ __('shop.nobat.reminder_channel') }}
      <select name="reminder_channel">
        @foreach(['messenger', 'sms', 'both', 'off'] as $channel)
        <option value="{{ $channel }}" @selected($nobat->reminderChannel() === $channel)>{{ __('shop.nobat.channel_'.$channel) }}</option>
        @endforeach
      </select>
    </label>
    <button>{{ __('shop.nobat.save') }}</button>
  </form>
</article>

<article>
  <h2>{{ __('shop.nobat.payment_title') }}</h2>
  <p><small>{{ __('shop.nobat.payment_hint') }}</small></p>
  <form method="post" action="{{ route('nobat.payment') }}" class="create">@csrf
    <label>{{ __('shop.nobat.gateway_url') }}<input name="gateway_url" type="url" dir="ltr" value="{{ $nobatPayment['gateway_url'] ?? '' }}" placeholder="https://"></label>
    <label>{{ __('shop.nobat.gateway_verify_url') }}<input name="gateway_verify_url" type="url" dir="ltr" value="{{ $nobatPayment['gateway_verify_url'] ?? '' }}" placeholder="https://"></label>
    <label>{{ __('shop.nobat.gateway_key') }}<input name="gateway_key" type="password" autocomplete="off" placeholder="{{ !empty($nobatPayment['gateway_key']) ? __('shop.nobat.secret_set') : __('shop.nobat.secret_placeholder') }}"></label>
    <label>{{ __('shop.nobat.card_number') }}<input name="card_number" dir="ltr" value="{{ $nobatPayment['card_number'] ?? '' }}" maxlength="32"></label>
    <label>{{ __('shop.nobat.card_holder') }}<input name="card_holder" value="{{ $nobatPayment['card_holder'] ?? '' }}" maxlength="120"></label>
    <label>{{ __('shop.nobat.sms_url') }}<input name="sms_url" type="url" dir="ltr" value="{{ $nobatPayment['sms_url'] ?? '' }}" placeholder="https://"></label>
    <label>{{ __('shop.nobat.sms_key') }}<input name="sms_key" type="password" autocomplete="off" placeholder="{{ !empty($nobatPayment['sms_key']) ? __('shop.nobat.secret_set') : __('shop.nobat.secret_placeholder') }}"></label>
    <label>{{ __('shop.nobat.sms_sender') }}<input name="sms_sender" dir="ltr" value="{{ $nobatPayment['sms_sender'] ?? '' }}" maxlength="32"></label>
    <button>{{ __('shop.nobat.save') }}</button>
  </form>
</article>
@endif
@endif
