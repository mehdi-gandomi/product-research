@if($role==='admin')
<details><summary>{{ __('shop.inbox.connections') }}</summary>
@foreach(App\ChannelConnection::CHANNELS as $channel)
@php
$meta=in_array($channel,['instagram','whatsapp']);
$connection=App\ChannelConnection::read($s,$channel);
$receive=!empty($connection['secret']) && (!$meta || !empty($connection['verify']));
$send=!empty($connection['token']) && (!$meta || !empty($connection['endpoint']));
unset($connection);
$last=$s->rows('inbox_events')->where('channel',$channel)->max('created_at');
@endphp
<details><summary>{{$names[$channel]}} · {{$receive&&$send?__('shop.inbox.configured'):__('shop.inbox.needs_setup')}}</summary>
<p>{{ __('shop.inbox.last_message', ['time' => $last??__('shop.inbox.no_message_yet')]) }}</p>
@if($receive)<p>{{ __('shop.inbox.webhook_path') }}</p><code dir="ltr">/hooks/{{$channel}}/{{$s->shop}}</code>@endif
<form action="/workspace/connection" method="post" autocomplete="off">@csrf
<input type="hidden" name="channel" value="{{$channel}}">
<label>{{ __('shop.inbox.send_token') }}<input type="password" name="token" autocomplete="new-password" required></label>
<label>{{$meta?'App Secret':__('shop.inbox.webhook_secret')}}<input type="password" name="secret" minlength="16" autocomplete="new-password" required></label>
@if($meta)
<label>{{ __('shop.inbox.verify_secret') }}<input type="password" name="verify" minlength="12" required autocomplete="new-password"></label>
<label>{{$channel==='instagram'?__('shop.inbox.ig_account'):__('shop.inbox.phone_account')}}<input name="account" required inputmode="numeric"></label>
<label>{{ __('shop.inbox.meta_endpoint') }}<input dir="ltr" type="url" name="endpoint" required placeholder="https://graph.facebook.com/v…/…/messages"></label>
@endif
<button>{{ __('shop.inbox.save_connection') }}</button>
</form>
@if($receive||$send)
<form action="/workspace/connection" method="post" onsubmit='return confirm(@js(__('shop.inbox.confirm_disconnect')))'> @csrf
<input type="hidden" name="channel" value="{{$channel}}">
<button name="disconnect" value="1">{{ __('shop.inbox.disconnect') }}</button>
</form>
@endif
</details>
@endforeach</details>
<details><summary>{{ __('shop.chat_order.title') }} · {{ (new App\ChatOrder($s))->configured() ? __('shop.chat_order.configured') : __('shop.chat_order.needs_setup') }}</summary>
<p>{{ __('shop.chat_order.hint') }}</p>
<p>{{ __('shop.chat_order.endpoint_path') }}</p><code dir="ltr">POST /api/chat/orders/{{$s->shop}}</code>
<form action="/workspace/chat-order/settings" method="post" autocomplete="off">@csrf
<label>{{ __('shop.chat_order.secret') }}<input type="password" name="chat_secret" minlength="16" autocomplete="new-password" required></label>
<button>{{ __('shop.chat_order.save') }}</button>
</form>
@if((new App\ChatOrder($s))->configured())
<form action="/workspace/chat-order/settings" method="post" onsubmit='return confirm(@js(__('shop.chat_order.confirm_disconnect')))'>@csrf
<button name="disconnect" value="1">{{ __('shop.chat_order.disconnect') }}</button>
</form>
@endif
</details>
<details><summary>{{ __('shop.inbox.comment_rule') }}</summary>
<form method="post" action="/workspace/comment-rule">@csrf
<label>{{ __('shop.inbox.rule_name') }}<input required name="name" maxlength="60"></label>
<label>{{ __('shop.inbox.keyword') }}<input required name="keyword" maxlength="100"></label>
<label>{{ __('shop.inbox.match_type') }}<select name="match_type"><option value="exact">{{ __('shop.inbox.match_exact') }}</option><option value="contains">{{ __('shop.inbox.match_contains') }}</option></select></label>
<label>{{ __('shop.inbox.media_id') }}<input name="media_id" placeholder="{{ __('shop.inbox.media_all') }}"></label>
<textarea required name="reply_text" maxlength="900" placeholder="{{ __('shop.inbox.direct_text') }}"></textarea>
<button>{{ __('shop.inbox.save_rule') }}</button>
</form>
<small>{{ __('shop.inbox.rule_hint') }}</small>
@foreach($s->rows('ig_rules')->where('kind','keyword')->latest('id')->get() as $rule)
@if(parse_url($rule->link_url??'',PHP_URL_HOST)!=='example.com' && !$rule->follow_gate)
<form method="post" action="/workspace/toggle-rule">@csrf
<input type="hidden" name="id" value="{{$rule->id}}">
<b>{{$rule->name}}</b> · {{$rule->keyword}} · {{$rule->reply_text}}
<button name="active" value="{{$rule->active?0:1}}">{{$rule->active?__('shop.inbox.pause'):__('shop.inbox.activate')}}</button>
</form>
@endif
@endforeach</details>
@endif
<article>@if($role!=='finance')<form method="post" action="/workspace/conversation">@csrf<input list="channels" name="channel_kind" required placeholder="{{ __('shop.inbox.channel_placeholder') }}">
<input name="customer_name" required placeholder="{{ __('shop.inbox.customer_placeholder') }}">
<textarea name="last_message" required placeholder="{{ __('shop.inbox.message_placeholder') }}"></textarea>
<button>{{ __('shop.inbox.save_message') }}</button>
</form>@endif</article>
@forelse($s->rows('conversations')->orderByDesc('unread')->latest('updated_at')->get() as $c)
<article><b>{{$c->customer_name}} · {{$names[$c->channel_kind]??$c->channel_kind}} · {{__('shop.conversation_status')[$c->status]??$c->status}}</b><p>{{$c->last_message}}</p>
@if($c->external_id)
@foreach($s->rows('inbox_events')->where('conversation_id',$c->id)->whereNotNull('attachment')->latest('id')->limit(5)->get() as $photo)
@if($photo->attachment==='failed')<p>{{ __('shop.inbox.photo_failed') }}</p>@else
<a target="_blank" href="/messages/{{$photo->id}}/photo">{{ __('shop.inbox.view_photo', ['time' => $photo->created_at]) }}</a>
@if($role!=='finance' && !$s->rows('payments')->where('receipt_hash',$photo->attachment)->where('status','!=','rejected')->exists())
<form method="post" action="/workspace/attach">@csrf
<input type="hidden" name="event" value="{{$photo->id}}">
<input type="hidden" name="idempotency_key" value="{{Str::uuid()}}">
<select name="id" aria-label="{{ __('shop.inbox.related_order') }}" required><option value="">{{ __('shop.inbox.conversation_order') }}</option>
@foreach($s->rows('orders')->where('conversation_id',$c->id)->whereNotIn('stage',['cancelled','returned'])->get() as $order)
<option value="{{$order->id}}">#{{$order->id}} · {{$order->title}}</option>
@endforeach</select>
<input required name="amount" type="number" min="1" placeholder="{{ __('shop.inbox.receipt_amount') }}">
<button>{{ __('shop.inbox.send_finance') }}</button>
</form>
@endif
@endif
@endforeach
@if($role!=='finance')<form method="post" action="/workspace/automation">@csrf<input type="hidden" name="id" value="{{$c->id}}">
<input type="hidden" name="paused" value="{{$c->automation_paused?0:1}}">
<button>{{$c->automation_paused?__('shop.inbox.resume_bot'):__('shop.inbox.pause_bot')}}</button>
</form>@endif
@foreach($s->rows('inbox_events')->where('conversation_id',$c->id)->latest('id')->skip(1)->take(5)->get() as $message)
<p><small>{{$message->created_at}} · {{$message->body}}</small></p>
@endforeach
@foreach($s->rows('outbox')->where('kind','social')->where('entity_id',$c->id)->latest('id')->limit(4)->get() as $reply)
<p>{{json_decode($reply->payload)->body}} · {{__('shop.outbox_status')[$reply->status]??$reply->status}}</p>
@if($role==='admin' && $reply->status==='failed')
<form method="post" action="/workspace/retry">@csrf
<input type="hidden" name="id" value="{{$reply->id}}"><button>{{ __('shop.inbox.retry_send') }}</button>
</form>
@endif
@endforeach
@if($role!=='finance' && $c->owner_user_id && $c->owner_user_id!==auth()->id() && $members->has($c->owner_user_id))
<p>{{ __('shop.inbox.owner_notice', ['name' => $members[$c->owner_user_id]]) }}</p>
@elseif($role!=='finance')<form method="post" action="/workspace/reply">@csrf<input name="id" type="hidden" value="{{$c->id}}">
<input name="key" type="hidden" value="{{Str::uuid()}}">
<input name="body" required placeholder="{{ __('shop.inbox.operator_reply') }}">
<button>{{ __('shop.inbox.send_reply') }}</button>
</form>@endif
@endif
@if($role!=='finance')<form method="post" action="/workspace/assign">@csrf<input type="hidden" name="id" value="{{$c->id}}">
<select name="owner_user_id">@foreach($members as $id=>$name)<option value="{{$id}}" @selected($id===$c->owner_user_id)>{{$name}}</option>@endforeach</select>
<input name="next_action" required value="{{$c->next_action}}" placeholder="{{ __('shop.common.next_action') }}">
<select name="status"><option value="open">{{ __('shop.conversation_status.open') }}</option><option value="closed" @selected($c->status==='closed')>{{ __('shop.conversation_status.closed') }}</option></select>
<button>{{ __('shop.inbox.assign') }}</button>@if($c->status==='open')<a href="?tab=new&chat={{$c->id}}">{{ __('shop.inbox.create_order') }}</a>@endif</form>@endif</article>
@empty<article>{{ __('shop.inbox.empty') }}</article>@endforelse
