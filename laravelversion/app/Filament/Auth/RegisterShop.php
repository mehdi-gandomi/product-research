<?php

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Auth\Pages\Register;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

class RegisterShop extends Register
{
    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('shop_name')->label(fn () => __('shop.filament.shop_name'))->required()->maxLength(100),
            $this->getNameFormComponent()->label(fn () => __('shop.filament.manager_name')),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent()->minLength(12),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): User
    {
        return DB::transaction(function () use ($data) {
            $shopId = DB::table('shops')->insertGetId(['name' => $data['shop_name']]);
            $owner = new User;
            $owner->fill(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $owner->shop_id = $shopId;
            $owner->role = 'admin';
            $owner->save();

            return $owner;
        });
    }
}
