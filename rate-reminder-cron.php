<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kuala_Lumpur');

require_once __DIR__ . DIRECTORY_SEPARATOR . 'database.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'mail' . DIRECTORY_SEPARATOR . 'SmtpMailer.php';

const RATE_NOTIFICATION_EMAIL = 'fion@tiongnam.com.my';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$mailConfig = require __DIR__ . DIRECTORY_SEPARATOR . 'mail' . DIRECTORY_SEPARATOR . 'config.php';
$mailer = new SmtpMailer($mailConfig);
$errors = [];
$database = rate_database($errors);

if (!$database instanceof PDO) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

$today = new DateTimeImmutable('today');
$rates = load_database_rates($database);
$sent = 0;
$skipped = 0;

foreach ($rates as $rate) {
    $stage = reminder_stage_for_rate($database, $rate, $today);
    if ($stage === null) {
        $skipped++;
        continue;
    }

    if (notification_exists($database, (string) $rate['id'], $stage['key'])) {
        $skipped++;
        continue;
    }

    $subject = notification_subject($stage['label'], $rate);
    $message = notification_message($stage['label'], $rate, $today);

    if ($dryRun) {
        echo '[DRY RUN] ' . $subject . PHP_EOL;
        $sent++;
        continue;
    }

    [$status, $detail] = deliver_notification($mailer, RATE_NOTIFICATION_EMAIL, $subject, $message);

    record_notification($database, [
        'rate_id' => (string) $rate['id'],
        'reminder_stage' => $stage['key'],
        'trigger_date' => $today->format('Y-m-d'),
        'recipient_email' => RATE_NOTIFICATION_EMAIL,
        'subject' => $subject,
        'message' => $message,
        'delivery_status' => $status,
        'delivery_detail' => $detail,
        'sent_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    ]);

    $sent++;
}

echo sprintf(
    "[%s] Rate reminder cron complete. Notifications: %d sent/logged, %d skipped.\n",
    (new DateTimeImmutable())->format('Y-m-d H:i:s'),
    $sent,
    $skipped
);

function reminder_stage_for_rate(PDO $database, array $rate, DateTimeImmutable $today): ?array
{
    $expiry = new DateTimeImmutable((string) $rate['effective_through']);

    if ($expiry < $today) {
        return ['key' => 'escalation', 'label' => 'Escalation'];
    }

    if (final_reminder_needs_escalation($database, (string) $rate['id'], $today)) {
        return ['key' => 'escalation', 'label' => 'Escalation'];
    }

    $daysToExpiry = (int) $today->diff($expiry)->format('%r%a');
    $monthsToExpiry = ((int) $today->diff($expiry)->format('%y') * 12) + (int) $today->diff($expiry)->format('%m');

    if ($daysToExpiry <= 7) {
        return ['key' => 'final_reminder', 'label' => 'Final Reminder'];
    }

    if ($monthsToExpiry <= 1) {
        return ['key' => 'third_reminder', 'label' => 'Third Reminder'];
    }

    if ($monthsToExpiry <= 2) {
        return ['key' => 'second_reminder', 'label' => 'Second Reminder'];
    }

    if ($monthsToExpiry <= 4) {
        return ['key' => 'first_reminder', 'label' => 'First Reminder'];
    }

    return null;
}

function final_reminder_needs_escalation(PDO $database, string $rateId, DateTimeImmutable $today): bool
{
    $statement = $database->prepare(
        'SELECT sent_at, acknowledged_at
         FROM rate_expiry_notifications
         WHERE rate_id = :rate_id AND reminder_stage = :stage
         LIMIT 1'
    );
    $statement->execute([
        ':rate_id' => $rateId,
        ':stage' => 'final_reminder',
    ]);
    $notification = $statement->fetch();

    if (!is_array($notification) || $notification['acknowledged_at'] !== null) {
        return false;
    }

    $sentAt = new DateTimeImmutable((string) $notification['sent_at']);
    return $sentAt->modify('+7 days') <= $today;
}

function notification_exists(PDO $database, string $rateId, string $stage): bool
{
    $statement = $database->prepare(
        'SELECT COUNT(*)
         FROM rate_expiry_notifications
         WHERE rate_id = :rate_id AND reminder_stage = :stage'
    );
    $statement->execute([
        ':rate_id' => $rateId,
        ':stage' => $stage,
    ]);

    return (int) $statement->fetchColumn() > 0;
}

function notification_subject(string $stage, array $rate): string
{
    return sprintf(
        '[%s] Rate %s expires on %s',
        $stage,
        (string) $rate['rate_code'],
        (string) $rate['effective_through']
    );
}

function notification_message(string $stage, array $rate, DateTimeImmutable $today): string
{
    $expiry = new DateTimeImmutable((string) $rate['effective_through']);
    $daysToExpiry = (int) $today->diff($expiry)->format('%r%a');

    return implode(PHP_EOL, [
        'Rate expiry notification',
        '',
        'Stage: ' . $stage,
        'Rate Code: ' . (string) $rate['rate_code'],
        'Description: ' . ((string) ($rate['description'] ?? '') ?: 'No description'),
        'Customer: ' . ((string) ($rate['customer'] ?? '') ?: 'Unassigned customer'),
        'Carrier: ' . ((string) ($rate['carrier'] ?? '') ?: 'Unassigned carrier'),
        'Effective From: ' . ((string) ($rate['effective_from'] ?? '') ?: '-'),
        'Expiry Date: ' . (string) $rate['effective_through'],
        'Days to Expiry: ' . (string) $daysToExpiry,
        '',
        'Please review renewal action for this rate.',
    ]);
}

function deliver_notification(SmtpMailer $mailer, string $recipient, string $subject, string $message): array
{
    $smtpResult = $mailer->send($recipient, $subject, $message);
    if ($smtpResult['ok']) {
        return ['sent', $smtpResult['detail']];
    }

    $outboxDir = __DIR__ . DIRECTORY_SEPARATOR . 'outbox';
    if (!is_dir($outboxDir)) {
        mkdir($outboxDir, 0775, true);
    }

    $fileName = 'rate-reminder-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
    $path = $outboxDir . DIRECTORY_SEPARATOR . $fileName;
    $email = implode("\r\n", [
        'To: ' . $recipient,
        'Subject: ' . $subject,
        'From: Rate Expiry Dashboard',
        'Content-Type: text/plain; charset=UTF-8',
        '',
        $message,
    ]);

    file_put_contents($path, $email);
    return ['queued', $smtpResult['detail'] . ' Saved to outbox/' . $fileName . '.'];
}

function record_notification(PDO $database, array $notification): void
{
    $statement = $database->prepare(
        'INSERT INTO rate_expiry_notifications
            (rate_id, reminder_stage, trigger_date, recipient_email, subject, message, delivery_status, delivery_detail, sent_at)
         VALUES
            (:rate_id, :reminder_stage, :trigger_date, :recipient_email, :subject, :message, :delivery_status, :delivery_detail, :sent_at)'
    );

    $statement->execute([
        ':rate_id' => $notification['rate_id'],
        ':reminder_stage' => $notification['reminder_stage'],
        ':trigger_date' => $notification['trigger_date'],
        ':recipient_email' => $notification['recipient_email'],
        ':subject' => $notification['subject'],
        ':message' => $notification['message'],
        ':delivery_status' => $notification['delivery_status'],
        ':delivery_detail' => $notification['delivery_detail'],
        ':sent_at' => $notification['sent_at'],
    ]);
}
