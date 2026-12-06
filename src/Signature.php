<?php

namespace Hanzalah\StripeEventGuard;

/**
 * Stripe-Signature check, following docs.stripe.com/webhooks.
 * Signed text is "t.payload", HMAC-SHA256 with the whole whsec_ string as the key.
 * Only v1 entries count. v0 and the debug entries (secret, destination, payload) are ignored.
 */
final class Signature
{
    /**
     * @param  array<int, string>  $secrets
     */
    public static function verify(string $payload, ?string $header, array $secrets, int $tolerance = 300, ?int $now = null): bool
    {
        if ($header === null || $header === '' || $secrets === []) {
            return false;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            if ($pair[0] === 't' && ctype_digit($pair[1])) {
                $timestamp = (int) $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || $signatures === []) {
            return false;
        }

        if ($tolerance > 0 && abs(($now ?? time()) - $timestamp) > $tolerance) {
            return false;
        }

        foreach ($secrets as $secret) {
            $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function sign(string $payload, string $secret, ?int $timestamp = null): string
    {
        $timestamp ??= time();

        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    }
}
