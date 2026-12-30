@php $enabled = $direct->enabled(); $canEdit = in_array($role, ['admin', 'sales']); @endphp
<article>
  <h2>{{ __('shop.direct.title') }}</h2>
  <p>{{ __('shop.direct.subtitle') }}</p>
  <p><strong>{{ $enabled ? __('shop.direct.module_on') : __('shop.direct.module_off') }}</strong></p>
  <p><small>{{ __('shop.direct.toggle_hint') }}</small></p>
  @if($role === 'admin')
  <form method="post" action="{{ route('direct.toggle') }}">@csrf
    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
    <button>{{ $enabled ? __('shop.direct.disable') : __('shop.direct.enable') }}</button>
  </form>
  @endif
</article>

@if($enabled)
<article>
  <h2>{{ __('shop.direct.stats_title') }}</h2>
  <div class="daily-cards">
    <article><span>{{ __('shop.direct.stats_comments') }}</span><b>{{ $fa($directStats['comments']) }}</b></article>
    <article><span>{{ __('shop.direct.stats_dms') }}</span><b>{{ $fa($directStats['dms']) }}</b></article>
    <article><span>{{ __('shop.direct.stats_orders') }}</span><b>{{ $fa($directStats['orders']) }}</b></article>
    <article><span>{{ __('shop.direct.stats_conversion') }}</span><b>{{ $directStats['conversion'] === null ? __('shop.direct.stats_no_conversion') : $fa($directStats['conversion']).'٪' }}</b></article>
    <article><span>{{ __('shop.direct.stats_humans') }}</span><b>{{ $fa($directStats['humans']) }}</b></article>
  </div>
  @if($directStats['comments'] === 0 && $directStats['orders'] === 0)
  <p><small>{{ __('shop.direct.stats_empty') }}</small></p>
  @endif
  @if($directStats['by_rule']->isNotEmpty())
  <h3>{{ __('shop.direct.stats_by_rule') }}</h3>
  @foreach($directStats['by_rule'] as $row)
  <p><strong>{{ $row['rule']->name }}</strong> ·
    {{ __('shop.direct.stats_line', ['comments' => $fa($row['comments']), 'dms' => $fa($row['dms']), 'orders' => $fa($row['orders']), 'conversion' => $row['conversion'] === null ? __('shop.direct.stats_no_conversion') : $fa($row['conversion'])]) }}</p>
  @endforeach
  @endif
  @if($directStats['by_media']->isNotEmpty())
  <h3>{{ __('shop.direct.stats_by_media') }}</h3>
  @foreach($directStats['by_media'] as $row)
  <p><strong dir="ltr">{{ $row['media_id'] }}</strong> ·
    {{ __('shop.direct.stats_line', ['comments' => $fa($row['comments']), 'dms' => $fa($row['dms']), 'orders' => $fa($row['orders']), 'conversion' => $row['conversion'] === null ? __('shop.direct.stats_no_conversion') : $fa($row['conversion'])]) }}</p>
  @endforeach
  @endif
</article>

<article>
  <h2>{{ __('shop.direct.simulator_title') }}</h2>
  <p><small>{{ __('shop.direct.simulator_hint') }}</small></p>
  @if($canEdit)
  <div class="direct-scenarios">
    @foreach(['comment_price', 'choose_variant', 'unavailable', 'follow_gate', 'human', 'window_expired'] as $scenario)
    <form method="post" action="{{ route('direct.simulate') }}">@csrf
      <input type="hidden" name="scenario" value="{{ $scenario }}">
      <button>{{ __('shop.direct.scenario_'.$scenario) }}</button>
    </form>
    @endforeach
  </div>
  <form method="post" action="{{ route('direct.simulate') }}">@csrf
    <input type="hidden" name="scenario" value="free_text">
    <label>{{ __('shop.direct.free_text') }}
      <input name="text" placeholder="{{ __('shop.direct.free_text_placeholder') }}" required maxlength="500">
    </label>
    <button>{{ __('shop.direct.send_free_text') }}</button>
  </form>
  @endif
  @if(!empty($simulator['transcript']))
  <div class="direct-transcript" aria-live="polite">
    @foreach($simulator['transcript'] as $line)
    <p class="direct-line direct-{{ $line['from'] }}">
      <strong>{{ __('shop.direct.transcript_'.$line['from']) }}</strong>
      <span>{{ $line['text'] }}</span>
    </p>
    @endforeach
  </div>
  @endif
</article>

<article>
  <h2>{{ __('shop.direct.rules_title') }}</h2>
  <p><small>{{ __('shop.direct.rules_hint') }}</small></p>
  @forelse($directRules as $rule)
  <div class="row">
    <p><strong>{{ $rule->name }}</strong> · {{ $rule->active ? __('shop.direct.active') : __('shop.direct.inactive') }}<br>
    <small>{{ __('shop.direct.rule_line', [
      'keywords' => $rule->keyword,
      'product' => $directProducts->firstWhere('id', $rule->product_id)?->name ?? '—',
      'media' => $rule->media_id ?: __('shop.direct.all_media'),
    ]) }}@if($rule->follow_gate) · {{ __('shop.direct.rule_follow_gate') }}@endif</small></p>
    @if($canEdit)
    <form method="post" action="{{ route('direct.rules.toggle', $rule->id) }}">@csrf
      <input type="hidden" name="active" value="{{ $rule->active ? 0 : 1 }}">
      <button>{{ $rule->active ? __('shop.direct.deactivate') : __('shop.direct.activate') }}</button>
    </form>
    @endif
  </div>
  @empty
  <p>{{ __('shop.direct.no_rules') }}</p>
  @endforelse
  @if($canEdit)
  <h3>{{ __('shop.direct.add_rule') }}</h3>
  <form method="post" action="{{ route('direct.rules.store') }}" class="create">@csrf
    <label>{{ __('shop.direct.rule_name') }}<input name="name" required maxlength="60"></label>
    <label>{{ __('shop.direct.keywords') }}<input name="keywords" required maxlength="300" placeholder="{{ __('shop.direct.keywords_placeholder') }}"></label>
    <label>{{ __('shop.direct.product') }}
      <select name="product_id" required>
        <option value="">{{ __('shop.direct.choose_product') }}</option>
        @foreach($directProducts as $product)
        <option value="{{ $product->id }}">{{ $product->name }} · {{ $fa($product->price) }} {{ __('shop.common.toman') }}</option>
        @endforeach
      </select>
    </label>
    <label>{{ __('shop.direct.media_id') }}<input name="media_id" inputmode="numeric" maxlength="32"></label>
    <label>{{ __('shop.direct.match_type') }}
      <select name="match_type">
        <option value="contains">{{ __('shop.direct.match_contains') }}</option>
        <option value="exact">{{ __('shop.direct.match_exact') }}</option>
      </select>
    </label>
    <label>{{ __('shop.direct.rule_follow_gate') }}
      <select name="follow_gate">
        <option value="0">{{ __('shop.direct.inactive') }}</option>
        <option value="1">{{ __('shop.direct.active') }}</option>
      </select>
    </label>
    <button>{{ __('shop.direct.save_rule') }}</button>
  </form>
  @endif
</article>

@if($role === 'admin')
<article>
  <h2>{{ __('shop.direct.settings_title') }}</h2>
  <form method="post" action="{{ route('direct.settings') }}" class="create">@csrf
    <label>{{ __('shop.direct.follow_gate') }}
      <select name="follow_gate">
        <option value="0" @selected(! $direct->followGate())>{{ __('shop.direct.inactive') }}</option>
        <option value="1" @selected($direct->followGate())>{{ __('shop.direct.active') }}</option>
      </select>
    </label>
    <label>{{ __('shop.direct.rate_per_min') }}
      <input name="rate_per_min" type="number" min="1" max="600" value="{{ $direct->ratePerMinute() }}" required>
    </label>
    <label>{{ __('shop.direct.deposit_percent') }}
      <input name="deposit_percent" type="number" min="0" max="100" value="{{ $direct->depositPercent() }}" required>
    </label>
    <button>{{ __('shop.direct.save_settings') }}</button>
  </form>
  <p><small>{{ __('shop.direct.follow_gate_hint') }}</small></p>
  <p><small>{{ __('shop.direct.rate_hint') }}</small></p>
  <p><small>{{ __('shop.direct.deposit_hint') }}</small></p>
  <p><small>{{ __('shop.direct.window_hint') }}</small></p>
</article>
@endif

<article>
  <h2>{{ __('shop.direct.sessions_title') }}</h2>
  @forelse($directSessions as $session)
  <p>{{ __('shop.direct.session_line', [
    'conversation' => $fa($session->conversation_id),
    'step' => __('shop.direct.step_'.$session->step),
    'time' => substr((string) $session->updated_at, 0, 16),
  ]) }}@if($session->simulated) · {{ __('shop.direct.simulated') }}@endif
  · <a href="?tab=inbox&chat={{ $session->conversation_id }}">{{ __('shop.direct.view_inbox') }}</a></p>
  @empty
  <p>{{ __('shop.direct.sessions_empty') }}</p>
  @endforelse
</article>
@endif
