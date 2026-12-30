<!doctype html><html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/font.css"><title>{{ __('shop.nobat.web_title') }}</title>
<style>body{background:#eff7f6;color:#17453f;font:16px/2 Vazir,Tahoma,sans-serif;margin:0}main{max-width:560px;margin:5vh auto;padding:24px;border-radius:18px;background:white;box-sizing:border-box}input,button,select{display:block;width:100%;padding:10px;border:1px solid #cadcd8;border-radius:9px;margin-bottom:14px;box-sizing:border-box;font:inherit}button{background:#096d60;color:white;cursor:pointer;border:0}button.secondary{background:#e3efec;color:#17453f}.slot{display:inline-block;width:auto;margin:0 0 8px 8px;background:#e3efec;color:#17453f}.slot[aria-pressed="true"]{background:#096d60;color:white}.item{border:1px solid #d4dee7;border-radius:12px;padding:16px;margin:16px 0}.error{color:#b3212c}.ok{color:#096d60;font-weight:700}small{color:#5b726d}</style></head>
<body><main>
@if($booking)
<h2>{{ __('shop.nobat.status_title') }}</h2>
@if(session('success'))<p class="ok" role="status">{{ session('success') }}</p>@endif
@foreach($errors->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
<div class="item">
  <p><strong>{{ $module->summaryText($booking) }}</strong><br>
  {{ __('shop.nobat.statuses.'.$booking->status) }} · {{ __('shop.nobat.deposit_statuses.'.$booking->deposit_status) }}</p>
  @if($booking->status === 'confirmed')<p class="ok">{{ __('shop.nobat.confirmed_note') }}</p>
  @elseif($booking->status === 'expired')<p class="error">{{ __('shop.nobat.expired_note') }}</p>
  @elseif($booking->status === 'cancelled')<p class="error">{{ __('shop.nobat.cancelled_note') }}</p>
  @elseif($booking->deposit_status === 'review')<p>{{ __('shop.nobat.review_note') }}</p>
  @else<p>{{ __('shop.nobat.deposit_pending_note') }}</p>@endif
</div>
@if($booking->status === 'pending_deposit')
<p>{{ $module->depositInstructions($booking) }}</p>
@if($module->gatewayConfigured())
<form method="post" action="{{ $payUrl }}">@csrf<button>{{ __('shop.nobat.pay_gateway') }}</button></form>
@endif
@if($module->cardConfigured() && $booking->deposit_status !== 'review')
<p><small>{{ __('shop.nobat.pay_card_hint') }}</small></p>
<form method="post" action="{{ $receiptUrl }}" enctype="multipart/form-data">@csrf
  <input type="file" name="proof" accept=".png,.jpg,.jpeg,.pdf" required>
  <button class="secondary">{{ __('shop.nobat.upload_receipt') }}</button>
</form>
@endif
@endif
@if(in_array($booking->status, ['pending_deposit', 'confirmed'], true))
<form method="post" action="{{ $cancelUrl }}" onsubmit="return confirm('{{ __('shop.nobat.cancel_booking') }}؟')">@csrf
  <button class="secondary">{{ __('shop.nobat.cancel_booking') }}</button>
</form>
@endif
@else
<h2>{{ __('shop.nobat.web_title') }}</h2>
<p>{{ __('shop.nobat.web_hint') }}</p>
@foreach($errors->all() as $error)<p class="error" role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ $slotsUrl }}">@csrf
  <label>{{ __('shop.nobat.choose_service') }}
    <select name="service_id" required>
      @foreach($services as $service)
      <option value="{{ $service->id }}" @selected($service->id === $serviceId)>{{ $service->name }} · {{ \App\PersianText::faDigits(number_format($service->price)) }} {{ __('shop.common.toman') }}@if($service->deposit_amount > 0) · {{ __('shop.nobat.deposit') }} {{ \App\PersianText::faDigits(number_format($service->deposit_amount)) }}@endif</option>
      @endforeach
    </select>
  </label>
  <label>{{ __('shop.nobat.choose_provider') }}
    <select name="provider_id" required>
      @foreach($providers as $provider)
      <option value="{{ $provider->id }}" @selected($provider->id === $providerId)>{{ $provider->name }}</option>
      @endforeach
    </select>
  </label>
  <label>{{ __('shop.nobat.choose_day') }}
    <select name="day" required>
      @foreach($days as $availableDay)
      <option value="{{ $availableDay->toDateString() }}" @selected($day && $availableDay->isSameDay($day))>{{ __('shop.nobat.weekdays.'.$availableDay->dayOfWeek) }} {{ \App\PersianText::faDigits($availableDay->format('Y/m/d')) }}</option>
      @endforeach
    </select>
  </label>
  <button class="secondary">{{ __('shop.nobat.show_slots') }}</button>
</form>
@if($slots->isEmpty())
<p role="status">{{ __('shop.nobat.no_slots') }}</p>
@else
<form method="post" action="{{ $bookUrl }}">@csrf
  <input type="hidden" name="service_id" value="{{ $serviceId }}">
  <input type="hidden" name="provider_id" value="{{ $providerId }}">
  <input type="hidden" name="key" value="{{ Str::uuid() }}">
  <p>{{ __('shop.nobat.choose_slot') }} — {{ __('shop.nobat.weekdays.'.$day->dayOfWeek) }} {{ \App\PersianText::faDigits($day->format('Y/m/d')) }}</p>
  <div role="group" aria-label="{{ __('shop.nobat.choose_slot') }}">
    @foreach($slots as $slot)
    <button type="button" class="slot" data-slot="{{ $slot->format('Y-m-d H:i') }}" aria-pressed="false">{{ \App\PersianText::faDigits($slot->format('H:i')) }}</button>
    @endforeach
  </div>
  <input type="hidden" name="starts_at" id="starts_at" required>
  <label>{{ __('shop.intake.full_name') }}<input name="customer_name" required maxlength="120"></label>
  <label>{{ __('shop.intake.mobile') }}<input name="mobile" type="tel" required placeholder="09xxxxxxxxx" pattern="09[0-9]{9}"></label>
  <button id="book-submit" disabled>{{ __('shop.nobat.confirm_booking') }}</button>
</form>
<script>
document.querySelectorAll('.slot').forEach(function (button) {
  button.addEventListener('click', function () {
    document.querySelectorAll('.slot').forEach(function (other) { other.setAttribute('aria-pressed', 'false'); });
    button.setAttribute('aria-pressed', 'true');
    document.getElementById('starts_at').value = button.dataset.slot;
    document.getElementById('book-submit').disabled = false;
  });
});
</script>
@endif
@endif
</main></body></html>
