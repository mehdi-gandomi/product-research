<section class="daily-report">
<h2>{{ __('shop.daily.title') }} · {{$daily['date']}}</h2>
<div class="daily-cards">
<article><small>{{ __('shop.daily.today_orders') }}</small><b>{{$fa($daily['today_count'])}}</b></article>
<article><small>{{ __('shop.daily.today_sales') }}</small><b>{{$fa($daily['today_sales'])}}</b></article>
<article><small>{{ __('shop.daily.today_payments') }}</small><b>{{$fa($daily['today_payments'])}}</b></article>
<article><small>{{ __('shop.daily.outstanding') }}</small><b>{{$fa($daily['outstanding_total'])}}</b><small>{{ __('shop.daily.outstanding_count') }}: {{$fa($daily['outstanding_count'])}}</small></article>
<article><small>{{ __('shop.daily.overdue') }}</small><b>{{$fa($daily['overdue']->count())}}</b></article>
<article><small>{{ __('shop.daily.pending_receipts') }}</small><b>{{$fa($daily['pending_receipts'])}}</b></article>
</div>
<p class="daily-actions">
<a class="export" href="{{ route('reports.daily.csv') }}">@svg('heroicon-o-arrow-down-tray'){{ __('shop.daily.download_csv') }}</a>
<a class="export" href="{{ route('reports.daily.xlsx') }}">@svg('heroicon-o-table-cells'){{ __('shop.daily.download_excel') }}</a>
<a href="/api/export.csv">{{ __('shop.reports.download_orders') }}</a>
</p>
@if($daily['overdue']->isNotEmpty())
<h3>{{ __('shop.daily.overdue') }}</h3>
@foreach($daily['overdue'] as $due)
<article class="is-overdue"><a href="?q={{$due->id}}">#{{$due->id}} · {{$due->title}}</a>
· {{ __('shop.reports.due', ['date' => $due->due_at]) }}@if($due->next_action) · {{$due->next_action}}@endif
· {{ __('shop.reports.balance_amount', ['amount' => $fa($due->balance)]) }}</article>
@endforeach
@endif
</section>
@foreach(App\Models\Order::ledger($s->shop)->whereNotIn('stage',['cancelled','returned'])->get()->groupBy('channel_kind') as $channel=>$group)
<article>{{ __('shop.reports.channel_line', ['channel' => $names[$channel]??$channel, 'count' => $group->count(), 'sales' => number_format($group->sum('amount')), 'balance' => number_format($group->sum('balance'))]) }}</article>
@endforeach
<h3>{{ __('shop.reports.owner_performance') }}</h3>
@foreach($s->rows('orders')->whereNotIn('stage',['cancelled','returned'])->selectRaw('owner_user_id,count(*) as total,sum(amount) as sales')->groupBy('owner_user_id')->get() as $row)
<article>{{ __('shop.reports.owner_line', ['name' => $members[$row->owner_user_id]??__('shop.reports.no_owner'), 'count' => $row->total, 'sales' => number_format($row->sales)]) }}</article>
@endforeach
<h3>{{ __('shop.reports.open_followups') }}</h3>
@forelse(App\Models\Order::followUps($s->shop)->get() as $due)
<article>
<a href="?q={{$due->id}}">#{{$due->id}} · {{$due->title}}</a>
@if($due->pending_count)<a href="?tab=finance">{{ __('shop.reports.review_receipts', ['count' => $fa($due->pending_count)]) }}</a>@endif
@if($due->balance<0)<strong>{{ __('shop.reports.refund_amount', ['amount' => $fa(abs($due->balance))]) }}</strong>
@elseif($due->balance>0){{ __('shop.reports.balance_amount', ['amount' => $fa($due->balance)]) }}@endif
@if($due->due_at) · {{ __('shop.reports.due', ['date' => $due->due_at]) }}@endif
@if($due->next_action) · {{$due->next_action}}@endif
</article>
@empty <p>{{ __('shop.reports.empty_followups') }}</p>@endforelse
