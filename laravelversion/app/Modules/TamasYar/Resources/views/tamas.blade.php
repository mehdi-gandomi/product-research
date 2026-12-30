<style>
.tamas-cards{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px;margin:14px 0}
.tamas-cards p{margin:0;padding:12px;border:1px solid #d4dee7;border-radius:10px;background:#f7fafc;text-align:center}
.tamas-cards strong{font-size:22px;color:#005e62}
.tamas-call{border:1px solid #d4dee7;border-radius:10px;padding:14px;margin:12px 0;background:#fff}
.tamas-call>p{margin:0 0 8px}
@media(max-width:900px){.tamas-cards{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:520px){.tamas-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
@php $enabled = $tamas->enabled(); $canEdit = in_array($role, ['admin', 'sales']); @endphp
<article>
  <h2>{{ __('tamasyar::tamasyar.title') }}</h2>
  <p>{{ __('tamasyar::tamasyar.subtitle') }}</p>
  <p><strong>{{ $enabled ? __('tamasyar::tamasyar.module_on') : __('tamasyar::tamasyar.module_off') }}</strong></p>
  <p><small>{{ __('tamasyar::tamasyar.toggle_hint') }}</small></p>
  @if($role === 'admin')
  <form method="post" action="{{ route('tamas.toggle') }}">@csrf
    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
    <button>{{ $enabled ? __('tamasyar::tamasyar.disable') : __('tamasyar::tamasyar.enable') }}</button>
  </form>
  @endif
</article>

@if($enabled && ($tamasReport ?? null))
<article>
  <h2>{{ __('tamasyar::tamasyar.report_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.report_hint') }}</small></p>
  <form method="get">
    <input type="hidden" name="tab" value="tamas">
    <label>{{ __('tamasyar::tamasyar.report_period') }}
      <select name="call_period" onchange="this.form.submit()">
        @foreach(__('tamasyar::tamasyar.report_periods') as $period => $label)
        <option value="{{ $period }}" @selected(($tamasPeriod ?? 'all') === $period)>{{ $label }}</option>
        @endforeach
      </select>
    </label>
  </form>
  <div class="tamas-cards">
    <p><strong>{{ $fa($tamasReport['missed']) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_missed') }}</small></p>
    <p><strong>{{ $fa($tamasReport['recovered']) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_recovered') }}</small></p>
    <p><strong>{{ $fa($tamasReport['converted']) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_converted') }}</small></p>
    <p><strong>{{ $fa($tamasReport['open']) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_open') }}</small></p>
    <p><strong>{{ __('tamasyar::tamasyar.report_percent', ['percent' => $fa($tamasReport['recovery_rate'])]) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_recovery_rate') }}</small></p>
    <p><strong>{{ __('tamasyar::tamasyar.report_percent', ['percent' => $fa($tamasReport['conversion_rate'])]) }}</strong><br><small>{{ __('tamasyar::tamasyar.report_conversion_rate') }}</small></p>
  </div>
  <p>{{ __('tamasyar::tamasyar.report_avg_response') }}:
    <strong>{{ $tamasReport['avg_response_minutes'] === null
      ? __('tamasyar::tamasyar.report_no_response')
      : __('tamasyar::tamasyar.report_avg_response_value', ['minutes' => $fa($tamasReport['avg_response_minutes']), 'count' => $fa($tamasReport['responded'])]) }}</strong>
    <br>{{ __('tamasyar::tamasyar.report_sla_overdue') }}:
    <strong @if($tamasReport['sla_overdue'] > 0) class="error" @endif>{{ $fa($tamasReport['sla_overdue']) }}</strong>
    · {{ __('tamasyar::tamasyar.report_due_overdue') }}: <strong>{{ $fa($tamasReport['due_overdue']) }}</strong></p>
  <p><small>{{ __('tamasyar::tamasyar.report_by_status') }}:
    @foreach($tamasReport['by_status'] as $status => $total)
      {{ __('tamasyar::tamasyar.statuses.'.$status) }} {{ $fa($total) }}@if(! $loop->last) · @endif
    @endforeach
    <br>{{ __('tamasyar::tamasyar.report_by_source') }}:
    @foreach($tamasReport['by_source'] as $source => $total)
      {{ __('tamasyar::tamasyar.sources.'.$source) }} {{ $fa($total) }}@if(! $loop->last) · @endif
    @endforeach
    <br>{{ __('tamasyar::tamasyar.report_messages') }}:
    @foreach($tamasReport['messages'] as $messageStatus => $total)
      {{ __('tamasyar::tamasyar.send_statuses.'.$messageStatus) }} {{ $fa($total) }}@if(! $loop->last) · @endif
    @endforeach
  </small></p>
</article>
@endif

@if($enabled)
@php $dueCallbacks = $tamas->dueCallbacks(); @endphp
@if($dueCallbacks->isNotEmpty())
<article>
  <h2>{{ __('tamasyar::tamasyar.callback_due_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.callback_due_hint') }}</small></p>
  @foreach($dueCallbacks as $callbackCall)
  <p><strong dir="ltr">{{ $callbackCall->caller_number }}</strong>
    @if($callbackCall->caller_name) · {{ $callbackCall->caller_name }} @endif
    · {{ __('tamasyar::tamasyar.callback_at') }}: <span dir="ltr">{{ substr((string) $callbackCall->callback_at, 0, 16) }}</span></p>
  @endforeach
</article>
@endif
<article>
  <h2>{{ __('tamasyar::tamasyar.queue_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.queue_hint') }}</small></p>
  <form method="get">
    <input type="hidden" name="tab" value="tamas">
    <label>{{ __('tamasyar::tamasyar.filter_status') }}
      <select name="call_status">
        <option value="">{{ __('tamasyar::tamasyar.filter_all') }}</option>
        <option value="all" @selected(($tamasStatus ?? '') === 'all')>{{ __('tamasyar::tamasyar.filter_everything') }}</option>
        @foreach(\App\Modules\TamasYar\TamasYar::STATUSES as $status)
        <option value="{{ $status }}" @selected(($tamasStatus ?? '') === $status)>{{ __('tamasyar::tamasyar.statuses.'.$status) }}</option>
        @endforeach
      </select>
    </label>
    <label>{{ __('tamasyar::tamasyar.filter_assignee') }}
      <select name="call_assignee">
        <option value="">{{ __('tamasyar::tamasyar.filter_any') }}</option>
        <option value="0" @selected((string) ($tamasAssignee ?? '') === '0')>{{ __('tamasyar::tamasyar.unassigned') }}</option>
        @foreach($members as $memberId => $memberName)
        <option value="{{ $memberId }}" @selected((string) ($tamasAssignee ?? '') === (string) $memberId)>{{ $memberName }}</option>
        @endforeach
      </select>
    </label>
    <label>{{ __('tamasyar::tamasyar.filter_source') }}
      <select name="call_source">
        <option value="">{{ __('tamasyar::tamasyar.filter_any') }}</option>
        @foreach(\App\Modules\TamasYar\TamasYar::SOURCES as $source)
        <option value="{{ $source }}" @selected(($tamasSource ?? '') === $source)>{{ __('tamasyar::tamasyar.sources.'.$source) }}</option>
        @endforeach
      </select>
    </label>
    <label>{{ __('tamasyar::tamasyar.filter_search') }}
      <input name="call_q" value="{{ $tamasSearch ?? '' }}">
    </label>
    <label><input type="checkbox" name="call_overdue" value="1" @checked($tamasOverdue ?? false)>
      {{ __('tamasyar::tamasyar.filter_overdue') }}</label>
    <button>{{ __('tamasyar::tamasyar.filter_apply') }}</button>
    <a href="?tab=tamas">{{ __('tamasyar::tamasyar.filter_reset') }}</a>
  </form>
  @forelse($tamasCalls as $call)
  <div class="tamas-call">
    <p><strong dir="ltr">{{ $call->caller_number }}</strong>
      @if($call->caller_name) · {{ $call->caller_name }} @endif
      @if($call->customer_id) · {{ __('tamasyar::tamasyar.customer_known') }} @endif
      @if($call->is_sample ?? false) · <strong>{{ __('tamasyar::tamasyar.sample') }}</strong> @endif
      <br><small>
      {{ __('tamasyar::tamasyar.statuses.'.$call->status) }}
      · {{ __('tamasyar::tamasyar.sources.'.$call->source) }}
      · {{ __('tamasyar::tamasyar.priority') }} {{ $fa($call->priority) }}
      @if($call->repeat_count > 1) · {{ __('tamasyar::tamasyar.repeat_count', ['count' => $fa($call->repeat_count)]) }} @endif
      <br>{{ __('tamasyar::tamasyar.called_at') }}: <span dir="ltr">{{ substr((string) $call->last_called_at, 0, 16) }}</span>
      · {{ __('tamasyar::tamasyar.due_at') }}: <span dir="ltr">{{ substr((string) $call->due_at, 0, 16) }}</span>
      · {{ __('tamasyar::tamasyar.sla_due_at') }}: <span dir="ltr">{{ substr((string) $call->sla_due_at, 0, 16) }}</span>
      @if($call->is_overdue) · <strong class="error">{{ __('tamasyar::tamasyar.overdue') }}</strong> @endif
      @if($call->sla_breached) · <strong class="error">{{ __('tamasyar::tamasyar.sla_breached') }}</strong> @endif
      <br>{{ __('shop.common.next_action') }}: {{ $call->next_action }}
      · {{ __('tamasyar::tamasyar.assignee') }}: {{ $members[$call->assignee_user_id] ?? __('tamasyar::tamasyar.unassigned') }}
      @if($call->replied_at) · <strong>{{ __('tamasyar::tamasyar.replied') }}</strong> @endif
      @if($call->callback_at) <br>{{ __('tamasyar::tamasyar.callback_at') }}: <span dir="ltr">{{ substr((string) $call->callback_at, 0, 16) }}</span> @endif
      @if($call->order_id) <br><a href="/workspace?tab=orders">{{ __('tamasyar::tamasyar.converted_order', ['order' => $fa($call->order_id)]) }}</a> @endif
      @if($call->note) <br>{{ $call->note }} @endif
      </small></p>
    @if($canEdit)
    <div class="actions">
      <form method="post" action="{{ route('tamas.calls.assign', $call->id) }}">@csrf
        <select name="assignee_user_id" aria-label="{{ __('tamasyar::tamasyar.assignee') }}">
          <option value="">{{ __('tamasyar::tamasyar.unassigned') }}</option>
          @foreach($members as $memberId => $memberName)
          <option value="{{ $memberId }}" @selected($call->assignee_user_id === $memberId)>{{ $memberName }}</option>
          @endforeach
        </select>
        <button>{{ __('tamasyar::tamasyar.assign') }}</button>
      </form>
      <form method="post" action="{{ route('tamas.calls.status', $call->id) }}">@csrf
        <select name="status" aria-label="{{ __('tamasyar::tamasyar.status_label') }}">
          @foreach(\App\Modules\TamasYar\TamasYar::STATUSES as $status)
          <option value="{{ $status }}" @selected($call->status === $status)>{{ __('tamasyar::tamasyar.statuses.'.$status) }}</option>
          @endforeach
        </select>
        <button>{{ __('tamasyar::tamasyar.save') }}</button>
      </form>
      <form method="post" action="{{ route('tamas.calls.attempt', $call->id) }}">@csrf
        <select name="kind" aria-label="{{ __('tamasyar::tamasyar.attempt_title') }}">
          @foreach(['call', 'message', 'note'] as $kind)
          <option value="{{ $kind }}">{{ __('tamasyar::tamasyar.attempt_kind.'.$kind) }}</option>
          @endforeach
        </select>
        <input name="outcome" placeholder="{{ __('tamasyar::tamasyar.outcome') }}">
        <input name="body" placeholder="{{ __('tamasyar::tamasyar.body') }}">
        <button>{{ __('tamasyar::tamasyar.attempt_submit') }}</button>
      </form>
      <form method="post" action="{{ route('tamas.calls.send', $call->id) }}">@csrf
        <select name="template_id" aria-label="{{ __('tamasyar::tamasyar.send_template') }}">
          <option value="">{{ __('tamasyar::tamasyar.send_template') }}</option>
          @foreach($tamasTemplates->where('active', 1) as $template)
          <option value="{{ $template->id }}">{{ $template->name }} · {{ __('tamasyar::tamasyar.channels.'.$template->channel) }}</option>
          @endforeach
        </select>
        <button>{{ __('tamasyar::tamasyar.send_message') }}</button>
      </form>
      @if(! $call->replied_at)
      <form method="post" action="{{ route('tamas.calls.reply', $call->id) }}">@csrf
        <button>{{ __('tamasyar::tamasyar.mark_replied') }}</button>
      </form>
      @endif
      <form method="post" action="{{ route('tamas.calls.callback', $call->id) }}">@csrf
        <input name="callback_at" type="datetime-local" aria-label="{{ __('tamasyar::tamasyar.callback_at') }}"
          value="{{ $call->callback_at ? str_replace(' ', 'T', substr((string) $call->callback_at, 0, 16)) : '' }}">
        <button>{{ __('tamasyar::tamasyar.callback_save') }}</button>
      </form>
      @if(! $call->order_id)
      <form method="post" action="{{ route('tamas.calls.convert', $call->id) }}">@csrf
        <input name="title" placeholder="{{ __('tamasyar::tamasyar.order_title_input') }}">
        <input name="amount" type="number" min="1" required placeholder="{{ __('tamasyar::tamasyar.order_amount') }}">
        <input name="qty" type="number" min="1" value="1" aria-label="{{ __('tamasyar::tamasyar.order_qty') }}">
        <button>{{ __('tamasyar::tamasyar.convert_submit') }}</button>
      </form>
      @endif
      @php $callMessages = $tamas->messages($call->id); @endphp
      @if($callMessages->isNotEmpty())
      <p><small>{{ __('tamasyar::tamasyar.message_log_title') }}:
        @foreach($callMessages as $message)
        <br><span dir="ltr">{{ substr((string) $message->created_at, 0, 16) }}</span>
        · {{ __('tamasyar::tamasyar.channels.'.$message->channel) }}
        · {{ __('tamasyar::tamasyar.send_statuses.'.$message->status) }}
        @if($message->detail && $message->status === 'skipped') · {{ __('tamasyar::tamasyar.skip_reasons.'.$message->detail) }} @endif
        @if($message->body) <br>{{ $message->body }} @endif
        @endforeach
      </small></p>
      @endif
    </div>
    @endif
  </div>
  @empty
  <p>{{ __('tamasyar::tamasyar.queue_empty') }}</p>
  @endforelse
</article>

@if($canEdit)
<article>
  <h2>{{ __('tamasyar::tamasyar.manual_title') }}</h2>
  <form method="post" action="{{ route('tamas.calls.store') }}">@csrf
    <input name="caller_number" dir="ltr" required placeholder="{{ __('tamasyar::tamasyar.caller_number') }}">
    <input name="caller_name" placeholder="{{ __('tamasyar::tamasyar.caller_name') }}">
    <input name="note" placeholder="{{ __('tamasyar::tamasyar.note') }}">
    <button>{{ __('tamasyar::tamasyar.register') }}</button>
  </form>
</article>

<article>
  <h2>{{ __('tamasyar::tamasyar.simulator_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.simulator_hint') }}</small></p>
  <form method="post" action="{{ route('tamas.simulate') }}">@csrf
    <input name="caller_number" dir="ltr" placeholder="{{ __('tamasyar::tamasyar.caller_number') }}">
    <input name="caller_name" placeholder="{{ __('tamasyar::tamasyar.caller_name') }}">
    <input name="minutes_ago" type="number" min="0" value="0" aria-label="{{ __('tamasyar::tamasyar.minutes_ago') }}">
    <button>{{ __('tamasyar::tamasyar.simulate') }}</button>
  </form>
</article>

<article>
  <h2>{{ __('tamasyar::tamasyar.import_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.import_hint') }}</small></p>
  <form method="post" action="{{ route('tamas.import') }}" enctype="multipart/form-data">@csrf
    <label>{{ __('tamasyar::tamasyar.csv_file') }} <input type="file" name="csv_file" accept=".csv,text/csv"></label>
    <textarea name="csv_text" dir="ltr" rows="4" placeholder="{{ __('tamasyar::tamasyar.csv_text') }}"></textarea>
    <button>{{ __('tamasyar::tamasyar.import_submit') }}</button>
  </form>
</article>

<article>
  <h2>{{ __('tamasyar::tamasyar.templates_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.templates_hint') }}</small></p>
  @foreach($tamasTemplates as $template)
  <div class="tamas-call">
    <p><strong>{{ $template->name }}</strong> · {{ __('tamasyar::tamasyar.channels.'.$template->channel) }}
      · {{ $template->active ? __('tamasyar::tamasyar.active') : __('tamasyar::tamasyar.inactive') }}
      <br><small>{{ $template->body }}</small></p>
    <form method="post" action="{{ route('tamas.templates.toggle', $template->id) }}">@csrf
      <input type="hidden" name="active" value="{{ $template->active ? 0 : 1 }}">
      <button>{{ $template->active ? __('tamasyar::tamasyar.deactivate') : __('tamasyar::tamasyar.activate') }}</button>
    </form>
    <form method="post" action="{{ route('tamas.templates.update', $template->id) }}">@csrf
      <input name="name" required value="{{ $template->name }}" aria-label="{{ __('tamasyar::tamasyar.template_name') }}">
      <select name="channel" aria-label="{{ __('tamasyar::tamasyar.template_channel') }}">
        @foreach(\App\Modules\TamasYar\TamasYar::TEMPLATE_CHANNELS as $channel)
        <option value="{{ $channel }}" @selected($template->channel === $channel)>{{ __('tamasyar::tamasyar.channels.'.$channel) }}</option>
        @endforeach
      </select>
      <textarea name="body" required rows="2" aria-label="{{ __('tamasyar::tamasyar.template_body') }}">{{ $template->body }}</textarea>
      <button>{{ __('tamasyar::tamasyar.edit_template') }}</button>
    </form>
  </div>
  @endforeach
  <form method="post" action="{{ route('tamas.templates.store') }}">@csrf
    <input name="name" required placeholder="{{ __('tamasyar::tamasyar.template_name') }}">
    <select name="channel" aria-label="{{ __('tamasyar::tamasyar.template_channel') }}">
      @foreach(\App\Modules\TamasYar\TamasYar::TEMPLATE_CHANNELS as $channel)
      <option value="{{ $channel }}">{{ __('tamasyar::tamasyar.channels.'.$channel) }}</option>
      @endforeach
    </select>
    <textarea name="body" required rows="2" placeholder="{{ __('tamasyar::tamasyar.template_body') }}"></textarea>
    <button>{{ __('tamasyar::tamasyar.add_template') }}</button>
  </form>
</article>
@endif

@if($canEdit)
<article>
  <h2>{{ __('tamasyar::tamasyar.messaging_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.messaging_hint') }}</small></p>
  <p><small>{{ __('tamasyar::tamasyar.auto_rules_hint') }}</small></p>
  @foreach(\App\Modules\TamasYar\TamasYar::TEMPLATE_CHANNELS as $channel)
  <p>{{ __('tamasyar::tamasyar.channels.'.$channel) }}:
    <strong>{{ $tamas->channelConfigured($channel) ? __('tamasyar::tamasyar.configured') : __('tamasyar::tamasyar.mock_mode') }}</strong></p>
  @endforeach
  <form method="post" action="{{ route('tamas.auto_send') }}">@csrf
    <button>{{ __('tamasyar::tamasyar.auto_send_now') }}</button>
  </form>
  @if($role === 'admin')
  <form method="post" action="{{ route('tamas.messaging') }}">@csrf
    <label>{{ __('tamasyar::tamasyar.business_name') }}
      <input name="business_name" value="{{ $tamas->businessName() }}"></label>
    <label>{{ __('tamasyar::tamasyar.shop_link') }}
      <input name="link" dir="ltr" value="{{ $tamas->shopLink() }}"></label>
    <label><input type="checkbox" name="auto_send" value="1" @checked($tamas->autoSendEnabled())>
      {{ __('tamasyar::tamasyar.auto_send') }}</label>
    <label>{{ __('tamasyar::tamasyar.auto_channel') }}
      <select name="auto_channel">
        @foreach(\App\Modules\TamasYar\TamasYar::TEMPLATE_CHANNELS as $channel)
        <option value="{{ $channel }}" @selected($tamas->autoChannel() === $channel)>{{ __('tamasyar::tamasyar.channels.'.$channel) }}</option>
        @endforeach
      </select></label>
    <label>{{ __('tamasyar::tamasyar.daily_cap') }}
      <input name="daily_cap" type="number" min="1" max="20" required value="{{ $tamas->dailyCap() }}"></label>
    @foreach(\App\Modules\TamasYar\TamasYar::TEMPLATE_CHANNELS as $channel)
    <fieldset><legend>{{ __('tamasyar::tamasyar.channels.'.$channel) }}</legend>
      <label>{{ __('tamasyar::tamasyar.channel_url') }}
        <input name="{{ $channel }}_url" dir="ltr"></label>
      <label>{{ __('tamasyar::tamasyar.channel_key') }}
        <input name="{{ $channel }}_key" type="password" autocomplete="new-password"
          placeholder="{{ $tamas->channelConfigured($channel) ? __('tamasyar::tamasyar.key_set') : __('tamasyar::tamasyar.secret_placeholder') }}"></label>
      <label>{{ __('tamasyar::tamasyar.channel_sender') }}
        <input name="{{ $channel }}_sender" dir="ltr"></label>
    </fieldset>
    @endforeach
    <label><input type="checkbox" name="clear_keys" value="1"> {{ __('tamasyar::tamasyar.clear_keys') }}</label>
    <button>{{ __('tamasyar::tamasyar.save') }}</button>
  </form>
  @endif
</article>
@endif

@if($role === 'admin')
<article>
  <h2>{{ __('tamasyar::tamasyar.settings_title') }}</h2>
  <p><small>{{ __('tamasyar::tamasyar.settings_hint') }}</small></p>
  <form method="post" action="{{ route('tamas.settings') }}">@csrf
    <label>{{ __('tamasyar::tamasyar.dedupe_window_hours') }}
      <input name="dedupe_window_hours" type="number" min="1" max="720" required value="{{ $tamas->dedupeWindowHours() }}"></label>
    <label>{{ __('tamasyar::tamasyar.sla_minutes') }}
      <input name="sla_minutes" type="number" min="1" max="10080" required value="{{ $tamas->slaMinutes() }}"></label>
    <label>{{ __('tamasyar::tamasyar.business_start') }}
      <input name="business_start" type="time" required value="{{ $tamas->businessStart() }}"></label>
    <label>{{ __('tamasyar::tamasyar.business_end') }}
      <input name="business_end" type="time" required value="{{ $tamas->businessEnd() }}"></label>
    <fieldset><legend>{{ __('tamasyar::tamasyar.business_days') }}</legend>
      @foreach(__('tamasyar::tamasyar.weekdays') as $day => $label)
      <label><input type="checkbox" name="business_days[]" value="{{ $day }}" @checked(in_array($day, $tamas->businessDays(), true))> {{ $label }}</label>
      @endforeach
    </fieldset>
    <h3>{{ __('tamasyar::tamasyar.webhook_title') }}</h3>
    <p><small>{{ __('tamasyar::tamasyar.webhook_hint') }}</small></p>
    <p>{{ __('tamasyar::tamasyar.webhook_path') }}<br>
      <input readonly dir="ltr" value="/hooks/calls/{{ $s->shop }}" onclick="this.select()" style="width:100%"></p>
    <label>{{ __('tamasyar::tamasyar.webhook_secret') }}
      <input name="tamas_secret" type="password" autocomplete="new-password"
        placeholder="{{ $tamas->configured() ? __('tamasyar::tamasyar.secret_set') : __('tamasyar::tamasyar.secret_placeholder') }}"></label>
    <label><input type="checkbox" name="disconnect" value="1"> {{ __('tamasyar::tamasyar.disconnect') }}</label>
    <button>{{ __('tamasyar::tamasyar.save') }}</button>
  </form>
</article>
@endif
@endif
