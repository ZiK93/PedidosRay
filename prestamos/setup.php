<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$setupKey = getenv('PRESTAMOS_SETUP_KEY');
if ($setupKey === false || $setupKey === '') {
    http_response_code(404);
    exit;
}

$database = database_or_unavailable();
try {
    $adminExists = $database->query(
        "SELECT TOP (1) id_usuario
         FROM dbo.prestamos_usuarios
         WHERE rol = 'admin'"
    )->fetch() !== false;
} catch (PDOException $error) {
    error_log('Loans module setup check failed: ' . $error->getMessage());
    http_response_code(503);
    require __DIR__ . '/unavailable.php';
    exit;
}

if ($adminExists) {
    header('Location: login.php');
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $providedSetupKey = post_string('setup_key');
    $username = trim(post_string('usuario'));
    $password = post_string('contrasenia');
    $passwordConfirmation = post_string('confirmar_contrasenia');

    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'La sesión del formulario venció. Recarga la página e inténtalo de nuevo.';
    } elseif (!hash_equals($setupKey, $providedSetupKey)) {
        $error = 'La clave de configuración no es válida.';
    } elseif ($username === '' || strlen($username) > 250) {
        $error = 'El usuario debe tener entre 1 y 250 caracteres.';
    } elseif (strlen($password) < 12) {
        $error = 'La contraseña debe tener al menos 12 caracteres.';
    } elseif (!hash_equals($password, $passwordConfirmation)) {
        $error = 'Las contraseñas no coinciden.';
    } else {
        try {
            $database->beginTransaction();
            $existingAdmin = $database->query(
                "SELECT TOP (1) id_usuario
                 FROM dbo.prestamos_usuarios WITH (TABLOCKX, HOLDLOCK)
                 WHERE rol = 'admin'"
            )->fetch();

            if ($existingAdmin !== false) {
                $database->rollBack();
                header('Location: login.php');
                exit;
            }

            $statement = $database->prepare(
                'INSERT INTO dbo.prestamos_usuarios (usuario, password_hash, rol)
                 VALUES (?, ?, ?)'
            );
            $statement->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                'admin',
            ]);
            $database->commit();

            $_SESSION['prestamos_flash'] = 'Administrador creado. Ya puedes iniciar sesión.';
            header('Location: login.php');
            exit;
        } catch (PDOException $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            error_log('Loans module admin setup failed: ' . $exception->getMessage());
            $error = 'No se pudo crear el administrador. Verifica si el usuario ya existe.';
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
    <title>Configuración inicial - Control de pagos - Rojas Rodriguez</title>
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
            <p class="eyebrow">SOLO UNA VEZ</p>
            <h2>Crear cuenta de administrador</h2>
            <p class="field-note">
                Esta pantalla se desactiva después de crear la primera cuenta administrativa.
                La clave de configuración se valida desde una variable de entorno local.
            </p>
            <?php if ($error !== null): ?>
                <p class="notice notice-error" role="alert"><?= h($error) ?></p>
            <?php endif; ?>
            <form method="post" action="setup.php">
                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                <label class="field">
                    Clave de configuración
                    <input class="text-input" name="setup_key" type="password"
                        autocomplete="off" required>
                </label>
                <label class="field">
                    Usuario
                    <input class="text-input" name="usuario" type="text" maxlength="250"
                        autocomplete="username" required>
                </label>
                <label class="field">
                    Contraseña (mínimo 12 caracteres)
                    <input class="text-input" name="contrasenia" type="password"
                        autocomplete="new-password" minlength="12" required>
                </label>
                <label class="field">
                    Confirmar contraseña
                    <input class="text-input" name="confirmar_contrasenia" type="password"
                        autocomplete="new-password" minlength="12" required>
                </label>
                <button class="button button-primary" type="submit">Crear administrador</button>
            </form>
        </section>
    </main>
</body>
</html>
