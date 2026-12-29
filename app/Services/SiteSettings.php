<?php

namespace App\Services;

use App\Enums\CryptoNetwork;
use App\Enums\MfsMethod;
use App\Models\Setting;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Site-wide settings that admins edit in the panel.
 *
 * All settings are cached together as one entry, and each request (or queued job)
 * loads that entry at most once.
 */
#[Scoped]
class SiteSettings
{
    private const string CACHE_KEY = 'site-settings';

    /**
     * Keys and passwords. They are stored encrypted and never sent back to the admin form.
     */
    public const array SECRETS = ['trongrid_api_key', 'google_service_account_json', 'telegram_bot_token', 'piprapay_api_key'];

    /**
     * @var array<string, string|null>|null
     */
    private ?array $values = null;

    public function get(string $name): ?string
    {
        return $this->all()[$name] ?? null;
    }

    public function siteName(): string
    {
        return $this->get('site_name') ?? config()->string('app.name');
    }

    /**
     * Community links that have been filled in, keyed by their visible label.
     *
     * @return array<string, string>
     */
    public function socialLinks(): array
    {
        $whatsappNumber = $this->get('whatsapp_number');

        return array_filter([
            __('Telegram channel') => $this->get('telegram_channel_url'),
            __('Telegram group') => $this->get('telegram_group_url'),
            __('WhatsApp') => $whatsappNumber === null ? null : 'https://wa.me/'.ltrim($whatsappNumber, '+'),
            __('Facebook') => $this->get('facebook_url'),
            __('YouTube') => $this->get('youtube_url'),
        ]);
    }

    /**
     * Taka per dollar for bKash and Nagad deposits, or null while not set.
     *
     * @return numeric-string|null
     */
    public function bdtPerUsd(): ?string
    {
        $rate = $this->get('bdt_per_usd');

        return is_numeric($rate) && bccomp($rate, '0', 4) > 0 ? bcadd($rate, '0', 4) : null;
    }

    /**
     * @return numeric-string
     */
    public function mfsMinBdt(): string
    {
        $minimum = $this->get('mfs_min_bdt');

        return is_numeric($minimum) && bccomp($minimum, '0', 2) > 0 ? bcadd($minimum, '0', 2) : '100.00';
    }

    /**
     * @return array{number: string|null, type: string}
     */
    public function mfsAccount(MfsMethod $method): array
    {
        return [
            'number' => $this->get("{$method->value}_number"),
            'type' => $this->get("{$method->value}_account_type") ?? 'personal',
        ];
    }

    /**
     * Decrypts one of the SECRETS, or returns null when it isn't set (or was encrypted with another APP_KEY).
     */
    public function secret(string $name): ?string
    {
        $value = $this->filled($name);

        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * The store's receiving address on a network: the admin setting, else the .env value.
     */
    public function cryptoAddress(CryptoNetwork $network): ?string
    {
        $address = $this->filled("{$network->value}_address") ?? $this->configString("crypto.networks.{$network->value}.address");

        if ($address === null) {
            return null;
        }

        // BSC logs carry lower-case addresses, so compare in lower case.
        return $network === CryptoNetwork::Bep20 ? strtolower($address) : $address;
    }

    public function tronGridApiKey(): ?string
    {
        return $this->secret('trongrid_api_key') ?? $this->configString('crypto.networks.trc20.api_key');
    }

    /**
     * @return numeric-string
     */
    public function cryptoMinimumUsd(): string
    {
        $minimum = $this->filled('crypto_min_usd') ?? config('crypto.min_deposit');

        if (is_int($minimum)) {
            $minimum = (string) $minimum;
        }

        return is_string($minimum) && is_numeric($minimum) && bccomp($minimum, '0', 2) > 0 ? bcadd($minimum, '0', 2) : '5.00';
    }

    /**
     * The service account key as JSON, when it was pasted into the admin settings.
     */
    public function googleServiceAccountJson(): ?string
    {
        return $this->secret('google_service_account_json');
    }

    public function googleSharedDriveId(): ?string
    {
        return $this->filled('google_shared_drive_id') ?? $this->configString('services.google_drive.shared_drive_id');
    }

    public function telegramBotToken(): ?string
    {
        return $this->secret('telegram_bot_token') ?? $this->configString('services.telegram.bot_token');
    }

    public function telegramAdminChatId(): ?string
    {
        return $this->filled('telegram_admin_chat_id') ?? $this->configString('services.telegram.admin_chat_id');
    }

    public function pipraPayBaseUrl(): ?string
    {
        $url = $this->filled('piprapay_base_url') ?? $this->configString('services.piprapay.base_url');

        return $url === null ? null : rtrim($url, '/');
    }

    public function pipraPayApiKey(): ?string
    {
        return $this->secret('piprapay_api_key') ?? $this->configString('services.piprapay.api_key');
    }

    public function downloadLinkHours(): int
    {
        return $this->positiveInteger('download_link_hours', 6);
    }

    public function maxIpsPerDownloadLink(): int
    {
        return $this->positiveInteger('download_max_ips_per_token', 3);
    }

    public function dailyDownloadLimit(): int
    {
        return $this->positiveInteger('download_daily_limit_per_user', 50);
    }

    /**
     * Downloads the whole site serves at the same time. Each one holds a PHP process.
     */
    public function maxDownloadsAtOnce(): int
    {
        return $this->positiveInteger('download_max_at_once', 12);
    }

    public function maxDownloadsAtOncePerCustomer(): int
    {
        return $this->positiveInteger('download_max_at_once_per_user', 2);
    }

    /**
     * @return array<string, string|null>
     */
    public function all(): array
    {
        /** @var array<string, string|null> */
        return $this->values ??= Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => Setting::query()->pluck('value', 'name')->all(),
        );
    }

    private function positiveInteger(string $name, int $default): int
    {
        $value = $this->get($name);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    private function filled(string $name): ?string
    {
        $value = $this->get($name);

        return $value === null || trim($value) === '' ? null : $value;
    }

    private function configString(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * Saves the given settings. SECRETS are encrypted with APP_KEY before they are stored.
     *
     * @param  array<string, string|null>  $values
     */
    public function save(array $values): void
    {
        $rows = [];

        foreach ($values as $name => $value) {
            if (in_array($name, self::SECRETS, true) && filled($value)) {
                $value = Crypt::encryptString($value);
            }

            $rows[] = ['name' => $name, 'value' => $value];
        }

        Setting::query()->upsert($rows, uniqueBy: ['name'], update: ['value']);

        Cache::forget(self::CACHE_KEY);
        $this->values = null;
    }
}
