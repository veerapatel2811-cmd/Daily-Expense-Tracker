<?php
/**
 * ============================================================
 * /includes/mailer.php
 * PHPMailer wrapper — sends all emails in this project
 * ============================================================
 *
 * SETUP — Install PHPMailer via Composer (one-time step):
 * --------------------------------------------------------
 * 1. Install Composer: https://getcomposer.org/download/
 * 2. Open a terminal inside your project root:
 *       cd C:/xampp/htdocs/expense_tracker
 * 3. Run:
 *       composer require phpmailer/phpmailer
 * 4. This creates a /vendor/ folder. Never edit files inside it.
 *
 * NO COMPOSER? Download PHPMailer manually:
 *   https://github.com/PHPMailer/PHPMailer/releases
 *   Extract and place: /vendor/phpmailer/phpmailer/src/
 * --------------------------------------------------------
 *
 * FREE SMTP SERVICES FOR TESTING:
 *   Mailtrap  → https://mailtrap.io         (catches emails, safe for dev)
 *   Gmail     → Use an App Password (not your real Gmail password)
 *   Brevo     → https://brevo.com           (300 emails/day free tier)
 *
 * SMTP credentials are stored in the `settings` database table.
 * Update them via phpMyAdmin or Admin Panel > Settings (Phase 10).
 * ============================================================
 */

// ── Load Composer autoloader or fallback to direct PHPMailer source files ─
$composerAutoload = __DIR__ . '/../vendor/autoload.php';
if (file_exists($composerAutoload)) {
    require_once $composerAutoload;
}

if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
    require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/Exception.php';
    require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/../vendor/phpmailer/phpmailer/src/SMTP.php';
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;


/**
 * Send an HTML email using PHPMailer + SMTP from the database settings.
 *
 * @param  string $toEmail    Recipient email
 * @param  string $toName     Recipient display name
 * @param  string $subject    Email subject
 * @param  string $htmlBody   Full HTML body (inline CSS for compatibility)
 * @param  string $plainText  Plain-text fallback (auto-generated if empty)
 * @return bool               true = success, false = failure
 */
function sendMail(string $toEmail, string $toName, string $subject, string $htmlBody, string $plainText = ''): bool
{
    if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
        error_log('sendMail(): PHPMailer not installed. Run: composer require phpmailer/phpmailer');
        return false;
    }

    // Load SMTP config from database settings table
    $smtpHost  = getSetting('smtp_host',       'smtp.mailtrap.io');
    $smtpPort  = (int) getSetting('smtp_port',  '2525');
    $smtpUser  = getSetting('smtp_user',        '');
    $smtpPass  = getSetting('smtp_pass',        '');
    $fromEmail = getSetting('smtp_from_email',  'noreply@example.com');
    $fromName  = getSetting('smtp_from_name',   'Expense Tracker');

    // Auto-generate plain text fallback from HTML
    if (empty($plainText)) {
        $plainText = trim(strip_tags(str_replace(
            ['<br>', '<br/>', '<br />', '</p>', '</tr>'],
            "\n",
            $htmlBody
        )));
    }

    $mail = new PHPMailer(true); // true = throw exceptions on errors

    // Enable SMTP debug output to the PHP error log only for troubleshooting
    $mail->SMTPDebug = 0; // change to 2 when you need detailed SMTP logs
    $mail->Debugoutput = function($str, $level) { error_log("PHPMailer: $str"); };

    try {
        // ── SMTP configuration ────────────────────────────
        $mail->isSMTP();
        $mail->Host       = $smtpHost;
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtpUser;
        $mail->Password   = $smtpPass;
        $mail->Port       = $smtpPort;

        if ($smtpPort === 465) {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 10;

        // ── Sender & Recipient ────────────────────────────
        $mail->setFrom($fromEmail, $fromName);
        $mail->addReplyTo($fromEmail, $fromName);
        $mail->addAddress($toEmail, $toName);

        // ── Content ───────────────────────────────────────
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;   // HTML version shown in modern clients
        $mail->AltBody = $plainText;  // Plain text shown in legacy clients

        $mail->send();
        error_log("Mail sent → {$toEmail} | Subject: {$subject}");
        return true;

    } catch (MailerException $e) {
        error_log("Mail failed → {$toEmail} | Error: " . $mail->ErrorInfo);
        return false;
    }
}


/**
 * Wrap content in a branded HTML email shell.
 * Uses inline CSS for maximum email client compatibility
 * (Gmail, Outlook, Apple Mail all strip external stylesheets).
 *
 * @param  string $title    Heading displayed in the email body
 * @param  string $content  Inner HTML (paragraphs, links, button)
 * @return string           Complete HTML email document
 */
function buildEmailHtml(string $title, string $content): string
{
    $siteName = getSetting('site_name', 'Expense Tracker');
    $appUrl   = APP_URL;
    $year     = date('Y');

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$title}</title>
</head>
<body style="margin:0;padding:0;background:#f0f4f8;font-family:'Helvetica Neue',Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f4f8;padding:48px 16px;">
  <tr><td align="center">

    <table width="580" cellpadding="0" cellspacing="0"
           style="max-width:580px;background:#ffffff;border-radius:16px;
                  overflow:hidden;box-shadow:0 4px 28px rgba(0,0,0,0.09);">

      <!-- Header -->
      <tr>
        <td style="background:#1a7a4a;padding:28px 40px;">
          <span style="font-size:24px;font-weight:700;color:#fff;letter-spacing:-0.5px;">
            💰 {$siteName}
          </span>
        </td>
      </tr>

      <!-- Body -->
      <tr>
        <td style="padding:36px 40px 24px;">
          <h1 style="margin:0 0 20px;font-size:22px;font-weight:700;
                     color:#1c1c1e;line-height:1.3;">{$title}</h1>
          <div style="font-size:15px;color:#374151;line-height:1.75;">
            {$content}
          </div>
        </td>
      </tr>

      <!-- Footer -->
      <tr>
        <td style="background:#f9fafb;padding:20px 40px;border-top:1px solid #e5e7eb;">
          <p style="margin:0;font-size:12px;color:#9ca3af;line-height:1.6;">
            Sent from <a href="{$appUrl}" style="color:#1a7a4a;text-decoration:none;">{$siteName}</a>.
            If you didn't request this, you can safely ignore it.<br>
            &copy; {$year} {$siteName}
          </p>
        </td>
      </tr>

    </table>
  </td></tr>
</table>
</body>
</html>
HTML;
}