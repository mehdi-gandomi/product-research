@if($role==='admin')
<details><summary>ورود گروهی و لینک مشتری</summary>
<a href="{{URL::temporarySignedRoute('buy',now()->addDays(7),['shop'=>$s->shop])}}" target="_blank">فرم سفارش مشتری با اعتبار ۷ روز</a>
<p>فایل Excel با پسوند XLSX یا CSV با کدگذاری UTF-8، حداکثر هزار ردیف و مبالغ تومان</p>
<p>کالا <code dir="ltr">sku,name,price,stock</code></p>
<p>سفارش ووکامرس <code dir="ltr">order_id,title,amount,name,mobile</code></p>
<form action="/imports" method="post" enctype="multipart/form-data">@csrf<select name="type"><option value="catalog">کالا</option><option value="woocommerce">سفارش ووکامرس</option></select>
<input name="csv" accept=".csv,.xlsx" type="file" required>
<button>ورود فایل</button>
</form></details>
@endif
<article>@if($role!=='finance')<form method="post" action="/workspace/product">@csrf<input name="name" required placeholder="کالا">
<input name="sku" placeholder="کد کالا">
<input name="price" type="number" required placeholder="قیمت">
<input name="stock" type="number" required placeholder="موجودی">
<button>افزودن کالا</button>
</form>@endif
@if($role!=='finance' && count($products))
<details><summary>افزودن تنوع کالا</summary>
<form method="post" action="/workspace/variant">@csrf
<label>کالا<select name="product_id" required>@foreach($products as $item)<option value="{{$item->id}}">{{$item->name}}</option>@endforeach</select></label>
<label>رنگ یا اندازه<input name="label" required></label>
<label>قیمت (تومان)<input type="number" min="1" name="price" required></label>
<label>موجودی این تنوع<input type="number" min="0" name="stock" required></label>
<button>ذخیره</button></form>
<small>موجودی کل کالا سقف فروش همهٔ تنوع‌هاست.</small></details>
@endif
@foreach($products as $p)<p>{{$p->name}} · {{$p->sku}} · {{number_format($p->price)}} تومان · موجودی {{$p->stock}} · رزرو {{$s->rows('reservations')->where('product_id',$p->id)->where('status','active')->sum('qty')}}</p>
@foreach($variants->get($p->id,[]) as $variant)
<small>{{$variant->label}} · {{$fa($variant->price??$p->price)}} تومان · موجودی {{$variant->stock}}</small>
@endforeach
@endforeach</article>
<article>@if($role!=='finance')<form method="post" action="/workspace/capacity">@csrf<input name="stage" required placeholder="مرحله">
<input name="day" type="date" required>
<input name="capacity" required type="number" placeholder="ظرفیت روز">
<button>ذخیره ظرفیت</button>
</form>@endif
@foreach($slots as $slot)<p>{{$slot->stage}} · {{$slot->day}} · {{$slot->capacity}}</p>@endforeach</article>
