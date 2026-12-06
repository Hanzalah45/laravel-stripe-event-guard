<?php

namespace Hanzalah\StripeEventGuard\Tests;

use Hanzalah\StripeEventGuard\Signature;
use PHPUnit\Framework\TestCase as Base;

class SignatureTest extends Base
{
    // Header made with stripe-node webhooks.generateTestHeaderString for this body, secret and time.
    private const BODY = "{\n  \"id\": \"evt_1TestVector0001\",\n  \"object\": \"event\",\n  \"api_version\": \"2026-11-17\",\n  \"created\": 1796000000,\n  \"livemode\": false,\n  \"type\": \"invoice.paid\",\n  \"data\": {\n    \"object\": {\n      \"id\": \"in_1Test\",\n      \"object\": \"invoice\",\n      \"amount_paid\": 4900,\n      \"currency\": \"usd\"\n    }\n  }\n}";

    private const SECRET = 'whsec_test_5f2b8a1c9d4e7f60a3b2c1d0e9f8a7b6';

    private const HEADER = 't=1796000123,v1=ac0bbfc61fc292d4ca2f7c7a420c3d4b6f94d2feed570bc887b7f858701359f4';

    public function test_header_from_stripe_library_verifies(): void
    {
        $this->assertTrue(Signature::verify(self::BODY, self::HEADER, [self::SECRET], 300, 1796000130));
    }

    public function test_changed_body_fails(): void
    {
        $compact = json_encode(json_decode(self::BODY));
        $this->assertFalse(Signature::verify($compact, self::HEADER, [self::SECRET], 300, 1796000130));
    }

    public function test_wrong_secret_fails_and_rolled_secret_list_passes(): void
    {
        $this->assertFalse(Signature::verify(self::BODY, self::HEADER, ['whsec_other'], 300, 1796000130));
        $this->assertTrue(Signature::verify(self::BODY, self::HEADER, ['whsec_other', self::SECRET], 300, 1796000130));
    }

    public function test_old_timestamp_fails(): void
    {
        $this->assertFalse(Signature::verify(self::BODY, self::HEADER, [self::SECRET], 300, 1796000123 + 301));
    }

    public function test_v0_and_debug_entries_are_ignored(): void
    {
        $header = 't=1796000123,v0=deadbeef,'.substr(self::HEADER, 13).',secret=whsec_****a7b6,destination=we_1,payload=abc';
        $this->assertTrue(Signature::verify(self::BODY, $header, [self::SECRET], 300, 1796000130));
        $this->assertFalse(Signature::verify(self::BODY, 't=1796000123,v0=ac0bbfc61fc292d4ca2f7c7a420c3d4b6f94d2feed570bc887b7f858701359f4', [self::SECRET], 300, 1796000130));
    }

    public function test_sign_matches_stripe(): void
    {
        $this->assertSame(self::HEADER, Signature::sign(self::BODY, self::SECRET, 1796000123));
    }
}
