<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$error = null;
$flash = take_flash();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'La sesión del formulario venció. Recarga la página e inténtalo de nuevo.';
    } else {
        $username = trim(post_string('usuario'));
        $password = post_string('contrasenia');

        if ($username === '' || $password === '') {
            $error = 'Ingresa tu usuario y contraseña.';
        } else {
            try {
                $database = database_or_unavailable();
                $statement = $database->prepare(
                    'SELECT id_usuario, usuario, password_hash, rol, debe_cambiar_clave
                     FROM dbo.prestamos_usuarios
                     WHERE usuario = ? AND activo = 1'
                );
                $statement->execute([$username]);
                $user = $statement->fetch();
            } catch (PDOException $exception) {
                error_log('Loans module login query failed: ' . $exception->getMessage());
                http_response_code(503);
                require __DIR__ . '/unavailable.php';
                exit;
            }

            if (
                $user === false
                || !in_array($user['rol'], ['admin', 'prestatario'], true)
                || !password_verify($password, $user['password_hash'])
            ) {
                $error = 'Usuario o contraseña incorrectos.';
            } else {
                session_regenerate_id(true);
                $_SESSION['prestamos_user_id'] = (int) $user['id_usuario'];
                unset($_SESSION['prestamos_csrf']);
                header(
                    (int) $user['debe_cambiar_clave'] === 1
                        ? 'Location: cambiar_clave.php'
                        : 'Location: index.php'
                );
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
    <title>Iniciar sesión - Control de pagos - Rojas Rodriguez</title>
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
            <p class="eyebrow">ACCESO</p>
            <h2>Iniciar sesión</h2>
            <?php if ($flash !== null): ?>
                <p class="notice notice-success" role="status"><?= h($flash) ?></p>
            <?php endif; ?>
            <?php if ($error !== null): ?>
                <p class="notice notice-error" role="alert"><?= h($error) ?></p>
            <?php endif; ?>
            <form method="post" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                <label class="field">
                    Usuario
                    <input class="text-input" name="usuario" type="text" maxlength="250"
                        autocomplete="username" required>
                </label>
                <label class="field">
                    Contraseña
                    <input class="text-input" name="contrasenia" type="password"
                        autocomplete="current-password" required>
                </label>
                <button class="button button-primary" type="submit">Entrar</button>
            </form>
        </section>
    </main>
</body>
</html>
