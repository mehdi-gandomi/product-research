<!doctype html><html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/font.css"><title>{{ __('shop.intake.title') }}</title>
<style>body{background:#eff7f6;color:#17453f;font:16px/2 Vazir,Tahoma}main{max-width:440px;margin:7vh auto;padding:24px;border-radius:18px;background:white}input,button,select{display:block;width:100%;padding:10px;border:1px solid #cadcd8;border-radius:9px;margin-bottom:14px;box-sizing:border-box;font:inherit}button{background:#096d60;color:white}</style></head>
<body><main><h2>{{ __('shop.intake.title') }}</h2>
@if(session('number'))<p>{{ __('shop.intake.registered', ['id' => session('number')]) }}</p>@else
@foreach($errors->all() as $error)<p>{{$error}}</p>@endforeach
<form method="post">@csrf<input type="hidden" name="key" value="{{old('key',Str::uuid())}}">
<label>{{ __('shop.intake.product') }}<select name="product_id" required>@foreach($products as $product)<option value="{{$product->id}}">{{$product->name}} · {{number_format($product->price)}} {{ __('shop.common.toman') }}</option>@endforeach</select></label>
<label>{{ __('shop.common.qty') }}<input name="qty" type="number" min="1" max="10" value="1" required></label>
<label>{{ __('shop.intake.full_name') }}<input name="name" required></label><label>{{ __('shop.intake.mobile') }}<input name="mobile" type="tel" required placeholder="09xxxxxxxxx"></label>
<button>{{ __('shop.intake.submit') }}</button></form>@endif</main></body></html>
