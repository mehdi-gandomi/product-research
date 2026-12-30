<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>سفارش شماره {{$order->id}}</title>
<link rel="stylesheet" href="/font.css">
<style>
body{font:16px/1.8 Vazir,Tahoma,sans-serif;margin:0}
main{max-width:95mm;padding:5mm;margin:auto;overflow-wrap:anywhere}
h1{font-size:21px}p{margin:.5em 0}
button{font:inherit;padding:8px 24px;background:#005e62;color:white;border:0;border-radius:8px;cursor:pointer}
@media print{button{display:none}main{padding:0;break-inside:avoid}}
</style></head>
<body><main>
<strong>سفارش {{$order->id}} · نسخه {{$order->current_version}}</strong>
<h1>{{$order->title}}</h1>
@foreach($lines as $line)<p>{{$line->label}} · {{$line->qty}} عدد</p>@endforeach
@if($order->discount)<p>تخفیف {{number_format($order->discount)}} تومان</p>@endif
@if($quantity)<p>تعداد {{$quantity}}</p>@endif
@if($customer)<p>{{$customer->name}} · <bdi>{{$customer->mobile}}</bdi></p>@endif
@if($order->tracking_code)<p>کد رهگیری <bdi>{{$order->tracking_code}}</bdi></p>@endif
<p>جمع با ارسال {{number_format($order->amount+$order->shipping_fee)}} تومان</p>
<p><strong>{{$order->balance<0?'عودت':'مانده'}} {{number_format(abs($order->balance))}} تومان</strong></p>
<button onclick="window.print()">چاپ برچسب</button>
</main></body></html>