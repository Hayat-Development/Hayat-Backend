<?php

namespace App\Support;

use RuntimeException;

final class NationalIdProtector
{
    public function fingerprint(string $nationalId): string
    {
        $key = (string) config('hayat.identity_hash_key');

        if ($key === '') {
            throw new RuntimeException('HAYAT_IDENTITY_HASH_KEY or APP_KEY must be configured.');
        }

        return hash_hmac('sha256', $nationalId, $key);
    }

    public function mask(string $nationalId): string
    {
        return str_repeat('*', max(strlen($nationalId) - 4, 0)).substr($nationalId, -4);
    }
}
