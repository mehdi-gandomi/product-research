<?php

namespace App\Http\Controllers;

use App\DirectYar;
use App\Store;
use Illuminate\Http\Request;

class DirectController extends Controller
{
    private function module(Request $request, bool $adminOnly = false): DirectYar
    {
        abort_unless($request->user()?->shop_id, 403);
        abort_unless($adminOnly
            ? $request->user()->role === 'admin'
            : in_array($request->user()->role, ['admin', 'sales']), 403);

        return new DirectYar(new Store($request->user()->shop_id));
    }

    public function toggle(Request $request)
    {
        $this->module($request, adminOnly: true)->setEnabled($request->boolean('enabled'));

        return back()->with('success', __('shop.messages.saved'));
    }

    public function settings(Request $request)
    {
        $fields = $request->validate([
            'follow_gate' => 'nullable|boolean',
            'rate_per_min' => 'required|integer|min:1|max:600',
            'deposit_percent' => 'required|integer|min:0|max:100',
        ]);
        $this->module($request, adminOnly: true)->saveSettings(
            $request->boolean('follow_gate'),
            $fields['rate_per_min'],
            $fields['deposit_percent'],
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function storeRule(Request $request)
    {
        $fields = $request->validate([
            'name' => 'required|string|max:60',
            'keywords' => 'required|string|max:300',
            'product_id' => 'required|integer',
            'media_id' => 'nullable|digits_between:1,32',
            'match_type' => 'required|in:exact,contains',
            'follow_gate' => 'nullable|boolean',
        ]);
        $this->module($request)->createRule(
            $fields['name'],
            preg_split('/[,،]/u', $fields['keywords']) ?: [],
            $fields['product_id'],
            $fields['media_id'] ?? null,
            $fields['match_type'],
            $request->boolean('follow_gate'),
        );

        return back()->with('success', __('shop.messages.saved'));
    }

    public function toggleRule(Request $request, int $id)
    {
        $this->module($request)->setRuleActive($id, $request->boolean('active'));

        return back()->with('success', __('shop.messages.saved'));
    }

    /**
     * Panel simulator: ready scenarios and free text run the real flow with
     * a fake customer. Nothing is sent to Meta or to any real page.
     */
    public function simulate(Request $request)
    {
        $module = $this->module($request);
        $fields = $request->validate([
            'scenario' => 'required|in:comment_price,choose_variant,unavailable,follow_gate,human,window_expired,free_text',
            'text' => 'required_if:scenario,free_text|nullable|string|max:500',
        ]);
        $result = $module->simulate($fields['scenario'], $fields['text'] ?? null);
        session()->flash('direct_simulator', $result);

        return redirect()->route('store', ['tab' => 'direct']);
    }
}
