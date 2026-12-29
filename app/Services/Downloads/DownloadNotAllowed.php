<?php

namespace App\Services\Downloads;

use RuntimeException;

class DownloadNotAllowed extends RuntimeException
{
    public static function notAvailable(): self
    {
        return new self('This file is not available.');
    }

    public static function banned(?string $reason): self
    {
        return new self(filled($reason) ? "Your account cannot download files: {$reason}" : 'Your account cannot download files. Please contact support.');
    }

    public static function notOwned(): self
    {
        return new self('Buy this file to download it.');
    }

    public static function dailyLimitReached(int $limit): self
    {
        return new self("You have reached today's limit of {$limit} downloads. Please try again tomorrow.");
    }

    public static function tooManyAtOnce(int $limit): self
    {
        return new self($limit === 1
            ? 'You already have a download running. Wait for it to finish, then try again.'
            : "You already have {$limit} downloads running. Wait for one to finish, then try again. If you use a download manager, set it to {$limit} connections.");
    }

    public static function serverBusy(): self
    {
        return new self('Many customers are downloading right now. Please try again in a few minutes.');
    }
}
