<?php
declare(strict_types=1);

// Uruchom z CLI: php create_admin.php admin 'BARDZO_MOCNE_HASLO'
// Lub otwórz w przeglądarce (na hostingu współdzielonym bez CLI).
// Po utworzeniu konta usuń ten plik z serwera!

$configPath = @is_file(dirname(__DIR__) . '/config.php')
    ? dirname(__DIR__) . '/config.php'
    : __DIR__ . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit("Brak pliku config.php.\n");
}
$loadedConfig = require $configPath;
if (is_array($loadedConfig)) {
    $config = $loadedConfig;
}
if (!isset($config) || !is_array($config)) {
    http_response_code(500);
    exit("Nieprawidłowy format pliku config.php.\n");
}

$pdo = new PDO(
    'mysql:host=' . $config['db']['host'] . ';dbname=' . $config['db']['name'] . ';charset=' . ($config['db']['charset'] ?? 'utf8mb4'),
    $config['db']['user'],
    $config['db']['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if (PHP_SAPI === 'cli') {
    if ($argc < 3) {
        fwrite(STDERR, "Użycie: php create_admin.php LOGIN HASLO\n");
        exit(1);
    }
    [$script, $username, $password] = $argv;
    if (strlen($password) < 5) {
        fwrite(STDERR, "Hasło musi mieć co najmniej 5 znaków.\n");
        exit(1);
    }
    $q = $pdo->prepare('INSERT INTO admins(username, password_hash) VALUES(?, ?)');
    $q->execute([trim($username), password_hash($password, PASSWORD_DEFAULT)]);
    echo "Konto administratora utworzone.\n";
    exit(0);
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($username === '') {
        $error = 'Podaj login administratora.';
    } elseif (strlen($password) < 5) {
        $error = 'Hasło musi mieć co najmniej 5 znaków.';
    } else {
        try {
            $q = $pdo->prepare('INSERT INTO admins(username, password_hash) VALUES(?, ?)');
            $q->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
            $message = 'Konto administratora zostało utworzone. USUŃ TERAZ ten plik (create_admin.php) z serwera!';
        } catch (PDOException $e) {
            $error = 'Błąd bazy danych: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Utwórz konto administratora</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5" style="max-width: 460px;">
    <div class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h4 mb-3">Utwórz administratora</h1>
            <div class="alert alert-warning small">
                Po utworzeniu konta <strong>natychmiast usuń</strong> ten plik z serwera!
            </div>
            <?php if ($message !== ''): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="username">Login</label>
                    <input class="form-control" id="username" name="username" required autocomplete="username">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">Hasło (min. 5 znaków)</label>
                    <input class="form-control" id="password" name="password" type="password" minlength="5" required autocomplete="new-password">
                </div>
                <button class="btn btn-primary w-100" type="submit">Utwórz konto</button>
            </form>
        </div>
    </div>
</div>
</body>
</html>
