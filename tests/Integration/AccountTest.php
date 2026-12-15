<?php
// Registration, email verification and password reset, tested against a real PostgreSQL database.
declare(strict_types=1);

final class AccountTest extends DatabaseTestCase
{
    public function testMigrationsCanRunTwiceWithoutErrors(): void
    {
        $this->assertSame([], run_migrations($this->pdo, __DIR__ . '/../../db/migrations'));
    }

    public function testNewAccountsAreAlwaysNormalUsers(): void
    {
        $user = $this->row($this->makeUser());
        $this->assertSame('user', $user['role']);
        $this->assertSame('none', $user['admin_status']);
        $this->assertFalse($user['email_verified']);
    }

    public function testSignupFormCannotMakeItselfAdminMassAssignment(): void
    {
        $id = create_user($this->pdo, [
            'first_name' => 'Evil', 'last_name' => 'Hacker', 'email' => 'evil@example.com', 'password' => 'Passw0rd!',
            'role' => 'admin', 'admin_status' => 'approved', 'plan' => 'business',   // an attacker adds these to the form
        ]);
        $this->assertSame('user', $this->row($id)['role']);
        $this->assertSame('free', $this->row($id)['plan'], 'a form field cannot buy a paid plan either');
        $this->assertFalse(can_access_admin($this->row($id)));
    }

    public function testAdminApplicantsStartAsPending(): void
    {
        $user = $this->row($this->makeUser('applicant@example.com', 'Passw0rd!', true));
        $this->assertSame('admin', $user['role']);
        $this->assertSame('pending', $user['admin_status']);
        $this->assertFalse(can_access_admin($user));
    }

    public function testPasswordIsStoredAsAHashNotPlainText(): void
    {
        $user = $this->row($this->makeUser('hash@example.com', 'Passw0rd!'));
        $this->assertNotSame('Passw0rd!', $user['password_hash']);
        $this->assertTrue(password_verify('Passw0rd!', $user['password_hash']));
    }

    public function testTheSameEmailCannotRegisterTwice(): void
    {
        $this->makeUser('twice@example.com');
        $this->expectException(DomainException::class);
        $this->makeUser('TWICE@example.com');
    }

    public function testCorrectEmailCodeVerifiesTheAccount(): void
    {
        $id = $this->makeUser();
        $code = issue_email_code($this->pdo, $id);
        $this->assertSame('ok', verify_email_code($this->pdo, 'student@example.com', $code));
        $this->assertTrue($this->row($id)['email_verified']);
        $this->assertNull($this->row($id)['email_code_hash'], 'the used code is deleted');
    }

    public function testEmailCodeIsStoredOnlyAsAHash(): void
    {
        $id = $this->makeUser();
        $code = issue_email_code($this->pdo, $id);
        $this->assertNotSame($code, $this->row($id)['email_code_hash']);
    }

    public function testWrongEmailCodeIsRejected(): void
    {
        $id = $this->makeUser();
        $code = issue_email_code($this->pdo, $id);
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->assertSame('invalid', verify_email_code($this->pdo, 'student@example.com', $wrong));
        $this->assertFalse($this->row($id)['email_verified']);
    }

    public function testExpiredEmailCodeIsRejected(): void
    {
        $id = $this->makeUser();
        $code = issue_email_code($this->pdo, $id);
        $this->pdo->prepare("UPDATE users SET email_code_expires = NOW() - INTERVAL '1 minute' WHERE id = ?")->execute([$id]);
        $this->assertSame('expired', verify_email_code($this->pdo, 'student@example.com', $code));
    }

    public function testFiveWrongGuessesLockTheCode(): void
    {
        $id = $this->makeUser();
        $code = issue_email_code($this->pdo, $id);
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < MAX_CODE_ATTEMPTS; $i++) {
            verify_email_code($this->pdo, 'student@example.com', $wrong);
        }
        // Even the right code no longer works until a new one is sent.
        $this->assertSame('locked', verify_email_code($this->pdo, 'student@example.com', $code));
    }

    public function testPasswordResetWithCorrectCodeChangesThePassword(): void
    {
        $id = $this->makeUser('reset@example.com', 'OldPassw0rd');
        $code = issue_reset_code($this->pdo, 'reset@example.com');
        $this->assertSame('ok', reset_password_with_code($this->pdo, 'reset@example.com', $code, 'NewPassw0rd'));
        $hash = $this->row($id)['password_hash'];
        $this->assertTrue(password_verify('NewPassw0rd', $hash));
        $this->assertFalse(password_verify('OldPassw0rd', $hash));
    }

    public function testPasswordResetForUnknownEmailSendsNothing(): void
    {
        $this->assertNull(issue_reset_code($this->pdo, 'nobody@example.com'));
    }

    public function testPasswordResetRejectsWrongCodeAndWeakPassword(): void
    {
        $this->makeUser('reset2@example.com');
        $code = issue_reset_code($this->pdo, 'reset2@example.com');
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->assertSame('invalid', reset_password_with_code($this->pdo, 'reset2@example.com', $wrong, 'NewPassw0rd'));
        $this->assertSame('weak', reset_password_with_code($this->pdo, 'reset2@example.com', $code, 'short'));
    }

    public function testLoginRecordsTimeAndOnlineStatus(): void
    {
        $id = $this->makeUser();
        complete_login($this->pdo, $this->row($id));
        $this->assertTrue($this->row($id)['is_online']);
        $this->assertNotNull($this->row($id)['last_login_at']);
        $this->assertSame($id, $_SESSION['user_id']);
    }
}
