<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
header('Cache-Control: no-store, private');

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('PRESTAMOS_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/database.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (!isset($_SESSION['prestamos_csrf'])) {
        $_SESSION['prestamos_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['prestamos_csrf'];
}

function csrf_is_valid(mixed $token): bool
{
    return is_string($token)
        && isset($_SESSION['prestamos_csrf'])
        && hash_equals($_SESSION['prestamos_csrf'], $token);
}

function post_string(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? $value : '';
}

function take_flash(): ?string
{
    $message = $_SESSION['prestamos_flash'] ?? null;
    unset($_SESSION['prestamos_flash']);

    return is_string($message) ? $message : null;
}

function take_error(): ?string
{
    $message = $_SESSION['prestamos_error'] ?? null;
    unset($_SESSION['prestamos_error']);

    return is_string($message) ? $message : null;
}

function database_or_unavailable(): PDO
{
    try {
        return prestamos_database();
    } catch (PDOException | RuntimeException $error) {
        error_log('Loans module database unavailable: ' . $error->getMessage());
        http_response_code(503);
        require __DIR__ . '/unavailable.php';
        exit;
    }
}

function current_authenticated_user(PDO $database): array
{
    $userId = $_SESSION['prestamos_user_id'] ?? null;
    if (!is_int($userId) || $userId < 1) {
        header('Location: login.php');
        exit;
    }

    $statement = $database->prepare(
        'SELECT id_usuario, usuario, rol, debe_cambiar_clave
         FROM dbo.prestamos_usuarios
         WHERE id_usuario = ? AND activo = 1'
    );
    $statement->execute([$userId]);
    $user = $statement->fetch();

    if ($user === false || !in_array($user['rol'], ['admin', 'prestatario'], true)) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: login.php');
        exit;
    }

    return $user;
}

function require_authenticated_user(PDO $database): array
{
    $user = current_authenticated_user($database);
    if (
        (int) $user['debe_cambiar_clave'] === 1
        && basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'cambiar_clave.php'
    ) {
        header('Location: cambiar_clave.php');
        exit;
    }

    return $user;
}
