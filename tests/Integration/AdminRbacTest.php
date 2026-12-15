<?php
// Admin registration and control (RBAC), tested against a real PostgreSQL database.
declare(strict_types=1);

final class AdminRbacTest extends DatabaseTestCase
{
    private function firstAdmin(): int
    {
        bootstrap_first_admin($this->pdo, 'admin@example.com', 'AdminPassw0rd');
        return (int) find_user_by_email($this->pdo, 'admin@example.com')['id'];
    }

    public function testFirstAdminIsCreatedFromSettingsWhenThereIsNone(): void
    {
        $adminId = $this->firstAdmin();
        $admin = $this->row($adminId);
        $this->assertTrue(can_access_admin($admin));
        $this->assertTrue($admin['email_verified']);
    }

    public function testFirstAdminIsOnlyCreatedOnce(): void
    {
        $this->firstAdmin();
        $message = bootstrap_first_admin($this->pdo, 'second@example.com', 'AdminPassw0rd');
        $this->assertStringContainsString('already exists', $message);
        $this->assertNull(find_user_by_email($this->pdo, 'second@example.com'));
    }

    public function testAdminCanApproveAnApplicant(): void
    {
        $adminId = $this->firstAdmin();
        $applicant = $this->makeUser('applicant@example.com', 'Passw0rd!', true);
        change_admin_status($this->pdo, $adminId, $applicant, 'approve');
        $this->assertTrue(can_access_admin($this->row($applicant)));
    }

    public function testRejectedApplicantBecomesANormalUser(): void
    {
        $adminId = $this->firstAdmin();
        $applicant = $this->makeUser('applicant@example.com', 'Passw0rd!', true);
        change_admin_status($this->pdo, $adminId, $applicant, 'reject');
        $this->assertSame('user', $this->row($applicant)['role']);
        $this->assertFalse(can_access_admin($this->row($applicant)));
    }

    public function testAdminCanRevokeAnotherAdmin(): void
    {
        $adminId = $this->firstAdmin();
        $other = $this->makeUser('other@example.com', 'Passw0rd!', true);
        change_admin_status($this->pdo, $adminId, $other, 'approve');
        change_admin_status($this->pdo, $adminId, $other, 'revoke');
        $this->assertSame('revoked', $this->row($other)['admin_status']);
        $this->assertFalse(can_access_admin($this->row($other)));
    }

    public function testAdminCannotRevokeThemselves(): void
    {
        $adminId = $this->firstAdmin();
        $other = $this->makeUser('other@example.com', 'Passw0rd!', true);
        change_admin_status($this->pdo, $adminId, $other, 'approve');
        $this->expectExceptionMessage('You can\'t revoke your own admin access.');
        change_admin_status($this->pdo, $adminId, $adminId, 'revoke');
    }

    public function testNormalUserCannotApproveAdmins(): void
    {
        $this->firstAdmin();
        $user = $this->makeUser('user@example.com');
        $applicant = $this->makeUser('applicant@example.com', 'Passw0rd!', true);
        $this->expectException(DomainException::class);
        change_admin_status($this->pdo, $user, $applicant, 'approve');
    }

    public function testPendingApplicantCannotApproveThemselves(): void
    {
        $this->firstAdmin();
        $applicant = $this->makeUser('applicant@example.com', 'Passw0rd!', true);
        $this->expectException(DomainException::class);
        change_admin_status($this->pdo, $applicant, $applicant, 'approve');
    }
}
