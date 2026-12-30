@forelse($s->rows('payments')->where('status','pending_review')->get() as $p)
<article>
<form method="post" action="/workspace/review">@csrf<input type="hidden" name="id" value="{{$p->id}}"><a href="?q={{$p->order_id}}">سفارش {{$p->order_id}}</a> · {{number_format($p->amount)}} · @if(str_starts_with($p->receipt_hash??'','file-'))<a href="/receipts/{{$p->id}}">دریافت رسید</a>@else {{$p->receipt_hash}} @endif @if($role!=='sales')<button name="decision" value="approved">تأیید</button>
<button name="decision" value="rejected">رد</button>@endif</form>
</article>
@empty<article>رسیدی در انتظار بررسی نیست.</article>@endforelse
