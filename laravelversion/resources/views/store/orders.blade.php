<section class="ledger">
<form class="filters">
<label>@svg('heroicon-o-magnifying-glass')<input aria-label="جستجوی سفارش" name="q"  value="{{request('q')}}" placeholder="شماره، عنوان، موبایل یا کانال"></label>
<select aria-label="مرحله سفارش" name="stage"><option value="">همه مراحل</option>@foreach($stages as $key=>$label)<option value="{{$key}}" @selected(request('stage')===$key)>{{$label}}</option>@endforeach</select>
<button>جستجو</button>@if(request('q')||request('stage'))<a href="?tab=orders">حذف فیلتر</a>@endif<a class="export" href="/api/export.csv">@svg('heroicon-o-arrow-down-tray')خروجی CSV</a>
</form>
<div class="columns"><span>عنوان سفارش</span><span>کانال سفارش</span><span>وضعیت</span><span>مبلغ کل</span><span>مانده پرداخت</span></div>
@forelse($orders as $o)
@php
$customer=$customers->get($o->customer_id);
@endphp
<details class="order" id="order-{{$o->id}}" @if((string)request('q')===(string)$o->id || (string)session('selected')===(string)$o->id) open @endif>
<summary>
<span><b>{{$o->title}}</b><small>{{$customer?->name}} @if($customer) · @endif شماره سفارش {{$fa($o->id)}}</small></span>
<span>{{$names[$o->channel_kind]??$o->channel_kind}}</span>
<span class="status {{$o->stage}}">{{$stages[$o->stage]??$o->stage}}</span>
<span class="money"><i>جمع </i>{{$fa($o->amount+$o->shipping_fee)}} تومان</span>
<span class="money"><i>مانده </i>@if($o->balance<0)عودت @endif{{$fa(abs($o->balance))}} تومان</span>
@svg('heroicon-o-chevron-left')
</summary><div class="actions">
@if(!in_array($o->stage,['cancelled','returned']))
<a target="_blank" href="{{route('order.label',$o->id)}}">@svg('heroicon-o-printer') چاپ برچسب نسخه {{$o->current_version}}</a>
@endif
@foreach($lines->get($o->id,[]) as $line)
<p>{{$line->label}} · {{$fa($line->qty)}} عدد × {{$fa($line->unit_price)}} تومان</p>
@endforeach
@if($o->discount)<p>تخفیف {{$fa($o->discount)}} تومان</p>@endif
@if($o->return_reason)<p>علت مرجوعی · {{$o->return_reason}}</p>@endif
@if($role!=='finance' && in_array($o->stage,['delivered','shipped']))
<details><summary>دریافت مرجوعی کامل</summary>
<p>همه اقلام به موجودی قابل فروش برمی‌گردند. مبلغ کالا و کرایه از حساب مشتری کسر می‌شود. بازپرداخت را در بخش عودت وجه ثبت کنید.</p>
<form method="post" action="/workspace/return">@csrf
<input type="hidden" name="id" value="{{$o->id}}">
<label>علت مرجوعی<input name="reason" required maxlength="400"></label>
<button>همه اقلام را دریافت کردم</button>
</form></details>
@endif
@if($o->next_action||$o->due_at)<strong>{{$o->next_action}} {{$o->due_at}}</strong>@endif
@if($customer || $o->source_text || $o->tracking_code)
<p>{{$customer?->name}} <bdi>{{$customer?->mobile}}</bdi> {{$o->source_text}} @if($o->tracking_code) · رهگیری {{$o->tracking_code}} @endif</p>
@endif
@if(preg_match('~^https?://~i',$o->source_url??''))<a href="{{$o->source_url}}" rel="noreferrer">مشاهده پیام اصلی</a>@endif
@if($role!=='finance' && !in_array($o->stage,['cancelled','delivered','returned']))
@if($expired->has($o->id))
<form method="post" action="/workspace/renew">@csrf
<input type="hidden" name="id" value="{{$o->id}}">
<strong>مهلت رزرو تمام شده است.</strong>
<button>بررسی موجودی و تمدید دو ساعته</button>
</form>
@endif
<form method="post" action="/workspace/stage">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<select name="stage">@foreach($stages as $key=>$label)@continue($key==='returned')<option value="{{$key}}" @selected($o->stage===$key)>{{$label}}</option>@endforeach</select>
<input name="next_action" placeholder="اقدام بعدی" value="{{$o->next_action}}">
<input name="tracking_code" placeholder="رهگیری" value="{{$o->tracking_code}}">
<button>به‌روزرسانی</button>
</form>
<details><summary>اصلاح عنوان یا مبلغ</summary>
<form method="post" action="/workspace/revise">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input name="title" value="{{$o->title}}" required>
<input type="number" name="amount" value="{{$o->amount}}" required>
<button>پیشنهاد اصلاح</button>
</form></details>
@foreach($proposals->get($o->id,[]) as $v)
<form method="post" action="/workspace/confirm">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input type="hidden" name="version" value="{{$v->version}}">{{json_decode($v->snapshot)->title}} · {{json_decode($v->snapshot)->amount}}<a target="_blank" href="{{URL::temporarySignedRoute('approval',now()->addDay(),['shop'=>$s->shop,'order'=>$o->id,'version'=>$v->version])}}">لینک تأیید ۲۴ ساعته</a>
<button>ثبت تأیید مشتری برای نسخه {{$v->version}}</button>
</form>
@endforeach
@endif
@foreach(['payment'=>'ثبت پرداخت','refund'=>'ثبت عودت'] as $method=>$text)
@continue(($method==='payment'&&($role==='finance'||$o->balance<=0))||($method==='refund'&&($role==='sales'||(in_array($o->stage,['cancelled','returned'])?0:$o->amount+$o->shipping_fee)<=$o->balance)))
@if($method==='refund')<details><summary>عودت وجه</summary>@endif
<form method="post" enctype="multipart/form-data" action="/workspace/{{$method}}">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input type="hidden" name="idempotency_key" value="{{Str::uuid()}}">
<input name="amount" type="number" min="1" placeholder="مبلغ (تومان)" required>
<input name="receipt_hash" placeholder="شماره مرجع بانکی" @required($method==='refund')>@if($method==='payment')<label>یا تصویر رسید<input name="proof" type="file"  accept="image/png,image/jpeg,application/pdf"></label>@endif<button>{{$text}}</button>
</form>@if($method==='refund')</details>@endif
@endforeach
@foreach($payments->get($o->id,[]) as $pay)<p>@if(str_starts_with($pay->receipt_hash??'','file-'))<a href="/receipts/{{$pay->id}}">دریافت رسید</a>@else {{$pay->receipt_hash}} @endif · {{number_format($pay->amount)}} · {{['approved'=>'تأیید','refunded'=>'عودت','pending_review'=>'در انتظار بررسی','rejected'=>'رد شده'][$pay->status]??$pay->status}}</p>@endforeach
</div></details>
@empty <article>سفارشی پیدا نشد. <a href="?tab=new">ثبت سفارش</a>
</article>@endforelse</section>
@if($orders->previousPageUrl())<a href="{{$orders->previousPageUrl()}}">قبلی</a>@endif
@if($orders->nextPageUrl())<a href="{{$orders->nextPageUrl()}}">بعدی</a>@endif
