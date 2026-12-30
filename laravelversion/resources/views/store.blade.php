<!doctype html>
<html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="csrf-token" content="{{csrf_token()}}"><meta name="viewport" content="width=device-width,initial-scale=1"><title>سفارش‌یار</title>
<link rel="stylesheet" href="/workspace.css">
</head><body>
@php
$tabs=['orders'=>'سفارش‌ها','new'=>'ثبت سفارش','inbox'=>'صندوق پیام','inventory'=>'کالا و ظرفیت','finance'=>'رسیدها','reports'=>'گزارش','team'=>'تیم'];
$role=auth()->user()->role;
$products=in_array($tab,['new','inventory'])?$s->rows('products')->get():[];
$variants=in_array($tab,['new','inventory'])?$s->rows('product_variants')->get()->groupBy('product_id'):collect();
$slots=in_array($tab,['new','inventory'])?$s->rows('capacity_slots')->get():[];
$icons=['orders'=>'shopping-cart','inbox'=>'envelope','inventory'=>'archive-box','finance'=>'receipt-percent','reports'=>'chart-bar','team'=>'users'];
$names=['instagram'=>'اینستاگرام','telegram'=>'تلگرام','whatsapp'=>'واتساپ','eitaa'=>'ایتا','bale'=>'بله','website'=>'سایت','phone'=>'تلفنی','woocommerce'=>'ووکامرس','rubika'=>'روبیکا'];
$fa=fn($n)=>strtr(number_format($n),array_combine(range(0,9),preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY)));
@endphp
<header><nav><a class="brand" href="/admin">سفارش‌یار</a>
<div class="menu" aria-label="بخش‌های فروشگاه">
@foreach($icons as $key=>$icon)
<a @if($key===$tab || ($key==='orders'&&$tab==='new')) aria-current="page" @endif href="?tab={{$key}}">@svg('heroicon-o-'.$icon){{$tabs[$key]}}</a>
@endforeach
</div>
<a class="account" href="/admin">@svg('heroicon-o-user-circle'){{auth()->user()->name}}</a></nav></header>
<main><div class="row"><h1>{{$tabs[$tab]??''}}</h1>
@if($role!=='finance' && $tab!=='new')<a class="primary" href="?tab=new">@svg('heroicon-o-plus')ثبت سفارش جدید</a>@else<a href="?tab=orders">فهرست سفارش‌ها</a>@endif</div>
@if(session('success'))<strong role="status">{{session('success')}}</strong>@endif
@foreach($errors->all() as $error)<p class="error" role="alert">{{$error}}</p>@endforeach
<datalist id="channels">@foreach($channels as $channel)<option value="{{$channel}}">@endforeach</datalist>
@include('store.'.$tab)
</main><script>
document.querySelectorAll('input[placeholder],textarea[placeholder]').forEach(field=>field.setAttribute('aria-label',field.placeholder));
document.querySelectorAll('form[action="/workspace/refund"]').forEach(form=>form.onsubmit=()=>confirm('عودت '+Number(form.elements.amount.value).toLocaleString('fa-IR')+' تومان ثبت شود؟'));
document.querySelectorAll('form[action="/workspace/stage"]').forEach(form=>form.onsubmit=()=>!['cancelled','delivered'].includes(form.elements.stage.value)||confirm('با این تغییر سفارش بسته می‌شود. ادامه می‌دهید؟'));
document.querySelectorAll('form[action="/workspace/return"]').forEach(form=>form.onsubmit=()=>confirm('مرجوعی تمام اقلام و هزینه ارسال ثبت شود؟'));
document.querySelector('details.order[open]')?.scrollIntoView({block:'nearest'});
</script></body></html>