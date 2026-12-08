<?php
declare(strict_types=1);

$configPath = @is_file(dirname(__DIR__) . '/config.php')
    ? dirname(__DIR__) . '/config.php'
    : __DIR__ . '/config.php';

if (!is_file($configPath)) {
    http_response_code(500);
    exit('Brak config.php. Skopiuj config.example.php do config.php i uzupełnij konfigurację.');
}

$loadedConfig = require $configPath;
if (is_array($loadedConfig)) {
    $config = $loadedConfig;
}
if (!isset($config) || !is_array($config)) {
    http_response_code(500);
    exit('Nieprawidłowy format pliku config.php.');
}

date_default_timezone_set($config['timezone'] ?? 'Europe/Warsaw');

ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.cookie_secure', (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '1' : '0');
session_name($config['session_name'] ?? 'booking_session');
session_start();

$pdo = new PDO(
    'mysql:host=' . $config['db']['host'] . ';dbname=' . $config['db']['name'] . ';charset=utf8mb4',
    $config['db']['user'],
    $config['db']['pass'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getCsrfToken(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function checkCsrfToken(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($token) || !hash_equals(getCsrfToken(), $token)) {
        jsonResponse(['error' => 'Nieprawidłowy token CSRF.'], 419);
    }
}

function requireAdmin(): void
{
    if (empty($_SESSION['admin_id'])) {
        jsonResponse(['error' => 'Brak autoryzacji.'], 401);
    }
}

function getJsonBody(): array
{
    $raw = file_get_contents('php://input') ?: '{}';
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

if (isset($_GET['api'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        checkCsrfToken();
    }

    $action = $_GET['api'];

    if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = getJsonBody();
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');

        $stmt = $pdo->prepare('SELECT id, password_hash FROM admins WHERE username = ?');
        $stmt->execute([$username]);
        $admin = $stmt->fetch();

        if (!$admin || !password_verify($password, $admin['password_hash'])) {
            jsonResponse(['error' => 'Nieprawidłowy login lub hasło.'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['admin_id'] = (int)$admin['id'];
        jsonResponse(['ok' => true]);
    }

    requireAdmin();

    if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        unset($_SESSION['admin_id']);
        session_regenerate_id(true);
        jsonResponse(['ok' => true]);
    }

    if ($action === 'slots' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $pdo->query(
            'SELECT s.id, s.starts_at, s.ends_at, s.capacity, s.is_hidden, '
            . '(SELECT COUNT(*) FROM bookings b WHERE b.slot_id = s.id) AS booked '
            . 'FROM slots s ORDER BY s.starts_at DESC LIMIT 500'
        );
        $slots = $stmt->fetchAll();

        $peopleBySlot = [];
        if ($slots) {
            $ids = array_map('intval', array_column($slots, 'id'));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $peopleStmt = $pdo->prepare(
                'SELECT b.slot_id, c.full_name, c.email '
                . 'FROM bookings b '
                . 'JOIN clients c ON c.id = b.client_id '
                . "WHERE b.slot_id IN ($placeholders) "
                . 'ORDER BY c.full_name, c.email'
            );
            $peopleStmt->execute($ids);
            foreach ($peopleStmt as $person) {
                $peopleBySlot[(int)$person['slot_id']][] = [
                    'full_name' => $person['full_name'],
                    'email' => $person['email'],
                ];
            }
        }

        foreach ($slots as &$slot) {
            $slot['people'] = $peopleBySlot[(int)$slot['id']] ?? [];
        }
        unset($slot);

        jsonResponse(['slots' => $slots]);
    }

    if ($action === 'save-slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = getJsonBody();
        $id = (int)($data['id'] ?? 0);
        $startStr = str_replace('T', ' ', (string)($data['starts_at'] ?? ''));
        $endStr = str_replace('T', ' ', (string)($data['ends_at'] ?? ''));
        $capacity = (int)($data['capacity'] ?? 0);

        $start = DateTime::createFromFormat('Y-m-d H:i', $startStr);
        $end = DateTime::createFromFormat('Y-m-d H:i', $endStr);

        if (!$start || !$end || $end <= $start || $capacity < 1 || $capacity > 10000) {
            jsonResponse(['error' => 'Sprawdź daty i pojemność.'], 422);
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE slots SET starts_at = ?, ends_at = ?, capacity = ? WHERE id = ?');
            $stmt->execute([$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $capacity, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO slots (starts_at, ends_at, capacity) VALUES (?, ?, ?)');
            $stmt->execute([$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $capacity]);
        }

        jsonResponse(['ok' => true]);
    }

    if ($action === 'bulk-slots' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = getJsonBody();
        $date = trim((string)($data['date'] ?? ''));
        $startTime = trim((string)($data['start_time'] ?? ''));
        $endTime = trim((string)($data['end_time'] ?? ''));
        $duration = (int)($data['duration'] ?? 0);
        $break = (int)($data['break'] ?? 0);
        $capacity = (int)($data['capacity'] ?? 1);

        $current = DateTimeImmutable::createFromFormat('Y-m-d H:i', "$date $startTime");
        $endLimit = DateTimeImmutable::createFromFormat('Y-m-d H:i', "$date $endTime");

        if (!$current || !$endLimit || $endLimit <= $current || $duration < 1 || $duration > 480 || $break < 0 || $break > 240 || $capacity < 1 || $capacity > 10000) {
            jsonResponse(['error' => 'Sprawdź dzień, godziny, czas trwania, przerwę i pojemność.'], 422);
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO slots (starts_at, ends_at, capacity) VALUES (?, ?, ?)');
        $created = 0;

        while (true) {
            $slotEnd = $current->modify("+{$duration} minutes");
            if ($slotEnd > $endLimit) {
                break;
            }
            $stmt->execute([$current->format('Y-m-d H:i:s'), $slotEnd->format('Y-m-d H:i:s'), $capacity]);
            $created++;
            $current = $slotEnd->modify("+{$break} minutes");
        }

        if ($created === 0) {
            $pdo->rollBack();
            jsonResponse(['error' => 'W podanym przedziale nie mieści się żaden termin.'], 422);
        }

        $pdo->commit();
        jsonResponse(['ok' => true, 'created' => $created]);
    }

    if ($action === 'toggle-slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = getJsonBody();
        $id = (int)($data['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE slots SET is_hidden = 1 - is_hidden WHERE id = ?');
        $stmt->execute([$id]);
        jsonResponse(['ok' => true]);
    }

    if ($action === 'bookings' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $slotId = (int)($_GET['slot_id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT c.first_name, c.full_name, c.email, b.created_at '
            . 'FROM bookings b '
            . 'JOIN clients c ON c.id = b.client_id '
            . 'WHERE b.slot_id = ? '
            . 'ORDER BY b.created_at'
        );
        $stmt->execute([$slotId]);
        jsonResponse(['bookings' => $stmt->fetchAll()]);
    }

    if ($action === 'clients' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $pdo->query(
            'SELECT c.id, c.full_name, c.email, s.starts_at, s.ends_at '
            . 'FROM clients c '
            . 'LEFT JOIN bookings b ON b.client_id = c.id '
            . 'LEFT JOIN slots s ON s.id = b.slot_id '
            . 'ORDER BY c.full_name, c.email LIMIT 1000'
        );
        jsonResponse(['clients' => $stmt->fetchAll()]);
    }

    if ($action === 'import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (empty($_FILES['csv']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) {
            jsonResponse(['error' => 'Nie udało się przesłać pliku.'], 422);
        }
        if ($_FILES['csv']['size'] > 5 * 1024 * 1024) {
            jsonResponse(['error' => 'Plik przekracza limit 5 MB.'], 422);
        }

        $hasHeader = ($_POST['has_header'] ?? '') === '1';
        $handle = fopen($_FILES['csv']['tmp_name'], 'rb');
        if (!$handle) {
            jsonResponse(['error' => 'Nie można odczytać pliku.'], 422);
        }

        $firstLine = fgets($handle);
        $delimiter = (substr_count((string)$firstLine, ';') > substr_count((string)$firstLine, ',')) ? ';' : ',';
        rewind($handle);

        $pdo->beginTransaction();
        $added = 0;
        $updated = 0;
        $skipped = 0;
        $line = 0;

        try {
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                $line++;
                if ($line === 1 && $hasHeader) {
                    continue;
                }
                if (count($row) < 2) {
                    $skipped++;
                    continue;
                }

                $rawEmail = preg_replace('/^\xEF\xBB\xBF/', '', (string)$row[0]) ?? (string)$row[0];
                $email = mb_strtolower(trim($rawEmail));
                $fullName = trim((string)$row[1]);

                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $fullName === '') {
                    $skipped++;
                    continue;
                }

                $parts = preg_split('/\s+/u', $fullName);
                $firstName = array_shift($parts) ?? '';
                $surname = implode(' ', $parts);

                if ($firstName === '' || mb_strlen($surname, 'UTF-8') < 3) {
                    $skipped++;
                    continue;
                }

                $surnamePrefix = mb_strtoupper(mb_substr($surname, 0, 3, 'UTF-8'), 'UTF-8');

                $checkStmt = $pdo->prepare('SELECT id FROM clients WHERE email = ?');
                $checkStmt->execute([$email]);
                $existingId = $checkStmt->fetchColumn();

                if ($existingId) {
                    $updateStmt = $pdo->prepare('UPDATE clients SET first_name = ?, full_name = ?, surname_prefix = ? WHERE id = ?');
                    $updateStmt->execute([$firstName, $fullName, $surnamePrefix, $existingId]);
                    $updated++;
                } else {
                    $insertStmt = $pdo->prepare('INSERT INTO clients (email, first_name, full_name, surname_prefix) VALUES (?, ?, ?, ?)');
                    $insertStmt->execute([$email, $firstName, $fullName, $surnamePrefix]);
                    $added++;
                }
            }

            fclose($handle);
            $pdo->commit();
            jsonResponse(['ok' => true, 'added' => $added, 'updated' => $updated, 'skipped' => $skipped]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fclose($handle);
            jsonResponse(['error' => 'Import przerwany. Sprawdź format CSV i dane.'], 422);
        }
    }

    jsonResponse(['error' => 'Nieznana operacja.'], 404);
}

$csrf = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
$loggedIn = !empty($_SESSION['admin_id']);
?>
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administracja rezerwacjami</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/style.css" rel="stylesheet">
</head>
<body>
<nav class="navbar bg-white border-bottom">
    <div class="container">
        <span class="navbar-brand fw-semibold">Administracja rezerwacjami</span>
        <?php if ($loggedIn): ?>
            <button class="btn btn-outline-secondary btn-sm" id="adminLogout">Wyloguj</button>
        <?php endif; ?>
    </div>
</nav>

<main class="container py-4">
    <div class="row justify-content-center">
        <div class="col-xl-10">
            <?php if (!$loggedIn): ?>
                <div class="panel p-4 mx-auto" style="max-width: 440px;">
                    <h1 class="h4 mb-3">Logowanie administratora</h1>
                    <label class="form-label" for="adminUser">Login</label>
                    <input id="adminUser" class="form-control mb-3" autocomplete="username">
                    <label class="form-label" for="adminPass">Hasło</label>
                    <input id="adminPass" type="password" class="form-control mb-3" autocomplete="current-password">
                    <button id="adminLogin" class="btn btn-primary w-100">Zaloguj</button>
                    <div id="adminNotice" class="small mt-3"></div>
                </div>
            <?php else: ?>
                <div class="row g-4">
                    <div class="col-lg-5">
                        <section class="panel p-4">
                            <h1 class="h4 mb-3">Dodaj termin</h1>
                            <input type="hidden" id="slotId">
                            <label class="form-label" for="slotStart">Początek</label>
                            <input type="datetime-local" id="slotStart" class="form-control mb-3">
                            <label class="form-label" for="slotEnd">Koniec</label>
                            <input type="datetime-local" id="slotEnd" class="form-control mb-3">
                            <label class="form-label" for="slotCapacity">Pojemność</label>
                            <input type="number" min="1" max="10000" value="1" id="slotCapacity" class="form-control mb-3">
                            <button id="saveSlot" class="btn btn-primary w-100">Zapisz termin</button>
                            <button id="cancelEdit" class="btn btn-link w-100 d-none">Anuluj edycję</button>
                        </section>

                        <section class="panel p-4 mt-4">
                            <h2 class="h5 mb-3">Dodaj terminy hurtowo</h2>
                            <label class="form-label" for="bulkDate">Dzień</label>
                            <input type="date" id="bulkDate" class="form-control mb-3">
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label" for="bulkStart">Od</label>
                                    <input type="time" id="bulkStart" class="form-control">
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="bulkEnd">Do</label>
                                    <input type="time" id="bulkEnd" class="form-control">
                                </div>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label" for="bulkDuration">Czas slotu (min)</label>
                                    <input type="number" min="1" max="480" value="30" id="bulkDuration" class="form-control">
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="bulkBreak">Przerwa (min)</label>
                                    <input type="number" min="0" max="240" value="0" id="bulkBreak" class="form-control">
                                </div>
                            </div>
                            <label class="form-label" for="bulkCapacity">Pojemność</label>
                            <input type="number" min="1" max="10000" value="1" id="bulkCapacity" class="form-control mb-3">
                            <button id="bulkSave" class="btn btn-outline-primary w-100">Utwórz terminy</button>
                            <div id="bulkNotice" class="small mt-3"></div>
                        </section>

                        <section class="panel p-4 mt-4">
                            <h2 class="h5">Import klientów z CSV</h2>
                            <p class="small text-secondary">Kolumny: email, imię i nazwisko. Separator: przecinek lub średnik. Kodowanie UTF-8.</p>
                            <form id="importForm">
                                <input type="file" name="csv" accept=".csv,text/csv" class="form-control mb-3" required>
                                <div class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="has_header" value="1" id="hasHeader">
                                    <label class="form-check-label" for="hasHeader">Plik zawiera nagłówki</label>
                                </div>
                                <button class="btn btn-outline-primary w-100">Importuj CSV</button>
                            </form>
                            <div id="importNotice" class="small mt-3"></div>
                        </section>
                    </div>

                    <div class="col-lg-7">
                        <section class="panel p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h4 mb-0">Terminy</h2>
                                <button id="refreshSlots" class="btn btn-sm btn-outline-secondary">Odśwież</button>
                            </div>
                            <div id="adminSlots" class="admin-slots">Ładowanie…</div>
                        </section>

                        <section class="panel p-4 mt-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h2 class="h5 mb-0">Osoby w bazie</h2>
                                <button id="refreshClients" class="btn btn-sm btn-outline-secondary">Odśwież</button>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mb-2">
                                <input type="search" id="clientSearch" class="form-control form-control-sm flex-grow-1 client-search" placeholder="Szukaj po imieniu, nazwisku lub e-mailu…" aria-label="Szukaj osób" autocomplete="off">
                                <select id="clientFilter" class="form-select form-select-sm w-auto" aria-label="Filtr zapisów">
                                    <option value="all">Wszyscy</option>
                                    <option value="booked">Zapisani</option>
                                    <option value="free">Bez terminu</option>
                                </select>
                            </div>
                            <div id="clientCount" class="small text-secondary mb-2"></div>
                            <div id="clientList" class="text-secondary small client-list">Ładowanie…</div>
                        </section>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<script>
    window.APP_CSRF = <?= json_encode($csrf) ?>;
    window.ADMIN_LOGGED = <?= $loggedIn ? 'true' : 'false' ?>;
</script>
<script src="assets/admin.js"></script>
</body>
</html>
