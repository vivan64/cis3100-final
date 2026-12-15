<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ValidationTest extends TestCase
{
    private function form(array $changes = []): array
    {
        return array_merge([
            'first_name' => 'Vivan', 'last_name' => 'Dave', 'email' => 'vivan@example.com',
            'password' => 'Passw0rd!', 'confirm_password' => 'Passw0rd!',
        ], $changes);
    }

    public function testAValidRegistrationHasNoErrors(): void
    {
        $this->assertSame([], validate_registration($this->form()));
    }

    public function testPasswordNeedsEightCharacters(): void
    {
        $this->assertFalse(password_is_strong('Ab1'));
    }

    public function testPasswordNeedsANumber(): void
    {
        $this->assertFalse(password_is_strong('Password'));
    }

    public function testPasswordNeedsALetter(): void
    {
        $this->assertFalse(password_is_strong('12345678'));
    }

    public function testStrongPasswordIsAccepted(): void
    {
        $this->assertTrue(password_is_strong('Passw0rd!'));
    }

    public function testBadEmailIsRejected(): void
    {
        $this->assertContains('Enter a valid email address.', validate_registration($this->form(['email' => 'not-an-email'])));
    }

    public function testPasswordsMustMatch(): void
    {
        $this->assertContains('The two passwords don\'t match.', validate_registration($this->form(['confirm_password' => 'Different1'])));
    }

    public function testNameIsRequired(): void
    {
        $this->assertContains('Enter your first and last name.', validate_registration($this->form(['first_name' => '  '])));
    }

    public function testEmailIsTrimmedAndLowercased(): void
    {
        $this->assertSame('vivan@example.com', normalize_email('  Vivan@Example.COM '));
    }

    public function testHtmlIsEscapedBeforePrinting(): void
    {
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', e('<script>alert(1)</script>'));
    }
}
