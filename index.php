<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kuala_Lumpur');

$root = __DIR__;
$uploadDir = $root . DIRECTORY_SEPARATOR . 'uploads';
$dataDir = $root . DIRECTORY_SEPARATOR . 'data';
$ratesFile = $dataDir . DIRECTORY_SEPARATOR . 'rates.json';

require_once $root . DIRECTORY_SEPARATOR . 'database.php';

ensure_directory($uploadDir);
ensure_directory($dataDir);

$messages = [];
$errors = [];
$database = rate_database($errors);
if ($database instanceof PDO) {
    seed_database_rates($database, $ratesFile, $messages);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['action'] ?? '') === 'upload') {
        [$uploadMessages, $uploadErrors] = handle_upload($uploadDir, $ratesFile, $database);
        $messages = array_merge($messages, $uploadMessages);
        $errors = array_merge($errors, $uploadErrors);
    }
}

$rates = load_rates($ratesFile, $database);
$filters = [
    'status' => trim((string) ($_GET['status'] ?? '')),
    'customer' => trim((string) ($_GET['customer'] ?? '')),
    'carrier' => trim((string) ($_GET['carrier'] ?? '')),
    'expiry_from' => trim((string) ($_GET['expiry_from'] ?? '')),
    'expiry_to' => trim((string) ($_GET['expiry_to'] ?? '')),
];

$today = new DateTimeImmutable('today');
$enrichedRates = array_map(fn(array $rate): array => enrich_rate($rate, $today), $rates);
$filteredRates = array_values(array_filter($enrichedRates, fn(array $rate): bool => matches_filters($rate, $filters)));
usort($filteredRates, fn(array $left, array $right): int => strcmp($left['effective_through'], $right['effective_through']));
$customers = unique_values($enrichedRates, 'customer');
$carriers = unique_values($enrichedRates, 'carrier');
$summary = summarize_rates($enrichedRates);

function ensure_directory(string $path): void
{
    if (!is_dir($path)) {
        mkdir($path, 0775, true);
    }
}

function handle_upload(string $uploadDir, string $ratesFile, ?PDO $database): array
{
    $messages = [];
    $errors = [];

    if (!isset($_FILES['rate_file']) || !is_uploaded_file($_FILES['rate_file']['tmp_name'])) {
        return [[], ['Choose a rate spreadsheet to upload.']];
    }

    $file = $_FILES['rate_file'];
    $originalName = basename((string) $file['name']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = ['csv', 'xlsx', 'xls'];

    if (!in_array($extension, $allowed, true)) {
        return [[], ['Upload a CSV, XLSX, or XLS rate file.']];
    }

    $safeName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $originalName) ?: 'rates.' . $extension;
    $targetPath = unique_upload_path($uploadDir, $safeName);

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        return [[], ['The upload could not be saved.']];
    }

    if ($extension === 'xls') {
        return [
            ['Saved ' . basename($targetPath) . '. Convert legacy XLS to XLSX or CSV, then upload it to import dashboard rows.'],
            ['Legacy binary XLS parsing is not available in this PHP-only build.'],
        ];
    }

    try {
        $rows = $extension === 'csv' ? parse_csv_file($targetPath) : parse_xlsx_file($targetPath);
        $rates = normalize_rate_rows($rows, basename($targetPath));
        if (count($rates) === 0) {
            $errors[] = 'No valid rate rows were found. Check that the spreadsheet includes Rate Code and Effective Date Through columns.';
        } else {
            save_rates($ratesFile, $rates, $database);
            $target = $database instanceof PDO ? 'MySQL' : 'local JSON storage';
            $messages[] = 'Imported ' . count($rates) . ' rate row' . (count($rates) === 1 ? '' : 's') . ' from ' . basename($targetPath) . ' into ' . $target . '.';
        }
    } catch (Throwable $error) {
        $errors[] = 'Import failed: ' . $error->getMessage();
    }

    return [$messages, $errors];
}

function unique_upload_path(string $uploadDir, string $fileName): string
{
    $path = $uploadDir . DIRECTORY_SEPARATOR . $fileName;
    if (!file_exists($path)) {
        return $path;
    }

    $stem = pathinfo($fileName, PATHINFO_FILENAME);
    $extension = pathinfo($fileName, PATHINFO_EXTENSION);
    $index = 1;

    do {
        $candidate = $uploadDir . DIRECTORY_SEPARATOR . $stem . '-' . $index . ($extension ? '.' . $extension : '');
        $index++;
    } while (file_exists($candidate));

    return $candidate;
}

function parse_csv_file(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException('CSV file could not be opened.');
    }

    $rows = [];
    while (($row = fgetcsv($handle)) !== false) {
        $rows[] = $row;
    }
    fclose($handle);

    return $rows;
}

function parse_xlsx_file(string $path): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive is required to read XLSX files.');
    }

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('XLSX file could not be opened.');
    }

    $sharedStrings = read_shared_strings($zip);
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        $zip->close();
        throw new RuntimeException('The first worksheet could not be found.');
    }

    $xml = simplexml_load_string($sheetXml);
    if ($xml === false) {
        $zip->close();
        throw new RuntimeException('The worksheet XML is invalid.');
    }

    $rows = [];
    foreach ($xml->sheetData->row as $rowNode) {
        $row = [];
        $lastIndex = -1;
        foreach ($rowNode->c as $cell) {
            $ref = (string) $cell['r'];
            $columnIndex = column_index_from_ref($ref);
            while ($lastIndex + 1 < $columnIndex) {
                $row[] = '';
                $lastIndex++;
            }
            $row[] = xlsx_cell_value($cell, $sharedStrings);
            $lastIndex = $columnIndex;
        }
        $rows[] = $row;
    }

    $zip->close();
    return $rows;
}

function read_shared_strings(ZipArchive $zip): array
{
    $xmlText = $zip->getFromName('xl/sharedStrings.xml');
    if ($xmlText === false) {
        return [];
    }

    $xml = simplexml_load_string($xmlText);
    if ($xml === false) {
        return [];
    }

    $strings = [];
    foreach ($xml->si as $item) {
        if (isset($item->t)) {
            $strings[] = (string) $item->t;
            continue;
        }

        $text = '';
        foreach ($item->r as $run) {
            $text .= (string) $run->t;
        }
        $strings[] = $text;
    }

    return $strings;
}

function xlsx_cell_value(SimpleXMLElement $cell, array $sharedStrings): string
{
    $type = (string) $cell['t'];
    $value = isset($cell->v) ? (string) $cell->v : '';

    if ($type === 's') {
        return $sharedStrings[(int) $value] ?? '';
    }

    if ($type === 'inlineStr') {
        return isset($cell->is->t) ? (string) $cell->is->t : '';
    }

    return $value;
}

function column_index_from_ref(string $ref): int
{
    preg_match('/^[A-Z]+/i', $ref, $match);
    $letters = strtoupper($match[0] ?? 'A');
    $index = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $index = $index * 26 + (ord($letters[$i]) - 64);
    }

    return $index - 1;
}

function normalize_rate_rows(array $rows, string $sourceFile): array
{
    $rows = array_values(array_filter($rows, fn(array $row): bool => count(array_filter($row, fn($cell): bool => trim((string) $cell) !== '')) > 0));
    if (count($rows) < 2) {
        return [];
    }

    $headers = array_map('normalize_header', array_shift($rows));
    $rates = [];

    foreach ($rows as $row) {
        $record = [];
        foreach ($headers as $index => $header) {
            $record[$header] = trim((string) ($row[$index] ?? ''));
        }

        $rateCode = pick_value($record, ['rate_code', 'ratecode', 'code']);
        $expiry = normalize_date(pick_value($record, [
            'effective_date_through',
            'effective_date_through_expiry_date',
            'effective_through',
            'expiry_date',
            'expiration_date',
            'valid_to',
            'end_date',
        ]));

        if ($rateCode === '' || $expiry === '') {
            continue;
        }

        $customer = pick_value($record, ['customer', 'customer_name', 'client']);
        $carrier = pick_value($record, ['carrier', 'carrier_name', 'vendor']);
        $combinedParty = pick_value($record, ['customer_carrier', 'customer_and_carrier']);
        if (($customer === '' || $carrier === '') && $combinedParty !== '') {
            $parts = preg_split('/\s*\/\s*|\s+-\s+/', $combinedParty, 2);
            $customer = $customer ?: trim((string) ($parts[0] ?? ''));
            $carrier = $carrier ?: trim((string) ($parts[1] ?? ''));
        }

        $rates[] = [
            'id' => bin2hex(random_bytes(8)),
            'rate_code' => $rateCode,
            'description' => pick_value($record, ['rate_description', 'description', 'rate_desc']),
            'customer' => $customer,
            'carrier' => $carrier,
            'effective_from' => normalize_date(pick_value($record, ['effective_date_from', 'effective_from', 'valid_from', 'start_date'])),
            'effective_through' => $expiry,
            'source_file' => $sourceFile,
            'imported_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ];
    }

    return $rates;
}

function normalize_header(string $header): string
{
    $header = strtolower(trim($header));
    $header = preg_replace('/[^a-z0-9]+/', '_', $header);
    return trim((string) $header, '_');
}

function pick_value(array $record, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($record[$key]) && trim((string) $record[$key]) !== '') {
            return trim((string) $record[$key]);
        }
    }

    return '';
}

function normalize_date(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    if (is_numeric($value)) {
        $days = (int) floor((float) $value);
        if ($days > 20000 && $days < 80000) {
            return (new DateTimeImmutable('1899-12-30'))->modify('+' . $days . ' days')->format('Y-m-d');
        }
    }

    $formats = ['Y-m-d', 'm/d/Y', 'd/m/Y', 'm-d-Y', 'd-m-Y', 'd-M-Y', 'j-M-y', 'M j Y'];
    foreach ($formats as $format) {
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if ($date instanceof DateTimeImmutable) {
            return $date->format('Y-m-d');
        }
    }

    try {
        return (new DateTimeImmutable($value))->format('Y-m-d');
    } catch (Throwable) {
        return '';
    }
}

function load_rates(string $ratesFile, ?PDO $database = null): array
{
    if ($database instanceof PDO) {
        return load_database_rates($database);
    }

    if (!file_exists($ratesFile)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($ratesFile), true);
    return is_array($data) ? $data : [];
}

function save_rates(string $ratesFile, array $rates, ?PDO $database = null): void
{
    if ($database instanceof PDO) {
        save_database_rates($database, $rates);
        return;
    }

    $existing = load_rates($ratesFile);
    file_put_contents($ratesFile, json_encode(array_values(array_merge($existing, $rates)), JSON_PRETTY_PRINT));
}

function enrich_rate(array $rate, DateTimeImmutable $today): array
{
    $expiry = new DateTimeImmutable($rate['effective_through']);
    $days = (int) $today->diff($expiry)->format('%r%a');
    $plusThree = $today->modify('+3 months');
    $plusSix = $today->modify('+6 months');

    if ($expiry < $today) {
        $status = 'Expired';
        $tone = 'expired';
    } elseif ($expiry <= $plusThree) {
        $status = 'Critical Expiry';
        $tone = 'critical';
    } elseif ($expiry <= $plusSix) {
        $status = 'Expiring Soon';
        $tone = 'soon';
    } else {
        $status = 'Active';
        $tone = 'active';
    }

    $rate['days_to_expiry'] = $days;
    $rate['status'] = $status;
    $rate['tone'] = $tone;
    return $rate;
}

function matches_filters(array $rate, array $filters): bool
{
    if ($filters['status'] !== '' && $rate['status'] !== $filters['status']) {
        return false;
    }
    if ($filters['customer'] !== '' && $rate['customer'] !== $filters['customer']) {
        return false;
    }
    if ($filters['carrier'] !== '' && $rate['carrier'] !== $filters['carrier']) {
        return false;
    }
    if ($filters['expiry_from'] !== '' && $rate['effective_through'] < $filters['expiry_from']) {
        return false;
    }
    if ($filters['expiry_to'] !== '' && $rate['effective_through'] > $filters['expiry_to']) {
        return false;
    }

    return true;
}

function unique_values(array $rates, string $key): array
{
    $values = array_values(array_unique(array_filter(array_map(fn(array $rate): string => (string) ($rate[$key] ?? ''), $rates))));
    sort($values);
    return $values;
}

function summarize_rates(array $rates): array
{
    $summary = ['Active' => 0, 'Expiring Soon' => 0, 'Critical Expiry' => 0, 'Expired' => 0];
    foreach ($rates as $rate) {
        $summary[$rate['status']]++;
    }
    return $summary;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Rate Expiry Dashboard</title>
    <link rel="stylesheet" href="rate-dashboard.css" />
  </head>
  <body>
    <main class="dashboard-shell">
      <header class="topbar">
        <div>
          <p class="eyebrow">Rate Monitoring</p>
          <h1>Rate Expiry Dashboard</h1>
        </div>
        <span class="today">Today: <?= e($today->format('Y-m-d')) ?></span>
      </header>

      <?php foreach ($messages as $message): ?>
        <div class="notice success"><?= e($message) ?></div>
      <?php endforeach; ?>
      <?php foreach ($errors as $error): ?>
        <div class="notice error"><?= e($error) ?></div>
      <?php endforeach; ?>

      <section class="upload-strip" aria-labelledby="upload-title">
        <div>
          <h2 id="upload-title">Upload Rate Spreadsheet</h2>
          <p>Import CSV or XLSX files with rate code, description, customer, carrier, effective from, and expiry columns.</p>
        </div>
        <form method="post" enctype="multipart/form-data" class="upload-form">
          <input type="hidden" name="action" value="upload" />
          <input type="file" name="rate_file" accept=".csv,.xlsx,.xls" required />
          <button type="submit">Upload</button>
        </form>
      </section>

      <section class="summary-grid" aria-label="Expiry summary">
        <?php foreach ($summary as $label => $count): ?>
          <article class="summary-card <?= e(status_tone($label)) ?>">
            <span><?= e($label) ?></span>
            <strong><?= e((string) $count) ?></strong>
          </article>
        <?php endforeach; ?>
      </section>

      <section class="filters" aria-labelledby="filters-title">
        <h2 id="filters-title">Filters</h2>
        <form method="get" class="filter-grid">
          <label>
            Status Category
            <select name="status">
              <option value="">All statuses</option>
              <?php foreach (array_keys($summary) as $status): ?>
                <option value="<?= e($status) ?>" <?= $filters['status'] === $status ? 'selected' : '' ?>><?= e($status) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>
            Customer
            <select name="customer">
              <option value="">All customers</option>
              <?php foreach ($customers as $customer): ?>
                <option value="<?= e($customer) ?>" <?= $filters['customer'] === $customer ? 'selected' : '' ?>><?= e($customer) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>
            Carrier
            <select name="carrier">
              <option value="">All carriers</option>
              <?php foreach ($carriers as $carrier): ?>
                <option value="<?= e($carrier) ?>" <?= $filters['carrier'] === $carrier ? 'selected' : '' ?>><?= e($carrier) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>
            Expiry From
            <input type="date" name="expiry_from" value="<?= e($filters['expiry_from']) ?>" />
          </label>
          <label>
            Expiry To
            <input type="date" name="expiry_to" value="<?= e($filters['expiry_to']) ?>" />
          </label>
          <div class="filter-actions">
            <button type="submit">Apply</button>
            <a href="index.php">Reset</a>
          </div>
        </form>
      </section>

      <section class="table-panel" aria-labelledby="rates-title">
        <div class="table-heading">
          <h2 id="rates-title">Uploaded Rates</h2>
          <span><?= count($filteredRates) ?> of <?= count($enrichedRates) ?> rows shown</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Rate Code</th>
                <th>Rate Description</th>
                <th>Customer / Carrier</th>
                <th>Effective Date From</th>
                <th>Effective Date Through</th>
                <th>Days to Expiry</th>
                <th>Status Category</th>
                <th>Color Indicator</th>
              </tr>
            </thead>
            <tbody>
              <?php if (count($filteredRates) === 0): ?>
                <tr>
                  <td colspan="8" class="empty-state">No rates match the current filters.</td>
                </tr>
              <?php endif; ?>
              <?php foreach ($filteredRates as $rate): ?>
                <tr class="row-<?= e($rate['tone']) ?>">
                  <td><?= e($rate['rate_code']) ?></td>
                  <td><?= e($rate['description'] ?: 'No description') ?></td>
                  <td>
                    <span class="stacked"><?= e($rate['customer'] ?: 'Unassigned customer') ?></span>
                    <span class="muted"><?= e($rate['carrier'] ?: 'Unassigned carrier') ?></span>
                  </td>
                  <td><?= e($rate['effective_from'] ?: '-') ?></td>
                  <td><?= e($rate['effective_through']) ?></td>
                  <td><?= e((string) $rate['days_to_expiry']) ?></td>
                  <td><span class="badge <?= e($rate['tone']) ?>"><?= e($rate['status']) ?></span></td>
                  <td><span class="dot <?= e($rate['tone']) ?>" aria-label="<?= e($rate['status']) ?>"></span></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </main>
  </body>
</html>
<?php
function status_tone(string $status): string
{
    return match ($status) {
        'Active' => 'active',
        'Expiring Soon' => 'soon',
        'Critical Expiry' => 'critical',
        'Expired' => 'expired',
        default => 'active',
    };
}
?>
