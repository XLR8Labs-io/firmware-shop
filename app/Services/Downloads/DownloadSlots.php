<?php

namespace App\Services\Downloads;

use App\Services\SiteSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Limits how many downloads run at the same time, for the whole site and per customer.
 *
 * Every running download holds a PHP process on the server until it ends, and the hosting
 * plan only allows a small number of them. Without a cap, enough large downloads at once
 * would leave no process free for the store, sign-in and payments.
 *
 * A slot is a cache entry that expires on its own, so a download that dies without
 * releasing its slot frees it a few minutes later.
 */
class DownloadSlots
{
    /**
     * How long a slot lasts without being renewed. Running downloads renew theirs.
     */
    private const int SECONDS = 300;

    public function __construct(private SiteSettings $settings) {}

    /**
     * Takes one of the customer's slots and one of the site's.
     *
     * @return array<string, string> the slots held (cache key => owner), to renew and release
     *
     * @throws DownloadNotAllowed when the customer or the site is at its limit
     */
    public function acquire(int $userId): array
    {
        $owner = Str::random(20);
        $customerLimit = $this->settings->maxDownloadsAtOncePerCustomer();

        $customerSlot = $this->take("download-slot:user:{$userId}", $customerLimit, $owner);

        if ($customerSlot === null) {
            throw DownloadNotAllowed::tooManyAtOnce($customerLimit);
        }

        $siteSlot = $this->take('download-slot:site', $this->settings->maxDownloadsAtOnce(), $owner);

        if ($siteSlot === null) {
            $this->release([$customerSlot => $owner]);

            throw DownloadNotAllowed::serverBusy();
        }

        return [$customerSlot => $owner, $siteSlot => $owner];
    }

    /**
     * Keeps the slots of a download that is still running.
     *
     * @param  array<string, string>  $slots
     */
    public function renew(array $slots): void
    {
        foreach ($slots as $key => $owner) {
            Cache::put($key, $owner, self::SECONDS);
        }
    }

    /**
     * @param  array<string, string>  $slots
     */
    public function release(array $slots): void
    {
        foreach ($slots as $key => $owner) {
            // A slot that expired may already belong to another download.
            if (Cache::get($key) === $owner) {
                Cache::forget($key);
            }
        }
    }

    private function take(string $prefix, int $limit, string $owner): ?string
    {
        for ($number = 1; $number <= $limit; $number++) {
            if (Cache::add("{$prefix}:{$number}", $owner, self::SECONDS)) {
                return "{$prefix}:{$number}";
            }
        }

        return null;
    }
}
