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
        return $table->heading('آخرین سفارش‌ها')
            ->headerActions([
                Action::make('createOrder')->label('سفارش جدید')->visible(fn () => auth()->user()->role !== 'finance')->schema([
                    TextInput::make('channel_kind')->label('کانال')->datalist(['instagram', 'telegram', 'whatsapp', 'bale', 'eitaa'])->required(),
                    TextInput::make('title')->label('عنوان سفارش')->required(),
                    TextInput::make('amount')->label('مبلغ به تومان')->integer()->minValue(1)->required(),
                    TextInput::make('name')->label('نام مشتری'),
                    TextInput::make('mobile')->label('موبایل'),
                    Select::make('product_id')->label('رزرو کالا')->options(fn () => (new Store(auth()->user()->shop_id))->rows('products')->pluck('name', 'id'))->searchable(),
                    TextInput::make('qty')->label('تعداد')->default(1)->integer()->minValue(1)->required(),
                    Hidden::make('external_id')->default(fn () => (string) Str::uuid()),
                ])->action(function (array $data) {
                    abort_if(auth()->user()->role === 'finance', 403);
                    (new Store(auth()->user()->shop_id))->apply('order', $data);
                    Notification::make()->title('سفارش ذخیره شد')->success()->send();
                }),
                Action::make('export')->label('خروجی CSV')->url('/api/export.csv'),
            ])->records(function () {
                return Order::ledger((int) auth()->user()->shop_id)->latest('id')->limit(15)->get()->keyBy('id')->map->toArray();
            })->emptyStateHeading('سفارشی دریافت نشد')->recordUrl(fn (array $record) => route('store', ['q' => $record['id']]))->paginated(false)->columns([
                TextColumn::make('id')->label('شماره'),
                TextColumn::make('title')->label('سفارش'),
                TextColumn::make('channel_kind')->label('کانال'),
                TextColumn::make('amount')->numeric()->label('مبلغ'),
                TextColumn::make('balance')->numeric()->label('مانده'),
                TextColumn::make('stage')->formatStateUsing(fn ($state) => Order::STAGES[$state] ?? $state)->badge()->label('مرحله'),
                TextColumn::make('next_action')->label('اقدام بعدی'),
            ]);
    }
}
