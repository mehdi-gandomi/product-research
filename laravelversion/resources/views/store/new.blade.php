@php
$chat=$s->rows('conversations')->find(request('chat'));
@endphp
<article>
<form class="create" method="post" action="/workspace/order">@csrf
<input type="hidden" name="external_id" value="{{old('external_id',Str::uuid())}}">
<input type="hidden" name="conversation_id" value="{{$chat?->id}}">
<textarea name="source_text" placeholder="{{ __('shop.new_order.source_placeholder') }}" rows="4">{{old('source_text',$chat?->last_message)}}</textarea>
<div class="draft">
<small>{{ __('shop.new_order.paste_hint') }}</small>
<label>{{ __('shop.new_order.voice_label') }}<input id="voice" type="file" accept="audio/*"></label>
<button type="button" id="analyze">{{ __('shop.new_order.analyze') }}</button>
<small aria-live="polite" id="feedback"></small>
</div>
<label>{{ __('shop.new_order.channel') }}<input required name="channel_kind" list="channels" value="{{old('channel_kind',$chat?->channel_kind)}}"></label>
<label>{{ __('shop.new_order.customer_name') }}<input name="name" value="{{old('name',$chat?->customer_name)}}"></label>
<label>{{ __('shop.common.mobile') }}<input type="tel" inputmode="tel" name="mobile" value="{{old('mobile')}}" placeholder="09xxxxxxxxx"></label>
<label>{{ __('shop.new_order.source_url') }}<input name="source_url" type="url" value="{{old('source_url')}}"></label>
<input type="hidden" name="qty" value="1">
<fieldset class="cart">
<legend>{{ __('shop.new_order.items') }}</legend>
<div id="lines"></div>
@if(count($products))<button type="button" id="addLine">{{ __('shop.new_order.add_item') }}</button>
@else<small>{{ __('shop.new_order.manual_hint') }}</small><a href="?tab=inventory">{{ __('shop.new_order.first_product') }}</a>@endif
<template id="lineTemplate">
<div class="cart-line">
<label>{{ __('shop.new_order.product_variant') }}
<select class="choice" required>
<option value="">{{ __('shop.new_order.choose') }}</option>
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
<label>{{ __('shop.common.qty') }}<input class="quantity" type="number" min="1" max="100000" value="1" required></label>
<output></output>
<button type="button" class="remove">{{ __('shop.common.delete') }}</button>
</div>
</template>
</fieldset>
<label id="discountField" hidden>{{ __('shop.new_order.discount_total') }}<input type="number" name="discount" value="{{old('discount',0)}}" min="0"></label>
<label>{{ __('shop.common.title') }}<input required name="title" value="{{old('title')}}"></label>
<label>{{ __('shop.new_order.amount_total') }}<input type="number" name="amount" min="1" required value="{{old('amount')}}"></label>
<label>{{ __('shop.new_order.shipping') }}<input type="number" name="shipping_fee" min="0" value="{{old('shipping_fee',0)}}"></label>
<label>{{ __('shop.common.next_action') }}<input name="next_action" maxlength="160" value="{{old('next_action')}}" placeholder="{{ __('shop.next_actions.new') }}"></label>
<label>{{ __('shop.new_order.due') }}<input type="date" name="due_at" value="{{old('due_at')}}"></label>
<label>{{ __('shop.new_order.capacity') }}<select name="slot"><option value="">{{ __('shop.new_order.no_slot') }}</option>@foreach($slots as $slot)<option value="{{$slot->id}}" @selected(old('slot')==$slot->id)>{{$slot->stage}} · {{$slot->day}}</option>@endforeach</select></label>
<output aria-live="polite" id="total"></output>
<button>{{ __('shop.new_order.submit') }}</button>
</form><small>{{ __('shop.new_order.reserve_hint') }}</small>
</article>
<script>
const draftText=@js([
 'total'=>__('shop.new_order.total_with_shipping'),'extra'=>__('shop.new_order.extra_items'),
 'need'=>__('shop.new_order.need_text_or_audio'),'processing'=>__('shop.new_order.processing'),
 'failed'=>__('shop.new_order.processing_failed'),'voiceCheck'=>__('shop.new_order.voice_check'),
 'modelDone'=>__('shop.new_order.model_done'),'simpleDone'=>__('shop.new_order.simple_done'),
 'review'=>__('shop.new_order.review_before'),'toman'=>__('shop.common.toman'),
 'channels'=>__('shop.channels'),
]);
const fields=document.forms[0].elements;
function showTotal(){
 const sum=Number(fields.amount.value)+Number(fields.shipping_fee.value);
 document.getElementById('total').textContent=draftText.total.replace(':amount',sum.toLocaleString('fa-IR'));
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
  line.querySelector('output').textContent=subtotal.toLocaleString('fa-IR')+' '+draftText.toman;
  if(option?.value)titles.push(option.text);
 });
 const automatic=lines.children.length>0;
 fields.amount.readOnly=automatic;
 discountField.hidden=!automatic;
 if(!automatic)fields.discount.value=0;
 fields.amount.value=automatic?gross-Number(fields.discount.value):'';
 if(!fields.title.value||fields.title.value===suggestedTitle){
  suggestedTitle=titles.length>1?draftText.extra.replace(':title',titles[0]).replace(':count',(titles.length-1).toLocaleString('fa-IR')):titles[0]||'';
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
 if(!audio&&!fields.source_text.value.trim()){feedback.textContent=draftText.need;return;}
 analyze.disabled=true;
 feedback.textContent=draftText.processing;
 try{
  const response=await fetch('/api/orders/analyze',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':fields._token.value},body});
  const draft=await response.json();
  if(!response.ok)throw new Error(draft.message||draftText.failed);
  fields.source_text.value=draft.text;
  for(const key of ['title','name','mobile','amount','source_url']){
   if(audio && ['amount','mobile'].includes(key))continue;
   if(!fields[key].value&&draft[key])fields[key].value=draft[key];
  }
  if(!audio&&draft.channel_kind&&!fields.channel_kind.value){
   fields.channel_kind.value=draftText.channels[draft.channel_kind]||draft.channel_kind;
  }
  if(!audio&&draft.product_id&&lines.children.length===0&&document.getElementById('addLine')){
   addLine({product_id:draft.product_id,qty:draft.qty||1});
  }else if(!audio&&draft.qty&&lines.children.length===0){
   fields.qty.value=draft.qty;
  }
  document.getElementById('voice').value='';
  if(audio){
   feedback.textContent=draftText.voiceCheck;
   return;
  }
  showTotal();
  feedback.textContent=(draft.model?draftText.modelDone:draftText.simpleDone)+draftText.review;
 }catch(error){feedback.textContent=error.message}
 finally{analyze.disabled=false}
};
</script>
