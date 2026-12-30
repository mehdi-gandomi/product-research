<?php

namespace App\Filament\Widgets;

use App\Models\Order;
use App\Store;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Str;

class Orders extends TableWidget
{
    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table->heading(fn () => __('shop.filament.latest_orders'))
            ->headerActions([
                Action::make('createOrder')->label(fn () => __('shop.filament.new_order'))->visible(fn () => auth()->user()->role !== 'finance')->schema([
                    TextInput::make('channel_kind')->label(fn () => __('shop.common.channel'))->datalist(['instagram', 'telegram', 'whatsapp', 'bale', 'eitaa'])->required(),
                    TextInput::make('title')->label(fn () => __('shop.filament.order_title'))->required(),
                    TextInput::make('amount')->label(fn () => __('shop.common.amount_toman'))->integer()->minValue(1)->required(),
                    TextInput::make('name')->label(fn () => __('shop.filament.customer_name')),
                    TextInput::make('mobile')->label(fn () => __('shop.common.mobile')),
                    Select::make('product_id')->label(fn () => __('shop.filament.reserve_product'))->options(fn () => (new Store(auth()->user()->shop_id))->rows('products')->pluck('name', 'id'))->searchable(),
                    TextInput::make('qty')->label(fn () => __('shop.common.qty'))->default(1)->integer()->minValue(1)->required(),
                    Hidden::make('external_id')->default(fn () => (string) Str::uuid()),
                ])->action(function (array $data) {
                    abort_if(auth()->user()->role === 'finance', 403);
                    (new Store(auth()->user()->shop_id))->apply('order', $data);
                    Notification::make()->title(__('shop.messages.order_saved'))->success()->send();
                }),
                Action::make('export')->label(fn () => __('shop.orders.export_csv'))->url('/api/export.csv'),
            ])->records(function () {
                return Order::ledger((int) auth()->user()->shop_id)->latest('id')->limit(15)->get()->keyBy('id')->map->toArray();
            })->emptyStateHeading(fn () => __('shop.filament.empty'))->recordUrl(fn (array $record) => route('store', ['q' => $record['id']]))->paginated(false)->columns([
                TextColumn::make('id')->label(fn () => __('shop.filament.number')),
                TextColumn::make('title')->label(fn () => __('shop.tabs.orders')),
                TextColumn::make('channel_kind')->label(fn () => __('shop.common.channel')),
                TextColumn::make('amount')->numeric()->label(fn () => __('shop.common.amount')),
                TextColumn::make('balance')->numeric()->label(fn () => __('shop.common.balance')),
                TextColumn::make('stage')->formatStateUsing(fn ($state) => Order::stageLabel($state))->badge()->label(fn () => __('shop.common.stage')),
                TextColumn::make('next_action')->label(fn () => __('shop.common.next_action')),
            ]);
    }
}
