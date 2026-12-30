@php
$chat=$s->rows('conversations')->find(request('chat'));
@endphp
<article>
<form class="create" method="post" action="/workspace/order">@csrf
<input type="hidden" name="external_id" value="{{old('external_id',Str::uuid())}}">
<input type="hidden" name="conversation_id" value="{{$chat?->id}}">
<textarea name="source_text" placeholder="متن پیام مشتری" rows="4">{{old('source_text',$chat?->last_message)}}</textarea>
<div class="draft">
<label>صدای مشتری، حداکثر دو دقیقه<input id="voice" type="file" accept="audio/*"></label>
<button type="button" id="analyze">تحلیل متن یا صدا</button>
<small aria-live="polite" id="feedback"></small>
</div>
<label>کانال دلخواه<input required name="channel_kind" list="channels" value="{{old('channel_kind',$chat?->channel_kind)}}"></label>
<label>نام مشتری<input name="name" value="{{old('name',$chat?->customer_name)}}"></label>
<label>موبایل<input type="tel" inputmode="tel" name="mobile" value="{{old('mobile')}}" placeholder="09xxxxxxxxx"></label>
<label>پیوند پیام<input name="source_url" type="url" value="{{old('source_url')}}"></label>
<input type="hidden" name="qty" value="1">
<fieldset class="cart">
<legend>اقلام سفارش</legend>
<div id="lines"></div>
@if(count($products))<button type="button" id="addLine">افزودن کالا</button>
@else<small>برای سفارش دستی عنوان و مبلغ را وارد کنید.</small><a href="?tab=inventory">ثبت اولین کالا</a>@endif
<template id="lineTemplate">
<div class="cart-line">
<label>کالا و تنوع
<select class="choice" required>
<option value="">انتخاب کنید</option>
@foreach($products as $p)
<option value="p{{$p->id}}" data-product="{{$p->id}}" data-price="{{$p->price}}">{{$p->name}}</option>
@foreach($variants->get($p->id,[]) as $variant)
<option value="v{{$variant->id}}" data-product="{{$p->id}}" data-variant="{{$variant->id}}" data-price="{{$variant->price??$p->price}}">{{$p->name}} · {{$variant->label}}</option>
@endforeach
@endforeach
</select>
</label>
<input type="hidden" class="product">
<input type="hidden" class="variant">
<label>تعداد<input class="quantity" type="number" min="1" max="100000" value="1" required></label>
<output></output>
<button type="button" class="remove">حذف</button>
</div>
</template>
</fieldset>
<label id="discountField" hidden>تخفیف کل (تومان)<input type="number" name="discount" value="{{old('discount',0)}}" min="0"></label>
<label>عنوان<input required name="title" value="{{old('title')}}"></label>
<label>مبلغ کل کالا (تومان)<input type="number" name="amount" min="1" required value="{{old('amount')}}"></label>
<label>کرایه (تومان)<input type="number" name="shipping_fee" min="0" value="{{old('shipping_fee',0)}}"></label>
<label>موعد<input type="date" name="due_at" value="{{old('due_at')}}"></label>
<label>ظرفیت<select name="slot"><option value="">بدون نوبت</option>@foreach($slots as $slot)<option value="{{$slot->id}}" @selected(old('slot')==$slot->id)>{{$slot->stage}} · {{$slot->day}}</option>@endforeach</select></label>
<output aria-live="polite" id="total"></output>
<button>ثبت سفارش</button>
</form><small>مهلت رزرو اولیه دو ساعت است. تأیید سفارش رزرو را قطعی می‌کند.</small>
</article>
<script>
const fields=document.forms[0].elements;
function showTotal(){
 const sum=Number(fields.amount.value)+Number(fields.shipping_fee.value);
 document.getElementById('total').textContent='جمع با ارسال · '+sum.toLocaleString('fa-IR')+' تومان';
}
showTotal();
fields.amount.oninput=fields.shipping_fee.oninput=showTotal;
const lines=document.getElementById('lines');
const discountField=document.getElementById('discountField');
let suggestedTitle='';
function calculate(){
 let gross=0;
 const titles=[];
 Array.from(lines.children).forEach((line,index)=>{
  const option=line.querySelector('select').selectedOptions[0];
  const quantity=line.querySelector('.quantity');
  const prefix='items['+index+']';
  quantity.name=prefix+'[qty]';
  for(const key of ['product','variant']){
   const input=line.querySelector('.'+key);
   input.name=prefix+'['+key+'_id]';
   input.value=option?.dataset[key]||'';
  }
  const subtotal=Number(option?.dataset.price||0)*Number(quantity.value);
  gross+=subtotal;
  line.querySelector('output').textContent=subtotal.toLocaleString('fa-IR')+' تومان';
  if(option?.value)titles.push(option.text);
 });
 const automatic=lines.children.length>0;
 fields.amount.readOnly=automatic;
 discountField.hidden=!automatic;
 if(!automatic)fields.discount.value=0;
 fields.amount.value=automatic?gross-Number(fields.discount.value):'';
 if(!fields.title.value||fields.title.value===suggestedTitle){
  suggestedTitle=titles.length>1?titles[0]+' و '+(titles.length-1).toLocaleString('fa-IR')+' قلم دیگر':titles[0]||'';
  fields.title.value=suggestedTitle;
 }
 showTotal();
}
function addLine(item={}){
 const line=document.getElementById('lineTemplate').content.firstElementChild.cloneNode(true);
 if(item.product_id)line.querySelector('select').value=item.variant_id?'v'+item.variant_id:'p'+item.product_id;
 line.querySelector('.quantity').value=item.qty||1;
 line.querySelector('.remove').onclick=()=>{line.remove();calculate()};
 lines.append(line);
 calculate();
}
document.getElementById('addLine')?.addEventListener('click',()=>addLine());
lines.oninput=calculate;
fields.discount.oninput=calculate;
const previousItems={{Illuminate\Support\Js::from(old('items',[]))}};
if(Array.isArray(previousItems))previousItems.forEach(addLine);
const analyze=document.getElementById('analyze');
analyze.onclick=async()=>{
 const feedback=document.getElementById('feedback');
 const audio=document.getElementById('voice').files[0];
 const body=new FormData();
 body.append('text',fields.source_text.value);
 if(audio) body.append('audio',audio);
 if(!audio&&!fields.source_text.value.trim()){feedback.textContent='متن یا فایل صوتی وارد کنید.';return;}
 analyze.disabled=true;
 feedback.textContent='در حال پردازش…';
 try{
  const response=await fetch('/api/orders/analyze',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':fields._token.value},body});
  const draft=await response.json();
  if(!response.ok)throw new Error(draft.message||'پردازش انجام نشد.');
  fields.source_text.value=draft.text;
  for(const key of ['title','name','mobile','amount','source_url']){
   if(audio && ['amount','mobile'].includes(key))continue;
   if(!fields[key].value&&draft[key])fields[key].value=draft[key];
  }
  document.getElementById('voice').value='';
  if(audio){
   feedback.textContent='متن صوت را با صدای اصلی تطبیق دهید و مبلغ و موبایل را دستی وارد کنید.';
   return;
  }
  showTotal();
  feedback.textContent=(draft.model?'تحلیل مدل انجام شد. ':'استخراج ساده انجام شد. ')+'پیش از ثبت، اطلاعات را بررسی کنید.';
 }catch(error){feedback.textContent=error.message}
 finally{analyze.disabled=false}
};
</script>
