<x-filament-panels::page>
    @if (! $enabled)
        <p>{{ __('tamasyar::tamasyar.module_off') }} — {{ __('tamasyar::tamasyar.toggle_hint') }}</p>
    @elseif ($calls->isEmpty())
        <p>{{ __('tamasyar::tamasyar.queue_empty') }}</p>
    @else
        <div style="display:grid;gap:.75rem">
            @foreach ($calls as $call)
                <article style="border:1px solid rgb(0 0 0 / .1);border-radius:.75rem;padding:.75rem 1rem">
                    <strong dir="ltr">{{ $call->caller_number }}</strong>
                    @if ($call->caller_name) · {{ $call->caller_name }} @endif
                    <br>
                    <small>
                        {{ __('tamasyar::tamasyar.statuses.'.$call->status) }}
                        · {{ __('tamasyar::tamasyar.priority') }} {{ $call->priority }}
                        · {{ __('tamasyar::tamasyar.due_at') }}: <span dir="ltr">{{ substr((string) $call->due_at, 0, 16) }}</span>
                        @if ($call->is_overdue) · <strong>{{ __('tamasyar::tamasyar.overdue') }}</strong> @endif
                        @if ($call->sla_breached) · <strong>{{ __('tamasyar::tamasyar.sla_breached') }}</strong> @endif
                        <br>{{ $call->next_action }}
                    </small>
                </article>
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
