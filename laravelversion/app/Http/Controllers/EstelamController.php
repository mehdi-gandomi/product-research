<?php

namespace App\Http\Controllers;

use App\EstelamYar;
use App\PersianText;
use App\SpeechTranscriber;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

class EstelamController extends Controller
{
    private function module(Request $request, bool $adminOnly = false): EstelamYar
    {
        abort_unless($request->user()?->shop_id, 403);
        abort_unless($adminOnly
            ? $request->user()->role === 'admin'
            : in_array($request->user()->role, ['admin', 'sales']), 403);

        return new EstelamYar(new Store($request->user()->shop_id));
    }

    public function toggle(Request $request)
    {
        $module = $this->module($request, adminOnly: true);
        $module->setEnabled($request->boolean('enabled'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeList(Request $request)
    {
        $module = $this->module($request);
        $fields = $request->validate([
            'supplier_name' => 'required|string|max:120',
            'title' => 'required|string|max:160',
        ]);
        $module->createList($fields['supplier_name'], $fields['title']);

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleList(Request $request, int $id)
    {
        $this->module($request)->setListActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeItem(Request $request)
    {
        $module = $this->module($request);
        $fields = $request->validate([
            'price_list_id' => 'required|integer',
            'code' => 'required|string|max:80',
            'name' => 'required|string|max:200',
            'price' => 'required|string|max:30',
            'stock' => 'nullable|string|max:20',
            'unit' => 'nullable|string|max:40',
        ]);
        $module->upsertItem($fields['price_list_id'], $fields, 'manual');

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleItem(Request $request, int $id)
    {
        $this->module($request)->setItemActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function previewImport(Request $request)
    {
        $module = $this->module($request);
        $fields = $request->validate([
            'price_list_id' => 'required|integer',
            'csv' => 'required|file|max:2048',
        ]);
        $rows = $module->parseSpreadsheet($request->file('csv'));
        $preview = $module->previewImport($fields['price_list_id'], $rows);
        session()->put('estelam_import', [
            'list_id' => $fields['price_list_id'], 'rows' => $rows, 'preview' => $preview,
        ]);

        return redirect()->route('store', ['tab' => 'estelam']);
    }

    public function applyImport(Request $request)
    {
        $module = $this->module($request);
        $pending = session()->pull('estelam_import');
        abort_unless(is_array($pending), 404);
        $result = $module->applyImport($pending['list_id'], $pending['rows']);

        return redirect()->route('store', ['tab' => 'estelam'])->with('success', __('shop.estelam.import_done', [
            'created' => $result['created'], 'updated' => $result['updated'],
            'unchanged' => $result['unchanged'], 'errors' => count($result['errors']),
        ]));
    }

    public function cancelImport(Request $request)
    {
        $this->module($request);
        session()->forget('estelam_import');

        return redirect()->route('store', ['tab' => 'estelam']);
    }

    public function convert(Request $request)
    {
        $module = $this->module($request);
        abort_unless($module->enabled(), 403);
        $fields = $request->validate([
            'price_item_id' => 'required|integer',
            'qty' => 'required|integer|min:1|max:100000',
            'key' => 'required|uuid',
            'name' => 'nullable|string|max:120',
            'mobile' => 'nullable|string|max:20',
            'inquiry_id' => 'nullable|integer',
        ]);
        $mobile = isset($fields['mobile'])
            ? (string) PersianText::parseInteger($fields['mobile']) : null;
        if ($mobile !== null && $mobile !== '' && ! preg_match('/^09[0-9]{9}$/', $mobile)) {
            throw ValidationException::withMessages(['mobile' => __('shop.estelam.error_qty')]);
        }
        $orderId = $module->convert(
            $fields['price_item_id'], $fields['qty'], 'website', $fields['key'],
            name: $fields['name'] ?? null, mobile: $mobile ?: null,
            inquiryId: $fields['inquiry_id'] ?? null,
        );

        return redirect()->route('store', ['q' => $orderId])
            ->with('success', __('shop.messages.order_registered'));
    }

    public function resolveInquiry(Request $request, int $id)
    {
        $module = $this->module($request);
        $module->store->rows('price_inquiries')->where('id', $id)
            ->whereIn('status', ['unanswered', 'ambiguous', 'needs_human'])
            ->update(['status' => 'resolved', 'updated_at' => now()]);

        return back()->with('success', __('shop.messages.saved'));
    }

    /**
     * Voice/text inquiry search for the panel. Audio is transcribed with the
     * existing STT and only searched: a human confirms code and quantity,
     * nothing is ordered automatically from a voice note.
     */
    public function analyze(Request $request)
    {
        $module = $this->module($request);
        abort_unless($module->enabled(), 403);
        $fields = $request->validate([
            'text' => 'required_without:audio|nullable|string|max:1000',
            'audio' => 'nullable|file|mimes:wav,mp3,m4a,ogg,webm,oga,mp4|max:10240',
        ]);
        $voice = $request->hasFile('audio');
        $transcript = $voice
            ? SpeechTranscriber::transcribe($request->file('audio'))
            : trim((string) ($fields['text'] ?? ''));
        $query = $this->searchableQuery($transcript);
        $items = $module->search($query);
        $inquiryId = null;
        if ($voice) {
            $inquiryId = $module->store->add('price_inquiries', [
                'channel_kind' => 'website', 'query_text' => mb_substr($transcript, 0, 500),
                'normalized' => PersianText::normalize($transcript),
                'status' => 'needs_human',
                'price_item_id' => $items->count() === 1 ? $items->first()->id : null,
                'result_count' => $items->count(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [
            'transcript' => $transcript,
            'query' => $query,
            'voice' => $voice,
            'needs_confirmation' => $voice,
            'inquiry_id' => $inquiryId,
            'items' => $items->map(fn ($item) => [
                'id' => $item->id, 'code' => $item->code, 'name' => $item->name,
                'price' => (int) $item->price, 'unit' => $item->unit,
                'stock' => $module->availableStock($item),
                'supplier' => $item->supplier_name,
                'updated_at' => substr((string) $item->updated_at, 0, 16),
            ])->values(),
        ];
    }

    private function searchableQuery(string $transcript): string
    {
        $filler = ['استعلام', 'قیمت', 'چنده', 'چقدر', 'چند', 'است', 'میخوام', 'می خواهم', 'لطفا', 'سلام', 'موجودی', 'دارید', 'داره'];
        $words = array_filter(
            explode(' ', PersianText::normalize($transcript)),
            fn ($word) => ! in_array($word, $filler, true)
        );
        $query = trim(implode(' ', $words));

        return $query !== '' ? $query : $transcript;
    }

    // ---- Public web inquiry (signed link, like the customer order form) ----

    public function webForm(Request $request, int $shop)
    {
        $module = new EstelamYar(new Store($shop));
        abort_unless($module->enabled(), 404);

        return view('inquiry', [
            'shop' => $shop, 'results' => null, 'query' => '', 'module' => $module,
            'searchUrl' => URL::temporarySignedRoute('inquiry.search', now()->addDays(7), ['shop' => $shop]),
            'orderUrl' => URL::temporarySignedRoute('inquiry.order', now()->addDays(7), ['shop' => $shop]),
        ]);
    }

    public function webSearch(Request $request, int $shop)
    {
        $module = new EstelamYar(new Store($shop));
        abort_unless($module->enabled(), 404);
        $fields = $request->validate(['q' => 'required|string|max:200', 'key' => 'required|uuid']);
        $result = $module->inquire($fields['q'], 'website', externalKey: 'web:'.$fields['key']);

        return view('inquiry', [
            'shop' => $shop, 'results' => $result['items'], 'query' => $fields['q'], 'module' => $module,
            'status' => $result['status'], 'inquiryId' => $result['inquiry_id'],
            'searchUrl' => URL::temporarySignedRoute('inquiry.search', now()->addDays(7), ['shop' => $shop]),
            'orderUrl' => URL::temporarySignedRoute('inquiry.order', now()->addDays(7), ['shop' => $shop]),
        ]);
    }

    public function webOrder(Request $request, int $shop)
    {
        $module = new EstelamYar(new Store($shop));
        abort_unless($module->enabled(), 404);
        $fields = $request->validate([
            'price_item_id' => 'required|integer', 'qty' => 'required|integer|min:1|max:1000',
            'name' => 'required|string|max:90', 'mobile' => 'required|regex:/^09[0-9]{9}$/',
            'key' => 'required|uuid', 'inquiry_id' => 'nullable|integer',
        ]);
        $orderId = $module->convert(
            $fields['price_item_id'], $fields['qty'], 'website', $fields['key'],
            name: $fields['name'], mobile: $fields['mobile'],
            inquiryId: $fields['inquiry_id'] ?? null,
        );

        return view('inquiry', [
            'shop' => $shop, 'results' => null, 'query' => '', 'module' => $module,
            'number' => $orderId,
            'searchUrl' => URL::temporarySignedRoute('inquiry.search', now()->addDays(7), ['shop' => $shop]),
            'orderUrl' => URL::temporarySignedRoute('inquiry.order', now()->addDays(7), ['shop' => $shop]),
        ]);
    }
}
