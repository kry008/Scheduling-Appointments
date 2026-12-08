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
    'mysql:host='.$config['db']['host'].';dbname='.$config['db']['name'].';charset='.$config['db']['charset'],
    $config['db']['user'],
    $config['db']['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);

function jsonOut(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function csrf(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function requireCsrf(): void {
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf(), $sent)) {
        jsonOut(['error'=>'Nieprawidłowe żądanie. Odśwież stronę.'], 419);
    }
}
function body(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}
function clientId(): int {
    return (int)($_SESSION['client_id'] ?? 0);
}
function adminId(): int {
    return (int)($_SESSION['admin_id'] ?? 0);
}
function cleanEmail(string $email): string {
    return mb_strtolower(trim($email), 'UTF-8');
}
function logAttempt(PDO $pdo, string $key): void {
    $hash = hash_hmac('sha256', $key, 'rate-limit-key');
    $q = $pdo->prepare('INSERT INTO auth_attempts(ip_hash) VALUES (?)');
    $q->execute([$hash]);
}
function rateLimited(PDO $pdo, string $key): bool {
    $hash = hash_hmac('sha256', $key, 'rate-limit-key');
    $q = $pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE ip_hash=? AND attempted_at > NOW() - INTERVAL 15 MINUTE');
    $q->execute([$hash]);
    return (int)$q->fetchColumn() >= 12;
}

$action = $_GET['action'] ?? '';
if ($action !== '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        requireCsrf();
    }

    if ($action === 'verify' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $d = body();
        $email = cleanEmail((string)($d['email'] ?? ''));
        $first = trim((string)($d['first_name'] ?? ''));
        $prefix = mb_strtoupper(trim((string)($d['surname_prefix'] ?? '')), 'UTF-8');
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (rateLimited($pdo, $ip)) {
            jsonOut(['error'=>'Zbyt wiele prób. Spróbuj ponownie później.'], 429);
        }
        logAttempt($pdo, $ip);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $first === '' || mb_strlen($prefix, 'UTF-8') !== 3) {
            jsonOut(['error'=>'Uzupełnij poprawnie wszystkie pola.'], 422);
        }

        $q = $pdo->prepare('SELECT id FROM clients WHERE email=? AND first_name=? AND surname_prefix=? LIMIT 1');
        $q->execute([$email, $first, $prefix]);
        $client = $q->fetch();

        if (!$client) {
            jsonOut(['error'=>'Nie znaleziono klienta o podanych danych.'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['client_id'] = (int)$client['id'];
        jsonOut(['ok'=>true]);
    }

    if ($action === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        unset($_SESSION['client_id'], $_SESSION['pending_client_id']);
        session_regenerate_id(true);
        jsonOut(['ok'=>true]);
    }

    if ($action === 'slots' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!clientId()) {
            jsonOut(['error'=>'Brak dostępu.'], 401);
        }
        $q = $pdo->query("
            SELECT s.id, s.starts_at, s.ends_at, s.capacity,
              (SELECT COUNT(*) FROM bookings b WHERE b.slot_id=s.id) AS booked
            FROM slots s
            WHERE s.is_hidden=0 AND s.starts_at>NOW()
            ORDER BY s.starts_at
        ");
        jsonOut(['slots'=>$q->fetchAll()]);
    }

    if ($action === 'my-booking' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!clientId()) {
            jsonOut(['error'=>'Brak dostępu.'], 401);
        }
        $q = $pdo->prepare('SELECT b.slot_id,s.starts_at,s.ends_at FROM bookings b JOIN slots s ON s.id=b.slot_id WHERE b.client_id=?');
        $q->execute([clientId()]);
        jsonOut(['booking'=>$q->fetch() ?: null]);
    }

    if ($action === 'book' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!clientId()) {
            jsonOut(['error'=>'Brak dostępu.'], 401);
        }
        $slotId = (int)(body()['slot_id'] ?? 0);
        if ($slotId < 1) {
            jsonOut(['error'=>'Wybierz termin.'], 422);
        }
        try {
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT id,capacity,starts_at,is_hidden FROM slots WHERE id=? FOR UPDATE');
            $q->execute([$slotId]);
            $slot = $q->fetch();
            if (!$slot || $slot['is_hidden'] || strtotime($slot['starts_at']) <= time()) {
                throw new RuntimeException('Ten termin nie jest już dostępny.');
            }
            $q = $pdo->prepare('SELECT COUNT(*) FROM bookings WHERE slot_id=?');
            $q->execute([$slotId]);
            if ((int)$q->fetchColumn() >= (int)$slot['capacity']) {
                throw new RuntimeException('Brak wolnych miejsc.');
            }
            $q = $pdo->prepare('SELECT id FROM bookings WHERE client_id=? FOR UPDATE');
            $q->execute([clientId()]);
            $existing = $q->fetchColumn();
            if ($existing) {
                $pdo->prepare('UPDATE bookings SET slot_id=? WHERE client_id=?')->execute([$slotId,clientId()]);
            } else {
                $pdo->prepare('INSERT INTO bookings(client_id,slot_id) VALUES(?,?)')->execute([clientId(),$slotId]);
            }
            $pdo->commit();
            jsonOut(['ok'=>true]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonOut(['error'=>$e instanceof RuntimeException ? $e->getMessage() : 'Nie udało się zapisać. Spróbuj ponownie.'], 409);
        }
    }

    jsonOut(['error'=>'Nie znaleziono endpointu.'], 404);
}

$loggedIn = clientId() > 0;
$csrfToken = htmlspecialchars(csrf(), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="pl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rezerwacja terminu</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/style.css" rel="stylesheet">
</head>
<body>
<nav class="navbar navbar-expand bg-white border-bottom"><div class="container"><span class="navbar-brand fw-semibold">Rezerwacja terminu</span>
<?php if ($loggedIn): ?><button id="logoutBtn" class="btn btn-outline-secondary btn-sm">Wyloguj</button><?php endif; ?></div></nav>
<main class="container py-4 py-md-5">
<div class="row justify-content-center"><div class="col-lg-9 col-xl-8">
<?php if (!$loggedIn): ?>
<section class="panel p-4 p-md-5">
<h1 class="h3 mb-2">Znajdź swoją rezerwację</h1>
<p class="text-secondary mb-4">Podaj dane użyte podczas rejestracji, aby przejść do wyboru terminu.</p>
<div id="identityForm">
<label class="form-label" for="first_name">Imię</label><input class="form-control mb-3" id="first_name" maxlength="100" autocomplete="given-name" required>
<label class="form-label" for="surname_prefix">Pierwsze 3 litery nazwiska</label><input class="form-control mb-3 text-uppercase" id="surname_prefix" maxlength="3" minlength="3" required>
<label class="form-label" for="email">Adres e-mail</label><input class="form-control mb-3" id="email" type="email" maxlength="254" autocomplete="email" required>
<button class="btn btn-primary w-100" id="requestCode">Dalej</button>
</div>
<div id="notice" class="small mt-3" role="status"></div>
</section>
<?php else: ?>
<section class="panel p-4 p-md-5">
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
<div><h1 class="h3 mb-1">Dostępne terminy</h1><p class="text-secondary mb-0">Wybierz termin. Zmiana rezerwacji jest możliwa do rozpoczęcia terminu.</p></div>
</div>
<div id="currentBooking" class="alert alert-info d-none"></div>
<div id="slots" class="slot-grid"><div class="text-secondary">Ładowanie terminów…</div></div>
<div id="notice" class="small mt-3" role="status"></div>
</section>
<?php endif; ?>
</div></div></main>
<script>window.APP_CSRF = <?= json_encode($csrfToken) ?>; window.APP_LOGGED_IN = <?= $loggedIn ? 'true':'false' ?>;</script>
<script src="assets/app.js"></script>
</body></html>
