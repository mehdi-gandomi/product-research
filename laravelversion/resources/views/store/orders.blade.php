<section class="ledger">
<form class="filters">
<label>@svg('heroicon-o-magnifying-glass')<input aria-label="{{ __('shop.orders.search_label') }}" name="q" value="{{request('q')}}" placeholder="{{ __('shop.orders.search_placeholder') }}"></label>
<select aria-label="{{ __('shop.orders.stage_label') }}" name="stage"><option value="">{{ __('shop.orders.all_stages') }}</option>@foreach($stages as $key=>$label)<option value="{{$key}}" @selected(request('stage')===$key)>{{$label}}</option>@endforeach</select>
<button>{{ __('shop.common.search') }}</button>@if(request('q')||request('stage'))<a href="?tab=orders">{{ __('shop.orders.clear_filter') }}</a>@endif<a class="export" href="/api/export.csv">@svg('heroicon-o-arrow-down-tray'){{ __('shop.orders.export_csv') }}</a>
</form>
<div class="columns"><span>{{ __('shop.orders.col_title') }}</span><span>{{ __('shop.orders.col_channel') }}</span><span>{{ __('shop.orders.col_status') }}</span><span>{{ __('shop.orders.col_total') }}</span><span>{{ __('shop.orders.col_balance') }}</span></div>
@forelse($orders as $o)
@php $customer=$customers->get($o->customer_id); @endphp
<details class="order" id="order-{{$o->id}}" @if((string)request('q')===(string)$o->id || (string)session('selected')===(string)$o->id) open @endif>
<summary>
<span><b>{{$o->title}}</b><small>{{$customer?->name}} @if($customer) · @endif {{ __('shop.common.order_number') }} {{$fa($o->id)}}</small></span>
<span>{{$names[$o->channel_kind]??$o->channel_kind}}</span>
<span class="status {{$o->stage}}">{{$stages[$o->stage]??$o->stage}}</span>
<span class="money"><i>{{ __('shop.common.total') }} </i>{{$fa($o->amount+$o->shipping_fee)}} {{ __('shop.common.toman') }}</span>
<span class="money"><i>{{ __('shop.common.balance') }} </i>@if($o->balance<0){{ __('shop.common.refund') }} @endif{{$fa(abs($o->balance))}} {{ __('shop.common.toman') }}</span>
@svg('heroicon-o-chevron-left')
</summary><div class="actions">
@if(!in_array($o->stage,['cancelled','returned']))
<a target="_blank" href="{{route('order.label',$o->id)}}">@svg('heroicon-o-printer') {{ __('shop.orders.print_label', ['version' => $o->current_version]) }}</a>
@endif
@foreach($lines->get($o->id,[]) as $line)
<p>{{$line->label}} · {{$fa($line->qty)}} {{ __('shop.common.unit') }} × {{$fa($line->unit_price)}} {{ __('shop.common.toman') }}</p>
@endforeach
@if($o->discount)<p>{{ __('shop.common.discount') }} {{$fa($o->discount)}} {{ __('shop.common.toman') }}</p>@endif
@if($o->return_reason)<p>{{ __('shop.orders.return_reason_prefix', ['reason' => $o->return_reason]) }}</p>@endif
@if($role!=='finance' && in_array($o->stage,['delivered','shipped']))
<details><summary>{{ __('shop.orders.return_title') }}</summary>
<p>{{ __('shop.orders.return_help') }}</p>
<form method="post" action="/workspace/return">@csrf
<input type="hidden" name="id" value="{{$o->id}}">
<label>{{ __('shop.orders.return_reason') }}<input name="reason" required maxlength="400"></label>
<button>{{ __('shop.orders.return_received') }}</button>
</form></details>
@endif
@if($o->next_action||$o->due_at)<strong>{{$o->next_action}} {{$o->due_at}}</strong>@endif
@if($customer || $o->source_text || $o->tracking_code)
<p>{{$customer?->name}} <bdi>{{$customer?->mobile}}</bdi> {{$o->source_text}} @if($o->tracking_code) · {{ __('shop.common.tracking') }} {{$o->tracking_code}} @endif</p>
@endif
@if(preg_match('~^https?://~i',$o->source_url??''))<a href="{{$o->source_url}}" rel="noreferrer">{{ __('shop.orders.source_message') }}</a>@endif
@if($role!=='finance' && !in_array($o->stage,['cancelled','delivered','returned']))
@if($expired->has($o->id))
<form method="post" action="/workspace/renew">@csrf
<input type="hidden" name="id" value="{{$o->id}}">
<strong>{{ __('shop.orders.expired') }}</strong>
<button>{{ __('shop.orders.renew') }}</button>
</form>
@endif
<form method="post" action="/workspace/stage">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<select name="stage" aria-label="{{ __('shop.common.stage') }}">@foreach($stages as $key=>$label)@continue($key==='returned')<option value="{{$key}}" @selected($o->stage===$key)>{{$label}}</option>@endforeach</select>
<input name="next_action" placeholder="{{ __('shop.common.next_action') }}" value="{{$o->next_action}}" maxlength="160">
<input type="date" name="due_at" value="{{$o->due_at}}" aria-label="{{ __('shop.common.due_at') }}">
<input name="tracking_code" placeholder="{{ __('shop.common.tracking') }}" value="{{$o->tracking_code}}">
<button>{{ __('shop.orders.update') }}</button>
</form>
<details><summary>{{ __('shop.orders.revise_title') }}</summary>
<form method="post" action="/workspace/revise">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input name="title" value="{{$o->title}}" required>
<input type="number" name="amount" value="{{$o->amount}}" required>
<button>{{ __('shop.orders.revise_submit') }}</button>
</form></details>
@foreach($proposals->get($o->id,[]) as $v)
<form method="post" action="/workspace/confirm">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input type="hidden" name="version" value="{{$v->version}}">{{json_decode($v->snapshot)->title}} · {{json_decode($v->snapshot)->amount}}<a target="_blank" href="{{URL::temporarySignedRoute('approval',now()->addDay(),['shop'=>$s->shop,'order'=>$o->id,'version'=>$v->version])}}">{{ __('shop.orders.approval_link') }}</a>
<button>{{ __('shop.orders.confirm_customer', ['version' => $v->version]) }}</button>
</form>
@endforeach
@endif
@foreach(['payment'=>__('shop.orders.payment'),'refund'=>__('shop.orders.refund')] as $method=>$text)
@continue(($method==='payment'&&($role==='finance'||$o->balance<=0))||($method==='refund'&&($role==='sales'||(in_array($o->stage,['cancelled','returned'])?0:$o->amount+$o->shipping_fee)<=$o->balance)))
@if($method==='refund')<details><summary>{{ __('shop.orders.refund_title') }}</summary>@endif
<form method="post" enctype="multipart/form-data" action="/workspace/{{$method}}">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<input type="hidden" name="idempotency_key" value="{{Str::uuid()}}">
<input name="amount" type="number" min="1" placeholder="{{ __('shop.common.amount') }} ({{ __('shop.common.toman') }})" required>
<input name="receipt_hash" placeholder="{{ __('shop.orders.receipt_ref') }}" @required($method==='refund')>@if($method==='payment')<label>{{ __('shop.orders.receipt_image') }}<input name="proof" type="file" accept="image/png,image/jpeg,application/pdf"></label>@endif<button>{{$text}}</button>
</form>@if($method==='refund')</details>@endif
@endforeach
@foreach($payments->get($o->id,[]) as $pay)<p>@if(str_starts_with($pay->receipt_hash??'','file-'))<a href="/receipts/{{$pay->id}}">{{ __('shop.orders.download_receipt') }}</a>@else {{$pay->receipt_hash}} @endif · {{number_format($pay->amount)}} · {{__('shop.payment_status')[$pay->status]??$pay->status}}</p>@endforeach
</div></details>
@empty <article>{{ __('shop.orders.not_found') }} <a href="?tab=new">{{ __('shop.orders.register') }}</a>
</article>@endforelse</section>
@if($orders->previousPageUrl())<a href="{{$orders->previousPageUrl()}}">{{ __('shop.common.previous') }}</a>@endif
@if($orders->nextPageUrl())<a href="{{$orders->nextPageUrl()}}">{{ __('shop.common.next') }}</a>@endif
