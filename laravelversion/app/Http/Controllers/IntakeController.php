<?php

namespace App\Http\Controllers;

use App\Spreadsheet;
use App\Store;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IntakeController extends Controller
{
    public function approval(Request $request, int $shop, int $order, int $version)
    {
        $s = new Store($shop);
        $proposal = $s->rows('order_versions')->where('order_id', $order)->where('version', $version)->where('status', 'pending')->first() ?? abort(410);
        $current = $s->rows('orders')->find($order) ?? abort(404);
        if ($request->isMethod('post')) {
            $s->apply('confirm', ['id' => $order, 'version' => $version]);

            return response(__('shop.messages.approval_registered'));
        }

        return view('approval', ['proposal' => json_decode($proposal->snapshot), 'order' => $current]);
    }

    public function form(Request $request, int $shop)
    {
        $store = new Store($shop);
        $products = $store->rows('products')->where('active', 1)->where('price', '>', 0)->get();

        return view('intake', compact('products'));
    }

    public function submit(Request $request, int $shop)
    {
        $fields = $request->validate(['name' => 'required|string|max:90', 'mobile' => 'required|regex:/^09[0-9]{9}$/', 'product_id' => 'required|integer', 'qty' => 'required|integer|min:1|max:10', 'key' => 'required|uuid']);
        $store = new Store($shop);
        $id = DB::transaction(function () use ($store, $fields) {
            $product = $store->rows('products')->where('active', 1)->find($fields['product_id']) ?? abort(404);

            return $store->apply('order', $fields + ['title' => $product->name, 'channel_kind' => 'website', 'amount' => $fields['qty'] * $product->price, 'external_id' => $fields['key']]);
        });

        return back()->with('number', $id);
    }

    public function upload(Request $request)
    {
        abort_unless($request->user()->role === 'admin' && $request->user()->shop_id, 403);
        $request->validate(['csv' => 'required|file|max:2048', 'type' => 'required|in:catalog,woocommerce']);
        $store = new Store($request->user()->shop_id);
        $file = Spreadsheet::open($request->file('csv'));
        $header = fgetcsv($file, 0, ',', '"', '');
        $store->check(is_array($header), __('shop.errors.empty_file'));
        $header = array_map(fn ($key) => trim(str_replace("\xEF\xBB\xBF", '', $key)), $header);
        $catalog = $request->input('type') === 'catalog';
        $expected = $catalog ? ['sku', 'name', 'price', 'stock'] : ['order_id', 'title', 'amount', 'name', 'mobile'];
        $store->check(! array_diff($expected, $header) && count(array_unique($header)) === count($header), __('shop.errors.invalid_columns'));
        $count = DB::transaction(function () use ($file, $header, $catalog, $store) {
            $count = 0;
            while (($values = fgetcsv($file, 0, ',', '"', '')) !== false) {
                if ($values === [null]) {
                    continue;
                }
                $store->check(count($values) === count($header) && ++$count <= 1000, __('shop.errors.invalid_row'));
                $data = array_combine($header, array_map('trim', $values));
                if ($catalog) {
                    $validated = validator($data, ['sku' => 'required|string|max:80', 'name' => 'required|string|max:150', 'price' => 'integer|required|min:1|max:999999999999', 'stock' => 'required|integer|min:0'])->validate();
                    $product = $store->rows('products')->where('sku', $validated['sku'])->first();
                    if ($product) {
                        $reserved = $store->rows('reservations')->where('product_id', $product->id)->where('status', 'active')->sum('qty');
                        $store->check($validated['stock'] >= $reserved, __('shop.errors.stock_below_reserved'));
                        $store->rows('products')->where('id', $product->id)->update($validated);
                    } else {
                        $store->apply('product', $validated);
                    }
                } else {
                    $store->apply('order', ['channel_kind' => 'woocommerce', 'external_id' => $data['order_id'], 'qty' => 1, 'title' => $data['title'], 'name' => $data['name'], 'mobile' => $data['mobile'] ?: null, 'amount' => $data['amount']]);
                }
            }

            return $count;
        });

        return back()->with('success', __('shop.messages.rows_processed', ['count' => $count]));
    }
}
