<?php

namespace App;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ChannelConnection
{
    public const CHANNELS = ['instagram', 'telegram', 'bale', 'whatsapp'];

    public static function read(Store $store, string $channel): array
    {
        if (! in_array($channel, self::CHANNELS, true)) {
            return [];
        }
        $cipher = $store->rows('settings')->where('key', 'channel.'.$channel)->value('value');
        if ($cipher !== null) {
            try {
                return json_decode(Crypt::decryptString($cipher), true) ?: [];
            } catch (DecryptException) {
                return [];
            }
        }
        if ($store->shop !== config('services.social.shop')) {
            return [];
        }

        return ['secret' => config("services.social.$channel"), 'verify' => config('services.social.verify'), 'token' => config("services.social.tokens.$channel"), 'endpoint' => config("services.social.endpoints.$channel")];
    }

    public static function save(Store $store, string $channel, array $settings): void
    {
        abort_unless(in_array($channel, self::CHANNELS, true), 404);
        DB::table('settings')->updateOrInsert(['shop_id' => $store->shop, 'key' => 'channel.'.$channel], ['value' => Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR))]);
    }
}
