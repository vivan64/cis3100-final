<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    // RFC 6238 test secret "12345678901234567890" in base-32
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testCodeMatchesTheOfficialRfc6238TestVector(): void
    {
        // RFC 6238 says time 59s gives 94287082 (8 digits). Authenticator apps show the last 6: 287082.
        $ga = new PHPGangsta_GoogleAuthenticator();
        $this->assertSame('287082', $ga->getCode(self::RFC_SECRET, intdiv(59, 30)));
    }

    public function testCurrentCodeIsAccepted(): void
    {
        $secret = totp_new_secret();
        $code = (new PHPGangsta_GoogleAuthenticator())->getCode($secret, 1000);
        $this->assertTrue(totp_verify($secret, $code, 1000));
    }

    public function testCodeFromThirtySecondsAgoIsStillAcceptedForClockDrift(): void
    {
        $secret = totp_new_secret();
        $code = (new PHPGangsta_GoogleAuthenticator())->getCode($secret, 999);
        $this->assertTrue(totp_verify($secret, $code, 1000));
    }

    public function testCodeFromTwoMinutesAgoIsRejected(): void
    {
        $secret = totp_new_secret();
        $code = (new PHPGangsta_GoogleAuthenticator())->getCode($secret, 996);
        $this->assertFalse(totp_verify($secret, $code, 1000));
    }

    public function testWrongLengthCodeIsRejected(): void
    {
        $this->assertFalse(totp_verify(totp_new_secret(), '123'));
    }

    public function testNewSecretsAreSixteenBase32Characters(): void
    {
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{16}$/', totp_new_secret());
    }

    public function testQrLinkContainsTheSecretAndIssuer(): void
    {
        $uri = totp_uri('vivan@example.com', 'ABCDEFGHIJKLMNOP');
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret=ABCDEFGHIJKLMNOP', $uri);
        $this->assertStringContainsString('issuer=ListingLab', $uri);
    }
}
