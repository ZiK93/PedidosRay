<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$database = database_or_unavailable();
try {
    $user = current_authenticated_user($database);
} catch (PDOException $error) {
    error_log('Loans module password page query failed: ' . $error->getMessage());
    http_response_code(503);
    require __DIR__ . '/unavailable.php';
    exit;
}

if ((int) $user['debe_cambiar_clave'] !== 1) {
    header('Location: index.php');
    exit;
}

$error = null;
$minimumPasswordLength = $user['rol'] === 'prestatario' ? 6 : 12;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        unset($_SESSION['prestamos_csrf']);
        http_response_code(403);
        $error = 'La sesión del formulario venció. Inténtalo de nuevo.';
    } else {
        $password = post_string('contrasenia');
        $passwordConfirmation = post_string('confirmar_contrasenia');

        if (strlen($password) < $minimumPasswordLength) {
            $error = 'La nueva contraseña debe tener al menos '
                . $minimumPasswordLength . ' caracteres.';
        } elseif (!hash_equals($password, $passwordConfirmation)) {
            $error = 'Las contraseñas no coinciden.';
        } else {
            try {
                $statement = $database->prepare(
                    'UPDATE dbo.prestamos_usuarios
                     SET password_hash = ?, debe_cambiar_clave = 0
                     WHERE id_usuario = ? AND activo = 1'
                );
                $statement->execute([
                    password_hash($password, PASSWORD_DEFAULT),
                    (int) $user['id_usuario'],
                ]);
                if ($statement->rowCount() !== 1) {
                    error_log('Loans module password update affected no account.');
                    http_response_code(409);
                    $error = 'No se pudo actualizar la contraseña. Contacta al administrador.';
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION['prestamos_csrf']);
                    $_SESSION['prestamos_flash'] = 'Contraseña actualizada.';
                    header('Location: index.php');
                    exit;
                }
            } catch (PDOException $exception) {
                error_log('Loans module password update failed: ' . $exception->getMessage());
                http_response_code(503);
                require __DIR__ . '/unavailable.php';
                exit;
            }
        }
    }
}

$token = csrf_token();
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cambiar contraseña - Control de pagos - Rojas Rodriguez</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="topbar">
        <div>
            <h1>Control de pagos - Rojas Rodriguez</h1>
        </div>
    </header>
    <main class="auth-shell">
        <section class="panel auth-card">
            <h2>Cambia tu contraseña</h2>
            <p class="field-note">
                Por seguridad, debes establecer una contraseña personal antes de continuar.
            </p>
            <?php if ($error !== null): ?>
                <p class="notice notice-error" role="alert"><?= h($error) ?></p>
            <?php endif; ?>
            <form method="post" action="cambiar_clave.php">
                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                <label class="field">
                    Nueva contraseña (mínimo <?= $minimumPasswordLength ?> caracteres)
                    <input class="text-input" name="contrasenia" type="password"
                        autocomplete="new-password" minlength="<?= $minimumPasswordLength ?>" required>
                </label>
                <label class="field">
                    Confirmar nueva contraseña
                    <input class="text-input" name="confirmar_contrasenia" type="password"
                        autocomplete="new-password" minlength="<?= $minimumPasswordLength ?>" required>
                </label>
                <button class="button button-primary" type="submit">Guardar contraseña</button>
            </form>
            <form method="post" action="logout.php" class="logout-form">
                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                <button class="button button-secondary" type="submit">Cerrar sesión</button>
            </form>
        </section>
    </main>
</body>
</html>
