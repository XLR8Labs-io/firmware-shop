<?php

namespace App\Enums;

use App\Services\SiteSettings;
use Filament\Support\Contracts\HasLabel;

enum CryptoNetwork: string implements HasLabel
{
    case Trc20 = 'trc20';

    case Bep20 = 'bep20';

    public function getLabel(): string
    {
        return (string) config("crypto.networks.{$this->value}.label");
    }

    public function address(): ?string
    {
        return app(SiteSettings::class)->cryptoAddress($this);
    }
}
