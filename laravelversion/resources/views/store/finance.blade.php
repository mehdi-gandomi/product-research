@forelse($s->rows('payments')->where('status','pending_review')->get() as $p)
<article>
<form method="post" action="/workspace/review">@csrf<input type="hidden" name="id" value="{{$p->id}}"><a href="?q={{$p->order_id}}">{{ __('shop.finance.order', ['id' => $p->order_id]) }}</a> · {{number_format($p->amount)}} · @if(str_starts_with($p->receipt_hash??'','file-'))<a href="/receipts/{{$p->id}}">{{ __('shop.orders.download_receipt') }}</a>@else {{$p->receipt_hash}} @endif @if($role!=='sales')<button name="decision" value="approved">{{ __('shop.finance.approve') }}</button>
<button name="decision" value="rejected">{{ __('shop.finance.reject') }}</button>@endif</form>
</article>
@empty<article>{{ __('shop.finance.empty') }}</article>@endforelse
