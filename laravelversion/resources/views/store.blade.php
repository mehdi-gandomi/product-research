<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="csrf-token" content="{{csrf_token()}}"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ __('shop.app.name') }}</title>
<link rel="stylesheet" href="/workspace.css">
</head><body>
@php
$tabs=__('shop.tabs');
$role=auth()->user()->role;
$products=in_array($tab,['new','inventory'])?$s->rows('products')->get():[];
$variants=in_array($tab,['new','inventory'])?$s->rows('product_variants')->get()->groupBy('product_id'):collect();
$slots=in_array($tab,['new','inventory'])?$s->rows('capacity_slots')->get():[];
$icons=['orders'=>'shopping-cart','board'=>'view-columns','inbox'=>'envelope','inventory'=>'archive-box','estelam'=>'calculator','direct'=>'chat-bubble-left-right','nobat'=>'calendar-days','tamas'=>'phone-arrow-down-left','finance'=>'receipt-percent','reports'=>'chart-bar','team'=>'users'];
$names=__('shop.channels');
$fa=fn($n)=>app()->getLocale()==='fa'?strtr(number_format($n),array_combine(range(0,9),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY))):number_format($n);
@endphp
<header><nav><a class="brand" href="/admin">{{ __('shop.app.name') }}</a>
<div class="menu" aria-label="{{ __('shop.nav.sections') }}">
@foreach($icons as $key=>$icon)
<a @if($key===$tab || ($key==='orders'&&$tab==='new')) aria-current="page" @endif href="?tab={{$key}}">@svg('heroicon-o-'.$icon){{$tabs[$key]}}</a>
@endforeach
</div>
<a class="account" href="/admin">@svg('heroicon-o-user-circle'){{auth()->user()->name}}</a></nav></header>
<main><div class="row"><h1>{{$tabs[$tab]??''}}</h1>
@if($role!=='finance' && $tab!=='new')<a class="primary" href="?tab=new">@svg('heroicon-o-plus'){{ __('shop.nav.new_order') }}</a>@else<a href="?tab=orders">{{ __('shop.nav.orders_list') }}</a>@endif</div>
@if(session('success'))<strong role="status">{{session('success')}}</strong>@endif
@foreach($errors->all() as $error)<p class="error" role="alert">{{$error}}</p>@endforeach
<datalist id="channels">@foreach($channels as $channel)<option value="{{$channel}}">@endforeach</datalist>
@include('store.'.$tab)
</main><script>
const shopText=@js(['refund'=>__('shop.orders.confirm_refund'),'close'=>__('shop.orders.confirm_close'),'return'=>__('shop.orders.confirm_return')]);
document.querySelectorAll('input[placeholder],textarea[placeholder]').forEach(field=>field.setAttribute('aria-label',field.placeholder));
document.querySelectorAll('form[action="/workspace/refund"]').forEach(form=>form.onsubmit=()=>confirm(shopText.refund.replace(':amount',Number(form.elements.amount.value).toLocaleString('fa-IR'))));
document.querySelectorAll('form[action="/workspace/stage"]').forEach(form=>form.onsubmit=()=>!['cancelled','delivered'].includes(form.elements.stage.value)||confirm(shopText.close));
document.querySelectorAll('form[action="/workspace/return"]').forEach(form=>form.onsubmit=()=>confirm(shopText.return));
document.querySelector('details.order[open]')?.scrollIntoView({block:'nearest'});
</script></body></html>
