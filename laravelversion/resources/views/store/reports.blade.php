@foreach(App\Models\Order::ledger($s->shop)->whereNotIn('stage',['cancelled','returned'])->get()->groupBy('channel_kind') as $channel=>$group)
<article>{{$names[$channel]??$channel}} · {{$group->count()}} سفارش · فروش {{number_format($group->sum('amount'))}} · مانده {{number_format($group->sum('balance'))}}</article>
@endforeach
<h3>عملکرد مسئول سفارش</h3>
@foreach($s->rows('orders')->whereNotIn('stage',['cancelled','returned'])->selectRaw('owner_user_id,count(*) as total,sum(amount) as sales')->groupBy('owner_user_id')->get() as $row)
<article>{{$members[$row->owner_user_id]??'بدون مسئول'}} · {{$row->total}} سفارش · {{number_format($row->sales)}} تومان</article>
@endforeach
<h3>پیگیری‌های باز</h3>
@forelse(App\Models\Order::followUps($s->shop)->get() as $due)
<article>
<a href="?q={{$due->id}}">#{{$due->id}} · {{$due->title}}</a>
@if($due->pending_count)<a href="?tab=finance">بررسی {{$fa($due->pending_count)}} رسید</a>@endif
@if($due->balance<0)<strong>عودت {{$fa(abs($due->balance))}} تومان</strong>
@elseif($due->balance>0)مانده {{$fa($due->balance)}} تومان@endif
@if($due->due_at) · موعد {{$due->due_at}}@endif
@if($due->next_action) · {{$due->next_action}}@endif
</article>
@empty <p>پیگیری بازی وجود ندارد.</p>@endforelse
<a href="/api/export.csv">دانلود سفارش‌ها</a>
