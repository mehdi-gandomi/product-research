@php $enabled = $estelam->enabled(); $canEdit = in_array($role, ['admin', 'sales']); @endphp
<article>
  <h2>{{ __('shop.estelam.title') }}</h2>
  <p>{{ __('shop.estelam.subtitle') }}</p>
  <p><strong>{{ $enabled ? __('shop.estelam.module_on') : __('shop.estelam.module_off') }}</strong></p>
  <p><small>{{ __('shop.estelam.toggle_hint') }}</small></p>
  @if($role === 'admin')
  <form method="post" action="{{ route('estelam.toggle') }}">@csrf
    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
    <button>{{ $enabled ? __('shop.estelam.disable') : __('shop.estelam.enable') }}</button>
  </form>
  @endif
  @if($enabled)
  <p><a href="{{ URL::temporarySignedRoute('inquiry', now()->addDays(7), ['shop' => $s->shop]) }}" target="_blank">{{ __('shop.estelam.web_link') }}</a></p>
  @endif
</article>

@if($enabled)
<article>
  <h2>{{ __('shop.estelam.search_title') }}</h2>
  <form method="get" action="{{ route('store') }}">
    <input type="hidden" name="tab" value="estelam">
    <input name="q" value="{{ request('q') }}" placeholder="{{ __('shop.estelam.search_placeholder') }}" required>
    <button>{{ __('shop.estelam.search_button') }}</button>
  </form>
  @if(request()->filled('q'))
    @if($estelamResults->isEmpty())
      <p role="status">{{ __('shop.estelam.no_result') }}</p>
    @else
      @if($estelamResults->count() > 1)<p role="status">{{ __('shop.estelam.ambiguous_hint') }}</p>@endif
      @foreach($estelamResults as $item)
      <div class="row">
        <p><strong>{{ $item->name }}</strong> · {{ $item->code }} · {{ $item->supplier_name }}<br>
        {{ $fa($item->price) }} {{ __('shop.common.toman') }} / {{ $item->unit ?: __('shop.common.unit') }} ·
        {{ __('shop.common.stock') }} {{ $estelam->availableStock($item) === null ? __('shop.estelam.stock_unknown') : $fa($estelam->availableStock($item)) }} ·
        {{ __('shop.estelam.updated_at', ['time' => substr((string) $item->updated_at, 0, 16)]) }}</p>
        @if($canEdit)
        <form method="post" action="{{ route('estelam.convert') }}">@csrf
          <input type="hidden" name="price_item_id" value="{{ $item->id }}">
          <input type="hidden" name="key" value="{{ Str::uuid() }}">
          <label>{{ __('shop.common.qty') }}<input name="qty" type="number" min="1" value="1" required></label>
          <label>{{ __('shop.estelam.customer_name') }}<input name="name"></label>
          <label>{{ __('shop.estelam.mobile') }}<input name="mobile" inputmode="tel" placeholder="09xxxxxxxxx"></label>
          <button>{{ __('shop.estelam.convert') }}</button>
        </form>
        @endif
      </div>
      @endforeach
      <small>{{ __('shop.estelam.convert_hint') }}</small>
    @endif
  @endif

  @if($canEdit)
  <details>
    <summary>{{ __('shop.estelam.voice_label') }}</summary>
    <p><small>{{ __('shop.estelam.voice_hint') }}</small></p>
    <form id="estelam-voice">
      <label>{{ __('shop.estelam.voice_label') }}<input type="file" name="audio" accept="audio/*" required></label>
      <button type="submit">{{ __('shop.estelam.voice_search') }}</button>
    </form>
    <div id="estelam-voice-result" role="status"></div>
  </details>
  <script>
  const estelamText = @js([
      'transcript' => __('shop.estelam.transcript'),
      'needsConfirmation' => __('shop.estelam.needs_confirmation'),
      'noResult' => __('shop.estelam.no_result'),
      'convert' => __('shop.estelam.convert'),
      'qty' => __('shop.common.qty'),
      'toman' => __('shop.common.toman'),
      'failed' => __('shop.new_order.processing_failed'),
  ]);
  document.getElementById('estelam-voice').addEventListener('submit', async (event) => {
      event.preventDefault();
      const box = document.getElementById('estelam-voice-result');
      box.textContent = '…';
      try {
          const response = await fetch(@js(route('estelam.analyze')), {
              method: 'POST',
              headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json'},
              body: new FormData(event.target),
          });
          if (!response.ok) throw new Error();
          const data = await response.json();
          box.replaceChildren();
          const head = document.createElement('p');
          head.textContent = estelamText.transcript + ': ' + data.transcript + ' — ' + estelamText.needsConfirmation;
          box.append(head);
          if (!data.items.length) {
              const empty = document.createElement('p');
              empty.textContent = estelamText.noResult;
              box.append(empty);
          }
          for (const item of data.items) {
              const form = document.createElement('form');
              form.method = 'post';
              form.action = @js(route('estelam.convert'));
              const add = (name, value, type = 'hidden') => {
                  const input = document.createElement('input');
                  input.type = type; input.name = name; input.value = value;
                  form.append(input);
                  return input;
              };
              add('_token', document.querySelector('meta[name=csrf-token]').content);
              add('price_item_id', item.id);
              add('key', crypto.randomUUID());
              if (data.inquiry_id) add('inquiry_id', data.inquiry_id);
              const label = document.createElement('span');
              label.textContent = item.name + ' · ' + item.code + ' · ' + Number(item.price).toLocaleString('fa-IR') + ' ' + estelamText.toman;
              form.append(label);
              const qty = add('qty', 1, 'number');
              qty.min = 1; qty.required = true; qty.setAttribute('aria-label', estelamText.qty);
              const button = document.createElement('button');
              button.textContent = estelamText.convert;
              form.append(button);
              box.append(form);
          }
      } catch (error) {
          box.textContent = estelamText.failed;
      }
  });
  </script>
  @endif
</article>
@endif

<article>
  <h2>{{ __('shop.estelam.lists') }}</h2>
  @if($canEdit)
  <form method="post" action="{{ route('estelam.lists.store') }}">@csrf
    <input name="supplier_name" required placeholder="{{ __('shop.estelam.supplier') }}">
    <input name="title" required placeholder="{{ __('shop.estelam.list_title') }}">
    <button>{{ __('shop.estelam.add_list') }}</button>
  </form>
  @endif
  @foreach($priceLists as $list)
  <details @if($loop->first) open @endif>
    <summary>{{ $list->supplier_name }} — {{ $list->title }} ·
      {{ $list->active ? __('shop.estelam.active') : __('shop.estelam.inactive') }} ·
      {{ __('shop.estelam.items_count', ['count' => $fa(($priceItems->get($list->id) ?? collect())->count())]) }} ·
      {{ __('shop.estelam.updated_at', ['time' => substr((string) $list->updated_at, 0, 16)]) }}</summary>
    @if($canEdit)
    <form method="post" action="{{ route('estelam.lists.toggle', $list->id) }}">@csrf
      <input type="hidden" name="active" value="{{ $list->active ? 0 : 1 }}">
      <button>{{ $list->active ? __('shop.estelam.deactivate') : __('shop.estelam.activate') }}</button>
    </form>
    @endif
    @foreach($priceItems->get($list->id, []) as $item)
    <p>{{ $item->code }} · {{ $item->name }} · {{ $fa($item->price) }} {{ __('shop.common.toman') }} / {{ $item->unit ?: __('shop.common.unit') }} ·
      {{ __('shop.common.stock') }} {{ $item->stock === null ? __('shop.estelam.stock_unknown') : $fa($item->stock) }} ·
      {{ $item->active ? __('shop.estelam.active') : __('shop.estelam.inactive') }} ·
      <a href="?tab=estelam&item={{ $item->id }}">{{ __('shop.estelam.history') }}</a>
      @if($canEdit)
      <form method="post" action="{{ route('estelam.items.toggle', $item->id) }}" style="display:inline">@csrf
        <input type="hidden" name="active" value="{{ $item->active ? 0 : 1 }}">
        <button>{{ $item->active ? __('shop.estelam.deactivate') : __('shop.estelam.activate') }}</button>
      </form>
      @endif
    </p>
    @endforeach
  </details>
  @endforeach
</article>

@if($historyItem)
<article>
  <h2>{{ __('shop.estelam.history') }} — {{ $historyItem->name }} ({{ $historyItem->code }})</h2>
  @forelse($priceHistory as $entry)
  <p>{{ $entry->old_price === null
      ? __('shop.estelam.history_first', ['new' => $fa($entry->new_price), 'source' => __('shop.estelam.source_'.$entry->source), 'time' => substr((string) $entry->created_at, 0, 16)])
      : __('shop.estelam.history_line', ['old' => $fa($entry->old_price), 'new' => $fa($entry->new_price), 'source' => __('shop.estelam.source_'.$entry->source), 'time' => substr((string) $entry->created_at, 0, 16)]) }}</p>
  @empty
  <p>{{ __('shop.estelam.history_empty') }}</p>
  @endforelse
</article>
@endif

@if($canEdit && $priceLists->isNotEmpty())
<article>
  <h2>{{ __('shop.estelam.import_title') }}</h2>
  <p><small>{{ __('shop.estelam.import_help') }}</small></p>
  <p><code dir="ltr">code,name,price,stock,unit</code></p>
  <form method="post" action="{{ route('estelam.import.preview') }}" enctype="multipart/form-data">@csrf
    <label>{{ __('shop.estelam.choose_list') }}
      <select name="price_list_id" required>
        @foreach($priceLists as $list)<option value="{{ $list->id }}">{{ $list->supplier_name }} — {{ $list->title }}</option>@endforeach
      </select></label>
    <label>{{ __('shop.estelam.import_file') }}<input name="csv" type="file" accept=".csv,.xlsx" required></label>
    <button>{{ __('shop.estelam.preview') }}</button>
  </form>

  @if($importPreview)
  @php $previewList = $priceLists->firstWhere('id', $importPreview['list_id']); @endphp
  <h3>{{ __('shop.estelam.preview_title', ['list' => $previewList?->title]) }}</h3>
  @foreach($importPreview['preview']['valid'] as $row)
  <p>{{ __('shop.estelam.row', ['line' => $fa($row['_line'])]) }} · {{ $row['code'] }} · {{ $row['name'] }} ·
    {{ __('shop.estelam.action_'.$row['action']) }} ·
    @if($row['old_price'] !== null){{ __('shop.estelam.old_price') }} {{ $fa($row['old_price']) }} ← @endif
    {{ __('shop.estelam.new_price') }} {{ $fa($row['new_price']) }} {{ __('shop.common.toman') }}</p>
  @endforeach
  @if($importPreview['preview']['errors'])
  <h3>{{ __('shop.estelam.errors_title') }}</h3>
  @foreach($importPreview['preview']['errors'] as $error)
  <p class="error">{{ __('shop.estelam.row', ['line' => $fa($error['line'])]) }} · {{ $error['code'] }} · {{ $error['message'] }}</p>
  @endforeach
  @else
  <p>{{ __('shop.estelam.no_errors') }}</p>
  @endif
  <form method="post" action="{{ route('estelam.import.apply') }}">@csrf
    <button>{{ __('shop.estelam.apply_import') }}</button>
  </form>
  <form method="post" action="{{ route('estelam.import.cancel') }}">@csrf
    <button>{{ __('shop.estelam.cancel_preview') }}</button>
  </form>
  @endif

  <details>
    <summary>{{ __('shop.estelam.add_item') }}</summary>
    <form method="post" action="{{ route('estelam.items.store') }}">@csrf
      <label>{{ __('shop.estelam.choose_list') }}
        <select name="price_list_id" required>
          @foreach($priceLists as $list)<option value="{{ $list->id }}">{{ $list->supplier_name }} — {{ $list->title }}</option>@endforeach
        </select></label>
      <input name="code" required placeholder="{{ __('shop.estelam.code') }}">
      <input name="name" required placeholder="{{ __('shop.estelam.item_name') }}">
      <input name="price" required inputmode="numeric" placeholder="{{ __('shop.common.price') }}">
      <input name="stock" inputmode="numeric" placeholder="{{ __('shop.common.stock') }}">
      <input name="unit" placeholder="{{ __('shop.estelam.unit') }}">
      <button>{{ __('shop.estelam.save_item') }}</button>
    </form>
  </details>
</article>
@endif

<article>
  <h2>{{ __('shop.estelam.unanswered_title') }}</h2>
  @forelse($unanswered as $inquiry)
  <p>{{ $inquiry->query_text }} · {{ __('shop.channels.'.$inquiry->channel_kind) }} ·
    {{ __('shop.estelam.status_'.$inquiry->status) }} · {{ substr((string) $inquiry->created_at, 0, 16) }}
    @if($canEdit)
    <form method="post" action="{{ route('estelam.inquiries.resolve', $inquiry->id) }}" style="display:inline">@csrf
      <button>{{ __('shop.estelam.resolve') }}</button>
    </form>
    @endif
  </p>
  @empty
  <p>{{ __('shop.estelam.unanswered_empty') }}</p>
  @endforelse
  <h2>{{ __('shop.estelam.recent_title') }}</h2>
  @foreach($recentInquiries as $inquiry)
  <p>{{ $inquiry->query_text }} · {{ __('shop.channels.'.$inquiry->channel_kind) }} ·
    {{ __('shop.estelam.status_'.$inquiry->status) }}@if($inquiry->order_id) · {{ __('shop.common.order_number') }} {{ $fa($inquiry->order_id) }}@endif ·
    {{ substr((string) $inquiry->created_at, 0, 16) }}</p>
  @endforeach
</article>
