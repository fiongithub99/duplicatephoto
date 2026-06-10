# Mail Setup

SMTP settings are stored in `config.php`.

The rate expiry reminder cron uses `SmtpMailer.php` to send reminder emails through SMTP with STARTTLS on port 587.

Run a safe reminder check without sending email:

```powershell
php rate-reminder-cron.php --dry-run
```

Run the weekly reminder job manually:

```powershell
php rate-reminder-cron.php
```

If SMTP delivery fails, the cron saves the email to `outbox/` and records the notification as queued in MySQL.
