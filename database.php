<?php
declare(strict_types=1);

const RATE_DB_HOST = '10.2.5.100';
const RATE_DB_PORT = '6446';
const RATE_DB_NAME = 'stag_hp';
const RATE_DB_USER = 'stag_hp';
const RATE_DB_PASS = 'Tiongnam@123';

function rate_database(array &$errors): ?PDO
{
    static $connection = null;

    if ($connection instanceof PDO) {
        return $connection;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        RATE_DB_HOST,
        RATE_DB_PORT,
        RATE_DB_NAME
    );

    try {
        $connection = new PDO($dsn, RATE_DB_USER, RATE_DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        ensure_rate_table($connection);
        ensure_rate_notification_table($connection);
        return $connection;
    } catch (Throwable $error) {
        $errors[] = 'Database connection unavailable. Showing local JSON data instead.';
        return null;
    }
}

function ensure_rate_notification_table(PDO $database): void
{
    $database->exec(
        'CREATE TABLE IF NOT EXISTS rate_expiry_notifications (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            rate_id VARCHAR(32) NOT NULL,
            reminder_stage VARCHAR(40) NOT NULL,
            trigger_date DATE NOT NULL,
            recipient_email VARCHAR(255) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            delivery_status VARCHAR(30) NOT NULL,
            delivery_detail VARCHAR(255) NULL,
            sent_at DATETIME NOT NULL,
            acknowledged_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_rate_stage (rate_id, reminder_stage),
            INDEX idx_rate_expiry_notifications_rate (rate_id),
            INDEX idx_rate_expiry_notifications_stage (reminder_stage),
            INDEX idx_rate_expiry_notifications_ack (acknowledged_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ensure_rate_table(PDO $database): void
{
    $database->exec(
        'CREATE TABLE IF NOT EXISTS rate_expiry_rates (
            id VARCHAR(32) NOT NULL PRIMARY KEY,
            rate_code VARCHAR(100) NOT NULL,
            description VARCHAR(255) NULL,
            customer VARCHAR(150) NULL,
            carrier VARCHAR(150) NULL,
            effective_from DATE NULL,
            effective_through DATE NOT NULL,
            source_file VARCHAR(255) NULL,
            imported_at DATETIME NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_rate_expiry_rates_status_dates (effective_through),
            INDEX idx_rate_expiry_rates_customer (customer),
            INDEX idx_rate_expiry_rates_carrier (carrier)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function seed_database_rates(PDO $database, string $ratesFile, array &$messages): void
{
    $count = (int) $database->query('SELECT COUNT(*) FROM rate_expiry_rates')->fetchColumn();
    if ($count > 0 || !file_exists($ratesFile)) {
        return;
    }

    $rates = json_decode((string) file_get_contents($ratesFile), true);
    if (!is_array($rates) || count($rates) === 0) {
        return;
    }

    save_database_rates($database, $rates);
    $messages[] = 'Seeded MySQL with ' . count($rates) . ' existing local rate row' . (count($rates) === 1 ? '' : 's') . '.';
}

function load_database_rates(PDO $database): array
{
    $statement = $database->query(
        'SELECT id, rate_code, description, customer, carrier, effective_from, effective_through, source_file, imported_at
         FROM rate_expiry_rates
         ORDER BY effective_through ASC, rate_code ASC'
    );

    return array_map(static fn(array $rate): array => [
        'id' => (string) $rate['id'],
        'rate_code' => (string) $rate['rate_code'],
        'description' => (string) ($rate['description'] ?? ''),
        'customer' => (string) ($rate['customer'] ?? ''),
        'carrier' => (string) ($rate['carrier'] ?? ''),
        'effective_from' => (string) ($rate['effective_from'] ?? ''),
        'effective_through' => (string) $rate['effective_through'],
        'source_file' => (string) ($rate['source_file'] ?? ''),
        'imported_at' => (string) $rate['imported_at'],
    ], $statement->fetchAll());
}

function save_database_rates(PDO $database, array $rates): void
{
    $statement = $database->prepare(
        'INSERT INTO rate_expiry_rates
            (id, rate_code, description, customer, carrier, effective_from, effective_through, source_file, imported_at)
         VALUES
            (:id, :rate_code, :description, :customer, :carrier, :effective_from, :effective_through, :source_file, :imported_at)
         ON DUPLICATE KEY UPDATE
            rate_code = VALUES(rate_code),
            description = VALUES(description),
            customer = VALUES(customer),
            carrier = VALUES(carrier),
            effective_from = VALUES(effective_from),
            effective_through = VALUES(effective_through),
            source_file = VALUES(source_file),
            imported_at = VALUES(imported_at)'
    );

    foreach ($rates as $rate) {
        $statement->execute([
            ':id' => (string) $rate['id'],
            ':rate_code' => (string) $rate['rate_code'],
            ':description' => nullable_text($rate['description'] ?? ''),
            ':customer' => nullable_text($rate['customer'] ?? ''),
            ':carrier' => nullable_text($rate['carrier'] ?? ''),
            ':effective_from' => nullable_text($rate['effective_from'] ?? ''),
            ':effective_through' => (string) $rate['effective_through'],
            ':source_file' => nullable_text($rate['source_file'] ?? ''),
            ':imported_at' => mysql_datetime((string) ($rate['imported_at'] ?? 'now')),
        ]);
    }
}

function nullable_text(mixed $value): ?string
{
    $text = trim((string) $value);
    return $text === '' ? null : $text;
}

function mysql_datetime(string $value): string
{
    try {
        return (new DateTimeImmutable($value))->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return (new DateTimeImmutable())->format('Y-m-d H:i:s');
    }
}
