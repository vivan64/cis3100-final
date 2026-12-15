<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    /* ----- CSRF tokens ----- */

    public function testCsrfTokenStaysTheSameDuringASession(): void
    {
        $first = csrf_token();
        $this->assertSame(64, strlen($first));
        $this->assertSame($first, csrf_token());
    }

    public function testCorrectCsrfTokenIsAccepted(): void
    {
        $this->assertTrue(csrf_valid(csrf_token()));
    }

    public function testWrongOrMissingCsrfTokenIsRejected(): void
    {
        csrf_token();
        $this->assertFalse(csrf_valid('forged-token'));
        $this->assertFalse(csrf_valid(null));
        $this->assertFalse(csrf_valid(''));
    }

    /* ----- RBAC: who may open admin.php ----- */

    public function testApprovedAdminCanOpenAdminPage(): void
    {
        $this->assertTrue(can_access_admin(['role' => 'admin', 'admin_status' => 'approved']));
    }

    public function testPendingAdminCannotOpenAdminPage(): void
    {
        $this->assertFalse(can_access_admin(['role' => 'admin', 'admin_status' => 'pending']));
    }

    public function testRevokedAdminCannotOpenAdminPage(): void
    {
        $this->assertFalse(can_access_admin(['role' => 'admin', 'admin_status' => 'revoked']));
    }

    public function testNormalUserCannotOpenAdminPage(): void
    {
        $this->assertFalse(can_access_admin(['role' => 'user', 'admin_status' => 'none']));
    }

    public function testVisitorWhoIsNotLoggedInCannotOpenAdminPage(): void
    {
        $this->assertFalse(can_access_admin(null));
    }

    /* ----- 6-digit email codes ----- */

    public function testGeneratedCodesAreAlwaysSixDigits(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->assertMatchesRegularExpression('/^\d{6}$/', generate_code());
        }
    }
}
