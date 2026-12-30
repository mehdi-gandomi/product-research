<section class="board-wrap">
<p class="board-hint">{{ __('shop.board.hint') }} · {{ __('shop.board.open_count', ['count' => $fa($boardOrders->count())]) }}</p>
<div class="board">
@foreach(App\Models\Order::OPEN_STAGES as $stage)
@php $column=$boardOrders->where('stage',$stage); @endphp
<section class="board-column" aria-label="{{ $stages[$stage] }}">
<h2><span class="status {{$stage}}">{{$stages[$stage]}}</span><small>{{$fa($column->count())}}</small></h2>
@forelse($column as $o)
@php
$customer=$boardCustomers->get($o->customer_id);
$overdue=$o->due_at && $o->due_at < today()->toDateString();
$dueToday=$o->due_at === today()->toDateString();
@endphp
<article class="board-card @if($overdue) is-overdue @endif">
<a href="?q={{$o->id}}"><b>{{$o->title}}</b></a>
<small>{{$customer?->name}} @if($customer) · @endif {{ __('shop.common.order_number') }} {{$fa($o->id)}} · {{$names[$o->channel_kind]??$o->channel_kind}}</small>
<span class="money">{{ __('shop.common.balance') }} {{$fa(abs($o->balance))}} {{ __('shop.common.toman') }}</span>
@if($o->next_action)<span class="next-action">@svg('heroicon-o-arrow-left-circle'){{$o->next_action}}</span>
@else<span class="badge-overdue">{{ __('shop.board.missing_next_action') }}</span>@endif
@if($o->due_at)<small>{{ __('shop.common.due_at') }}: {{$o->due_at}}
@if($overdue)<span class="badge-overdue">{{ __('shop.board.overdue') }}</span>@elseif($dueToday)<span class="badge-today">{{ __('shop.board.due_today') }}</span>@endif</small>@endif
@if($role!=='finance')
<form method="post" action="/workspace/stage">@csrf<input type="hidden" name="id" value="{{$o->id}}">
<select name="stage" aria-label="{{ __('shop.common.stage') }}">@foreach($stages as $key=>$label)@continue($key==='returned')<option value="{{$key}}" @selected($o->stage===$key)>{{$label}}</option>@endforeach</select>
<input name="next_action" placeholder="{{ __('shop.common.next_action') }}" value="{{$o->next_action}}" maxlength="160">
<input type="date" name="due_at" value="{{$o->due_at}}" aria-label="{{ __('shop.common.due_at') }}">
<button>{{ __('shop.board.move') }}</button>
</form>
@endif
</article>
@empty<p class="board-empty">{{ __('shop.board.empty_column') }}</p>@endforelse
</section>
@endforeach
</div>
<p class="board-closed">{{ __('shop.board.closed_summary', ['delivered' => $fa($closedCounts['delivered'] ?? 0), 'cancelled' => $fa($closedCounts['cancelled'] ?? 0), 'returned' => $fa($closedCounts['returned'] ?? 0)]) }}</p>
</section>
