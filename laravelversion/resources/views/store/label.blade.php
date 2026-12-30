<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('shop.label.title', ['id' => $order->id]) }}</title>
<link rel="stylesheet" href="/font.css">
<style>
body{font:16px/1.8 Vazir,Tahoma,sans-serif;margin:0}
main{max-width:95mm;padding:5mm;margin:auto;overflow-wrap:anywhere}
h1{font-size:21px}p{margin:.5em 0}
button{font:inherit;padding:8px 24px;background:#005e62;color:white;border:0;border-radius:8px;cursor:pointer}
@media print{button{display:none}main{padding:0;break-inside:avoid}}
</style></head>
<body><main>
<strong>{{ __('shop.label.heading', ['id' => $order->id, 'version' => $order->current_version]) }}</strong>
<h1>{{$order->title}}</h1>
@foreach($lines as $line)<p>{{$line->label}} · {{$line->qty}} {{ __('shop.common.unit') }}</p>@endforeach
@if($order->discount)<p>{{ __('shop.common.discount') }} {{number_format($order->discount)}} {{ __('shop.common.toman') }}</p>@endif
@if($quantity)<p>{{ __('shop.label.qty', ['qty' => $quantity]) }}</p>@endif
@if($customer)<p>{{$customer->name}} · <bdi>{{$customer->mobile}}</bdi></p>@endif
@if($order->tracking_code)<p>{{ __('shop.label.tracking_code') }} <bdi>{{$order->tracking_code}}</bdi></p>@endif
<p>{{ __('shop.label.total_with_shipping', ['amount' => number_format($order->amount+$order->shipping_fee)]) }}</p>
<p><strong>{{$order->balance<0?__('shop.common.refund'):__('shop.common.balance')}} {{number_format(abs($order->balance))}} {{ __('shop.common.toman') }}</strong></p>
<button onclick="window.print()">{{ __('shop.label.print') }}</button>
</main></body></html>
