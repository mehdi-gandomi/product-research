@if($role==='admin')
<details><summary>{{ __('shop.inventory.bulk_import') }}</summary>
<a href="{{URL::temporarySignedRoute('buy',now()->addDays(7),['shop'=>$s->shop])}}" target="_blank">{{ __('shop.inventory.customer_form_link') }}</a>
<p>{{ __('shop.inventory.file_help') }}</p>
<p>{{ __('shop.inventory.catalog_label') }} <code dir="ltr">sku,name,price,stock</code></p>
<p>{{ __('shop.inventory.woo_label') }} <code dir="ltr">order_id,title,amount,name,mobile</code></p>
<form action="/imports" method="post" enctype="multipart/form-data">@csrf<select name="type"><option value="catalog">{{ __('shop.inventory.catalog_label') }}</option><option value="woocommerce">{{ __('shop.inventory.woo_label') }}</option></select>
<input name="csv" accept=".csv,.xlsx" type="file" required>
<button>{{ __('shop.inventory.import_file') }}</button>
</form></details>
@endif
<article>@if($role!=='finance')<form method="post" action="/workspace/product">@csrf<input name="name" required placeholder="{{ __('shop.inventory.product_placeholder') }}">
<input name="sku" placeholder="{{ __('shop.inventory.sku_placeholder') }}">
<input name="price" type="number" required placeholder="{{ __('shop.inventory.price_placeholder') }}">
<input name="stock" type="number" required placeholder="{{ __('shop.inventory.stock_placeholder') }}">
<button>{{ __('shop.inventory.add_product') }}</button>
</form>@endif
@if($role!=='finance' && count($products))
<details><summary>{{ __('shop.inventory.add_variant') }}</summary>
<form method="post" action="/workspace/variant">@csrf
<label>{{ __('shop.inventory.catalog_label') }}<select name="product_id" required>@foreach($products as $item)<option value="{{$item->id}}">{{$item->name}}</option>@endforeach</select></label>
<label>{{ __('shop.inventory.variant_label') }}<input name="label" required></label>
<label>{{ __('shop.inventory.variant_price') }}<input type="number" min="1" name="price" required></label>
<label>{{ __('shop.inventory.variant_stock') }}<input type="number" min="0" name="stock" required></label>
<button>{{ __('shop.common.save') }}</button></form>
<small>{{ __('shop.inventory.variant_hint') }}</small></details>
@endif
@foreach($products as $p)<p>{{$p->name}} · {{$p->sku}} · {{number_format($p->price)}} {{ __('shop.common.toman') }} · {{ __('shop.common.stock') }} {{$p->stock}} · {{ __('shop.inventory.reserved') }} {{$s->rows('reservations')->where('product_id',$p->id)->where('status','active')->sum('qty')}}</p>
@foreach($variants->get($p->id,[]) as $variant)
<small>{{$variant->label}} · {{$fa($variant->price??$p->price)}} {{ __('shop.common.toman') }} · {{ __('shop.common.stock') }} {{$variant->stock}}</small>
@endforeach
@endforeach</article>
<article>@if($role!=='finance')<form method="post" action="/workspace/capacity">@csrf<input name="stage" required placeholder="{{ __('shop.inventory.stage_placeholder') }}">
<input name="day" type="date" required>
<input name="capacity" required type="number" placeholder="{{ __('shop.inventory.capacity_placeholder') }}">
<button>{{ __('shop.inventory.save_capacity') }}</button>
</form>@endif
@foreach($slots as $slot)<p>{{$slot->stage}} · {{$slot->day}} · {{$slot->capacity}}</p>@endforeach</article>
