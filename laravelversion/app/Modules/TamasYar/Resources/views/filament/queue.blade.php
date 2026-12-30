<x-filament-panels::page>
    @if (! $enabled)
        <p>{{ __('tamasyar::tamasyar.module_off') }} — {{ __('tamasyar::tamasyar.toggle_hint') }}</p>
    @else
        @if ($report)
            <article style="border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;padding:.75rem 1rem">
                <strong>{{ __('tamasyar::tamasyar.report_title') }}</strong>
                <br><small>
                    {{ __('tamasyar::tamasyar.report_missed') }}: {{ $report['missed'] }}
                    · {{ __('tamasyar::tamasyar.report_recovered') }}: {{ $report['recovered'] }}
                    · {{ __('tamasyar::tamasyar.report_converted') }}: {{ $report['converted'] }}
                    · {{ __('tamasyar::tamasyar.report_recovery_rate') }}:
                    {{ __('tamasyar::tamasyar.report_percent', ['percent' => $report['recovery_rate']]) }}
                    · {{ __('tamasyar::tamasyar.report_avg_response') }}:
                    {{ $report['avg_response_minutes'] === null
                        ? __('tamasyar::tamasyar.report_no_response')
                        : __('tamasyar::tamasyar.report_avg_response_value', ['minutes' => $report['avg_response_minutes'], 'count' => $report['responded']]) }}
                    · {{ __('tamasyar::tamasyar.report_sla_overdue') }}: {{ $report['sla_overdue'] }}
                </small>
            </article>
        @endif

        <div style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:end">
            <label>{{ __('tamasyar::tamasyar.filter_status') }}
                <select wire:model.live="status">
                    <option value="">{{ __('tamasyar::tamasyar.filter_all') }}</option>
                    <option value="all">{{ __('tamasyar::tamasyar.filter_everything') }}</option>
                    @foreach (\App\Modules\TamasYar\TamasYar::STATUSES as $statusOption)
                        <option value="{{ $statusOption }}">{{ __('tamasyar::tamasyar.statuses.'.$statusOption) }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('tamasyar::tamasyar.filter_source') }}
                <select wire:model.live="source">
                    <option value="">{{ __('tamasyar::tamasyar.filter_any') }}</option>
                    @foreach (\App\Modules\TamasYar\TamasYar::SOURCES as $sourceOption)
                        <option value="{{ $sourceOption }}">{{ __('tamasyar::tamasyar.sources.'.$sourceOption) }}</option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('tamasyar::tamasyar.filter_search') }}
                <input type="search" wire:model.live.debounce.400ms="search">
            </label>
            <label><input type="checkbox" wire:model.live="overdueOnly">
                {{ __('tamasyar::tamasyar.filter_overdue') }}</label>
        </div>

        @if (($dueCallbacks ?? collect())->isNotEmpty())
            <p><strong>{{ __('tamasyar::tamasyar.callback_due_title') }}</strong>
                @foreach ($dueCallbacks as $callbackCall)
                    <br><span dir="ltr">{{ $callbackCall->caller_number }}</span>
                    · <span dir="ltr">{{ substr((string) $callbackCall->callback_at, 0, 16) }}</span>
                @endforeach
            </p>
        @endif

        @if ($calls->isEmpty())
            <p>{{ __('tamasyar::tamasyar.queue_empty') }}</p>
        @else
            <div style="display:grid;gap:.75rem">
                @foreach ($calls as $call)
                    <article style="border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;padding:.75rem 1rem">
                        <strong dir="ltr">{{ $call->caller_number }}</strong>
                        @if ($call->caller_name) · {{ $call->caller_name }} @endif
                        @if ($call->is_sample ?? false) · <strong>{{ __('tamasyar::tamasyar.sample') }}</strong> @endif
                        <br>
                        <small>
                            {{ __('tamasyar::tamasyar.statuses.'.$call->status) }}
                            · {{ __('tamasyar::tamasyar.sources.'.$call->source) }}
                            · {{ __('tamasyar::tamasyar.priority') }} {{ $call->priority }}
                            · {{ __('tamasyar::tamasyar.due_at') }}: <span dir="ltr">{{ substr((string) $call->due_at, 0, 16) }}</span>
                            @if ($call->is_overdue) · <strong>{{ __('tamasyar::tamasyar.overdue') }}</strong> @endif
                            @if ($call->sla_breached) · <strong>{{ __('tamasyar::tamasyar.sla_breached') }}</strong> @endif
                            @if ($call->callback_at) · {{ __('tamasyar::tamasyar.callback_at') }}: <span dir="ltr">{{ substr((string) $call->callback_at, 0, 16) }}</span> @endif
                            @if ($call->order_id) · {{ __('tamasyar::tamasyar.converted_order', ['order' => $call->order_id]) }} @endif
                            <br>{{ $call->next_action }}
                        </small>
                    </article>
                @endforeach
            </div>
        @endif
    @endif
</x-filament-panels::page>
