<!doctype html><html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/font.css"><title>{{ __('shop.estelam.web_title') }}</title>
<style>body{background:#eff7f6;color:#17453f;font:16px/2 Vazir,Tahoma,sans-serif}main{max-width:520px;margin:7vh auto;padding:24px;border-radius:18px;background:white}input,button,select{display:block;width:100%;padding:10px;border:1px solid #cadcd8;border-radius:9px;margin-bottom:14px;box-sizing:border-box;font:inherit}button{background:#096d60;color:white;cursor:pointer}.item{border:1px solid #d4dee7;border-radius:12px;padding:16px;margin:16px 0}.error{color:#b3212c}</style></head>
<body><main><h2>{{ __('shop.estelam.web_title') }}</h2>
@if(session('number') || !empty($number))
<p role="status">{{ __('shop.estelam.web_registered', ['id' => session('number') ?? $number]) }}</p>
@else
<p>{{ __('shop.estelam.web_hint') }}</p>
@foreach($errors->all() as $error)<p class="error" role="alert">{{$error}}</p>@endforeach
<form method="post" action="{{ $searchUrl }}">@csrf
<input type="hidden" name="key" value="{{ Str::uuid() }}">
<label>{{ __('shop.estelam.search_placeholder') }}<input name="q" value="{{ $query }}" required></label>
<button>{{ __('shop.estelam.web_search') }}</button></form>
@if($results !== null)
  @if($results->isEmpty())
  <p role="status">{{ __('shop.estelam.reply_unanswered') }}</p>
  @else
    @if($results->count() > 1)<p role="status">{{ __('shop.estelam.ambiguous_hint') }}</p>@endif
    @foreach($results as $item)
    <div class="item">
      <p><strong>{{ $item->name }}</strong> · {{ $item->code }}<br>
      {{ __('shop.common.price') }}: {{ number_format($item->price) }} {{ __('shop.common.toman') }} / {{ $item->unit ?: __('shop.common.unit') }}<br>
      {{ __('shop.common.stock') }}: {{ $module->availableStock($item) === null ? __('shop.estelam.stock_unknown') : number_format($module->availableStock($item)) }}<br>
      {{ __('shop.estelam.updated_at', ['time' => substr((string) $item->updated_at, 0, 16)]) }}</p>
      <form method="post" action="{{ $orderUrl }}">@csrf
        <input type="hidden" name="price_item_id" value="{{ $item->id }}">
        <input type="hidden" name="key" value="{{ Str::uuid() }}">
        @if(!empty($inquiryId))<input type="hidden" name="inquiry_id" value="{{ $inquiryId }}">@endif
        <label>{{ __('shop.common.qty') }}<input name="qty" type="number" min="1" max="1000" value="1" required></label>
        <label>{{ __('shop.intake.full_name') }}<input name="name" required></label>
        <label>{{ __('shop.intake.mobile') }}<input name="mobile" type="tel" required placeholder="09xxxxxxxxx"></label>
        <button>{{ __('shop.estelam.web_order') }}</button>
      </form>
    </div>
    @endforeach
  @endif
@endif
@endif
</main></body></html>
