<article>
<h2>فروشگاه</h2>
@if($role==='admin')
<form method="post" action="/workspace/shop">@csrf
<label>نام فروشگاه<input name="name" value="{{DB::table('shops')->where('id',$s->shop)->value('name')}}" required maxlength="100"></label>
<button>ذخیره نام</button></form>
@endif
<h2>اعضای تیم</h2>
@foreach($s->rows('users')->select('name','role')->get() as $member)
<p>{{$member->name}} · {{['sales'=>'فروش','admin'=>'مدیر','finance'=>'مالی'][$member->role]??$member->role}}</p>
@endforeach
@if($role==='admin')<form method="post" action="/workspace/team">@csrf<input name="name" placeholder="نام" required>
<input type="email" name="email" required placeholder="ایمیل">
<input type="password" name="password" minlength="12" required placeholder="رمز ورود">
<select name="role"><option value="sales">فروش</option><option value="finance">مالی</option><option value="admin">مدیر</option></select>
<button>افزودن عضو</button>
</form>@endif</article>
