<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A TRON address in its usual Base58Check form ("T" + 33 characters). The checksum is
 * verified too, so a typo or a truncated paste is refused instead of sending customers'
 * money to an address nobody controls.
 */
class TronAddress implements ValidationRule
{
    private const string ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('This is not a valid TRON address. Copy it from your wallet instead of typing it.');
        }
    }

    public static function isValid(string $address): bool
    {
        if (preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) !== 1) {
            return false;
        }

        $number = '0';
        foreach (str_split($address) as $character) {
            $digit = strpos(self::ALPHABET, $character);

            if ($digit === false) {
                return false;
            }

            $number = bcadd(bcmul($number, '58'), (string) $digit);
        }

        $bytes = '';
        while (bccomp($number, '0') > 0) {
            $bytes = chr((int) bcmod($number, '256') & 0xFF).$bytes;
            $number = bcdiv($number, '256', 0);
        }

        // 0x41 network byte + 20-byte account + 4-byte checksum (first bytes of a double SHA-256).
        if (strlen($bytes) !== 25 || $bytes[0] !== "\x41") {
            return false;
        }

        $checksum = substr(hash('sha256', hash('sha256', substr($bytes, 0, 21), true), true), 0, 4);

        return hash_equals($checksum, substr($bytes, 21));
    }
}
