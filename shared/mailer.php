<?php
// Sends email through PHPMailer + SMTP (Mailtrap sandbox, same as Labs 3-4). Settings come from env vars.
// MAIL_DRIVER=log writes emails to the container log instead (used by the automated tests).
declare(strict_types=1);

require_once __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

function send_mail(string $toEmail, string $toName, string $subject, string $htmlBody): bool
{
    if (cfg('MAIL_DRIVER', 'smtp') === 'log') {
        error_log("MAIL to {$toEmail}: {$subject}");
        return true;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host     = cfg('SMTP_HOST', 'sandbox.smtp.mailtrap.io');
        $mail->Port     = (int) cfg('SMTP_PORT', '2525');
        $mail->SMTPAuth = true;
        $mail->Username = cfg('SMTP_USER');
        $mail->Password = cfg('SMTP_PASSWORD');
        $mail->Timeout  = 10;
        $mail->getSMTPInstance()->Timelimit = 10;
        $mail->CharSet  = 'UTF-8';

        $mail->setFrom(cfg('MAIL_FROM', 'noreply@listinglab.app'), 'ListingLab');
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->send();
        return true;
    } catch (MailException $e) {
        error_log('PHPMailer Error: ' . $mail->ErrorInfo);
        return false;
    }
}

function send_code_email(string $toEmail, string $toName, string $subject, string $intro, string $code): bool
{
    $body = '<div style="font-family:sans-serif;max-width:480px">'
          . '<p>Hi ' . e($toName) . ',</p><p>' . e($intro) . '</p>'
          . '<p style="font-size:28px;letter-spacing:6px;font-weight:bold;background:#f1f3f5;padding:12px;text-align:center">' . e($code) . '</p>'
          . '<p>This code expires in ' . CODE_LIFETIME_MINUTES . ' minutes. If you didn\'t ask for it, you can ignore this email.</p>'
          . '<p style="color:#888">ListingLab</p></div>';
    return send_mail($toEmail, $toName, $subject, $body);
}
