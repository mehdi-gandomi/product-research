<article>
<h2>{{ __('shop.team.shop') }}</h2>
@if($role==='admin')
<form method="post" action="/workspace/shop">@csrf
<label>{{ __('shop.team.shop_name') }}<input name="name" value="{{DB::table('shops')->where('id',$s->shop)->value('name')}}" required maxlength="100"></label>
<button>{{ __('shop.team.save_name') }}</button></form>
@endif
<h2>{{ __('shop.team.members') }}</h2>
@foreach($s->rows('users')->select('name','role')->get() as $member)
<p>{{$member->name}} · {{__('shop.roles')[$member->role]??$member->role}}</p>
@endforeach
@if($role==='admin')<form method="post" action="/workspace/team">@csrf<input name="name" placeholder="{{ __('shop.common.name') }}" required>
<input type="email" name="email" required placeholder="{{ __('shop.common.email') }}">
<input type="password" name="password" minlength="12" required placeholder="{{ __('shop.common.password') }}">
<select name="role"><option value="sales">{{ __('shop.roles.sales') }}</option><option value="finance">{{ __('shop.roles.finance') }}</option><option value="admin">{{ __('shop.roles.admin') }}</option></select>
<button>{{ __('shop.team.add_member') }}</button>
</form>@endif</article>
