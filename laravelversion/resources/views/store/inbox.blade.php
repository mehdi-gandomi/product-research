@if($role==='admin')
<details><summary>اتصال کانال‌ها</summary>
@foreach(App\ChannelConnection::CHANNELS as $channel)
@php
$meta=in_array($channel,['instagram','whatsapp']);
$connection=App\ChannelConnection::read($s,$channel);
$receive=!empty($connection['secret']) && (!$meta || !empty($connection['verify']));
$send=!empty($connection['token']) && (!$meta || !empty($connection['endpoint']));
unset($connection);
$last=$s->rows('inbox_events')->where('channel',$channel)->max('created_at');
@endphp
<details><summary>{{$names[$channel]}} · {{$receive&&$send?'تنظیم شده':'نیاز به تنظیم'}}</summary>
<p>آخرین پیام {{$last??'هنوز پیامی نرسیده'}}</p>
@if($receive)<p>مسیر دریافت برای ثبت روی دامنه عمومی HTTPS</p><code dir="ltr">/hooks/{{$channel}}/{{$s->shop}}</code>@endif
<form action="/workspace/connection" method="post" autocomplete="off">@csrf
<input type="hidden" name="channel" value="{{$channel}}">
<label>توکن ارسال<input type="password" name="token" autocomplete="new-password" required></label>
<label>{{$meta?'App Secret':'رمز وب‌هوک'}}<input type="password" name="secret" minlength="16" autocomplete="new-password" required></label>
@if($meta)
<label>رمز تأیید وب‌هوک<input type="password" name="verify" minlength="12" required autocomplete="new-password"></label>
<label>{{$channel==='instagram'?'شناسه حساب حرفه‌ای':'شناسه شماره تلفن'}}<input name="account" required inputmode="numeric"></label>
<label>آدرس ارسال پیام متا<input dir="ltr" type="url" name="endpoint" required placeholder="https://graph.facebook.com/v…/…/messages"></label>
@endif
<button>ذخیره اتصال</button>
</form>
@if($receive||$send)
<form action="/workspace/connection" method="post" onsubmit="return confirm('اتصال این کانال قطع شود؟')">@csrf
<input type="hidden" name="channel" value="{{$channel}}">
<button name="disconnect" value="1">قطع اتصال</button>
</form>
@endif
</details>
@endforeach</details>
<details><summary>پاسخ خصوصی به کامنت اینستاگرام</summary>
<form method="post" action="/workspace/comment-rule">@csrf
<label>عنوان قانون<input required name="name" maxlength="60"></label>
<label>کلیدواژه<input required name="keyword" maxlength="100"></label>
<label>نوع تطبیق<select name="match_type"><option value="exact">دقیق</option><option value="contains">شامل عبارت</option></select></label>
<label>شناسه پست<input name="media_id" placeholder="خالی برای همه پست‌ها"></label>
<textarea required name="reply_text" maxlength="900" placeholder="متن دایرکت"></textarea>
<button>ذخیره قانون</button>
</form>
<small>اولین قانون منطبق از جدیدترین‌ها اجرا می‌شود. ارجاع به اپراتور پاسخ خودکار را متوقف می‌کند.</small>
@foreach($s->rows('ig_rules')->where('kind','keyword')->latest('id')->get() as $rule)
@if(parse_url($rule->link_url??'',PHP_URL_HOST)!=='example.com' && !$rule->follow_gate)
<form method="post" action="/workspace/toggle-rule">@csrf
<input type="hidden" name="id" value="{{$rule->id}}">
<b>{{$rule->name}}</b> · {{$rule->keyword}} · {{$rule->reply_text}}
<button name="active" value="{{$rule->active?0:1}}">{{$rule->active?'توقف':'فعال کردن'}}</button>
</form>
@endif
@endforeach</details>
@endif
<article>@if($role!=='finance')<form method="post" action="/workspace/conversation">@csrf<input list="channels" name="channel_kind" required placeholder="کانال">
<input name="customer_name" required placeholder="مشتری">
<textarea name="last_message" required placeholder="پیام مشتری"></textarea>
<button>ثبت پیام</button>
</form>@endif</article>
@forelse($s->rows('conversations')->orderByDesc('unread')->latest('updated_at')->get() as $c)
<article><b>{{$c->customer_name}} · {{$names[$c->channel_kind]??$c->channel_kind}} · {{$c->status==='open'?'باز':'بسته'}}</b><p>{{$c->last_message}}</p>
@if($c->external_id)
@foreach($s->rows('inbox_events')->where('conversation_id',$c->id)->whereNotNull('attachment')->latest('id')->limit(5)->get() as $photo)
@if($photo->attachment==='failed')<p>دریافت تصویر ناموفق بود.</p>@else
<a target="_blank" href="/messages/{{$photo->id}}/photo">مشاهده تصویر · {{$photo->created_at}}</a>
@if($role!=='finance' && !$s->rows('payments')->where('receipt_hash',$photo->attachment)->where('status','!=','rejected')->exists())
<form method="post" action="/workspace/attach">@csrf
<input type="hidden" name="event" value="{{$photo->id}}">
<input type="hidden" name="idempotency_key" value="{{Str::uuid()}}">
<select name="id" aria-label="سفارش مرتبط" required><option value="">سفارش این گفتگو</option>
@foreach($s->rows('orders')->where('conversation_id',$c->id)->whereNotIn('stage',['cancelled','returned'])->get() as $order)
<option value="{{$order->id}}">#{{$order->id}} · {{$order->title}}</option>
@endforeach</select>
<input required name="amount" type="number" min="1" placeholder="مبلغ رسید به تومان">
<button>ارسال برای بررسی مالی</button>
</form>
@endif
@endif
@endforeach
@if($role!=='finance')<form method="post" action="/workspace/automation">@csrf<input type="hidden" name="id" value="{{$c->id}}">
<input type="hidden" name="paused" value="{{$c->automation_paused?0:1}}">
<button>{{$c->automation_paused?'ادامه پاسخ خودکار':'توقف ربات'}}</button>
</form>@endif
@foreach($s->rows('inbox_events')->where('conversation_id',$c->id)->latest('id')->skip(1)->take(5)->get() as $message)
<p><small>{{$message->created_at}} · {{$message->body}}</small></p>
@endforeach
@foreach($s->rows('outbox')->where('kind','social')->where('entity_id',$c->id)->latest('id')->limit(4)->get() as $reply)
<p>{{json_decode($reply->payload)->body}} · {{['pending'=>'در صف ارسال','sent'=>'ارسال شد','failed'=>'ارسال ناموفق','skipped'=>'متوقف شد'][$reply->status]??$reply->status}}</p>
@if($role==='admin' && $reply->status==='failed')
<form method="post" action="/workspace/retry">@csrf
<input type="hidden" name="id" value="{{$reply->id}}"><button>تلاش مجدد برای ارسال</button>
</form>
@endif
@endforeach
@if($role!=='finance' && $c->owner_user_id && $c->owner_user_id!==auth()->id() && $members->has($c->owner_user_id))
<p>مسئول پاسخ <b>{{$members[$c->owner_user_id]}}</b> است. برای پاسخ‌گویی ابتدا گفت‌وگو را به خودتان ارجاع دهید.</p>
@elseif($role!=='finance')<form method="post" action="/workspace/reply">@csrf<input name="id" type="hidden" value="{{$c->id}}">
<input name="key" type="hidden" value="{{Str::uuid()}}">
<input name="body" required placeholder="پاسخ اپراتور">
<button>ارسال پاسخ</button>
</form>@endif
@endif
@if($role!=='finance')<form method="post" action="/workspace/assign">@csrf<input type="hidden" name="id" value="{{$c->id}}">
<select name="owner_user_id">@foreach($members as $id=>$name)<option value="{{$id}}" @selected($id===$c->owner_user_id)>{{$name}}</option>@endforeach</select>
<input name="next_action" required value="{{$c->next_action}}" placeholder="اقدام بعدی">
<select name="status"><option value="open">باز</option><option value="closed" @selected($c->status==='closed')>بسته</option></select>
<button>ارجاع</button>@if($c->status==='open')<a href="?tab=new&chat={{$c->id}}">ساخت سفارش</a>@endif</form>@endif</article>
@empty<article>پیامی در صندوق نیست.</article>@endforelse
