<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/loan_logic.php';

if (!isset($_SESSION['prestamos_user_id'])) {
    header('Location: login.php');
    exit;
}

$database = database_or_unavailable();
$error = take_error();
$flash = take_flash();
$showAccountForm = false;

try {
    $user = require_authenticated_user($database);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($user['rol'] !== 'admin') {
            http_response_code(403);
            exit('Acceso denegado.');
        }
        $action = post_string('action');
        if (!in_array($action, ['crear_prestatario', 'crear_prestamo'], true)) {
            http_response_code(400);
            exit('Acción no válida.');
        }
        if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
            unset($_SESSION['prestamos_csrf']);
            http_response_code(403);
            $error = 'La sesión del formulario venció. Inténtalo de nuevo.';
        } else {
            $showAccountForm = $action === 'crear_prestatario';
            if ($action === 'crear_prestatario') {
                $name = trim(post_string('nombre'));
                $username = trim(post_string('usuario'));
                $password = post_string('contrasenia');
                $passwordConfirmation = post_string('confirmar_contrasenia');

                if ($name === '' || strlen($name) > 250) {
                    $error = 'El nombre debe tener entre 1 y 250 caracteres.';
                } elseif ($username === '' || strlen($username) > 250) {
                    $error = 'El usuario debe tener entre 1 y 250 caracteres.';
                } elseif (strlen($password) < 6) {
                    $error = 'La contraseña temporal debe tener al menos 6 caracteres.';
                } elseif (!hash_equals($password, $passwordConfirmation)) {
                    $error = 'Las contraseñas no coinciden.';
                } else {
                    try {
                        $database->beginTransaction();
                        $statement = $database->prepare(
                            "INSERT INTO dbo.prestamos_usuarios
                                (usuario, password_hash, rol, activo, debe_cambiar_clave)
                             OUTPUT INSERTED.id_usuario
                             VALUES (?, ?, 'prestatario', 1, 1)"
                        );
                        $statement->execute([
                            $username,
                            password_hash($password, PASSWORD_DEFAULT),
                        ]);
                        $userId = (int) $statement->fetchColumn();

                        $statement = $database->prepare(
                            'INSERT INTO dbo.prestamos_prestatarios (id_usuario, nombre)
                             VALUES (?, ?)'
                        );
                        $statement->execute([$userId, $name]);
                        $database->commit();

                        $_SESSION['prestamos_flash'] =
                            'Cuenta creada. Entrega la contraseña temporal de forma segura; se cambiará al primer ingreso.';
                        header('Location: index.php');
                        exit;
                    } catch (PDOException $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        error_log('Loans module borrower account creation failed: ' . $exception->getMessage());
                        $error = 'No se pudo crear la cuenta. Verifica si el usuario ya existe.';
                    }
                }
            } else {
                $borrowerId = filter_var(
                    $_POST['id_prestatario'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );
                $principal = post_string('capital_original');
                $monthlyPayment = post_string('cuota_mensual');
                $firstDueDate = post_string('fecha_primer_vencimiento');
                $modality = post_string('modalidad');
                $paymentMethod = post_string('calculo_cuota');
                $validDate = DateTimeImmutable::createFromFormat('!Y-m-d', $firstDueDate);

                if ($borrowerId === false) {
                    $error = 'Selecciona un prestatario válido.';
                } elseif (!preg_match('/\A[1-9][0-9]{0,13}\z/', $principal)) {
                    $error = 'El capital debe ser un monto entero mayor que cero.';
                } elseif (!in_array($modality, ['cuota_fija', 'abono_libre'], true)) {
                    $error = 'Selecciona una modalidad de préstamo válida.';
                } elseif ($modality === 'cuota_fija' && !in_array($paymentMethod, ['manual', '60_meses'], true)) {
                    $error = 'Selecciona cómo calcular la cuota.';
                } elseif ($modality === 'cuota_fija' && $paymentMethod === 'manual'
                    && !preg_match('/\A[1-9][0-9]{0,13}(?:\.[0-9]{1,2})?\z/', $monthlyPayment)) {
                    $error = 'La cuota mensual debe ser un monto mayor que cero, con hasta dos decimales.';
                } elseif ($modality === 'cuota_fija'
                    && ($validDate === false || $validDate->format('Y-m-d') !== $firstDueDate)) {
                    $error = 'Ingresa una fecha válida para el primer vencimiento.';
                } elseif ($modality === 'cuota_fija') {
                    try {
                        if ($paymentMethod === '60_meses') {
                            $monthlyPayment = prestamos_cents_to_money(
                                prestamos_fixed_payment_60_months(prestamos_money_to_cents($principal))
                            );
                        }
                        prestamos_calculate_installment(
                            prestamos_money_to_cents($principal),
                            prestamos_money_to_cents($monthlyPayment),
                            200,
                            false
                        );
                    } catch (DomainException $exception) {
                        $error = 'La cuota debe ser mayor que el interés mensual inicial para reducir el saldo.';
                    } catch (OverflowException $exception) {
                        $error = 'El monto indicado excede el límite permitido.';
                    }
                }

                if ($error === null) {
                    try {
                        $database->beginTransaction();
                        $statement = $database->prepare(
                            "SELECT p.id_prestatario
                             FROM dbo.prestamos_prestatarios AS p WITH (UPDLOCK, HOLDLOCK)
                             INNER JOIN dbo.prestamos_usuarios AS u
                                ON u.id_usuario = p.id_usuario
                             WHERE p.id_prestatario = ? AND u.rol = 'prestatario' AND u.activo = 1"
                        );
                        $statement->execute([$borrowerId]);
                        $validBorrower = $statement->fetchColumn();

                        if ($validBorrower === false) {
                            $database->rollBack();
                            $error = 'El prestatario seleccionado no está disponible.';
                        } else {
                            $statement = $database->prepare(
                                'SELECT id_prestamo
                                 FROM dbo.prestamos WITH (UPDLOCK, HOLDLOCK)
                                 WHERE id_prestatario = ? AND activo = 1'
                            );
                            $statement->execute([$borrowerId]);
                            if ($statement->fetchColumn() !== false) {
                                $database->rollBack();
                                $error = 'Este prestatario ya tiene un préstamo activo.';
                            } else {
                                $statement = $database->prepare(
                                    'INSERT INTO dbo.prestamos
                                        (id_prestatario, capital_original, tasa_mensual_puntos_base,
                                         cuota_mensual, fecha_primer_vencimiento, creado_por, modalidad)
                                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                                );
                                $statement->execute([
                                    $borrowerId,
                                    $principal,
                                    $modality === 'cuota_fija' ? 200 : 0,
                                    $modality === 'cuota_fija' ? $monthlyPayment : null,
                                    $modality === 'cuota_fija' ? $firstDueDate : null,
                                    (int) $user['id_usuario'],
                                    $modality,
                                ]);
                                $database->commit();

                                $_SESSION['prestamos_flash'] = 'Préstamo registrado correctamente.';
                                header('Location: index.php?prestatario=' . (int) $borrowerId);
                                exit;
                            }
                        }
                    } catch (PDOException $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        error_log('Loans module loan creation failed: ' . $exception->getMessage());
                        $error = 'No se pudo registrar el préstamo. Revisa los datos e inténtalo de nuevo.';
                    }
                }
            }
        }
    }

    $borrowers = [];
    $selectedBorrower = null;
    $selectedLoan = null;
    $loanPayments = [];
    $receiptsByPayment = [];
    $currentBalanceCents = 0;
    $paidMonthCount = 0;
    $pendingMonthCount = 0;
    $oldestPendingInstallment = null;
    if ($user['rol'] === 'admin') {
        $statement = $database->query(
            "SELECT p.id_prestatario, p.nombre
             FROM dbo.prestamos_prestatarios AS p
             INNER JOIN dbo.prestamos_usuarios AS u ON u.id_usuario = p.id_usuario
             WHERE u.rol = 'prestatario' AND u.activo = 1
             ORDER BY p.nombre"
        );
        $borrowers = $statement->fetchAll();

        $requestedBorrowerId = filter_input(INPUT_GET, 'prestatario', FILTER_VALIDATE_INT);
        if (
            $_SERVER['REQUEST_METHOD'] === 'POST'
            && post_string('action') === 'crear_prestamo'
        ) {
            $requestedBorrowerId = filter_var(
                $_POST['id_prestatario'] ?? null,
                FILTER_VALIDATE_INT
            );
        }
        if ($requestedBorrowerId !== false && $requestedBorrowerId !== null) {
            foreach ($borrowers as $borrower) {
                if ((int) $borrower['id_prestatario'] === $requestedBorrowerId) {
                    $selectedBorrower = $borrower;
                    break;
                }
            }
        }
    } else {
        $statement = $database->prepare(
            'SELECT id_prestatario, nombre
             FROM dbo.prestamos_prestatarios
             WHERE id_usuario = ?'
        );
        $statement->execute([(int) $user['id_usuario']]);
        $selectedBorrower = $statement->fetch() ?: null;
    }

    if ($selectedBorrower !== null) {
        $statement = $database->prepare(
            'SELECT TOP (1) id_prestamo, capital_original, tasa_mensual_puntos_base,
                    cuota_mensual, fecha_primer_vencimiento, activo, modalidad
             FROM dbo.prestamos
             WHERE id_prestatario = ?
             ORDER BY CASE WHEN activo = 1 THEN 0 ELSE 1 END, id_prestamo DESC'
        );
        $statement->execute([(int) $selectedBorrower['id_prestatario']]);
        $selectedLoan = $statement->fetch() ?: null;
    }

    if ($selectedLoan !== null) {
        $statement = $database->prepare(
            'SELECT id_pago, numero_cuota, fecha_vencimiento, fecha_pago, monto_pagado,
                    interes_aplicado, abono_capital, saldo_capital_despues
             FROM dbo.prestamos_pagos
             WHERE id_prestamo = ?
             ORDER BY numero_cuota'
        );
        $statement->execute([(int) $selectedLoan['id_prestamo']]);
        $loanPayments = $statement->fetchAll();
        $paymentsByInstallment = [];
        foreach ($loanPayments as $payment) {
            $paymentsByInstallment[(int) $payment['numero_cuota']] = true;
        }

        $lastPayment = $loanPayments === [] ? null : $loanPayments[count($loanPayments) - 1];
        $currentBalanceCents = $lastPayment === null
            ? prestamos_money_to_cents((string) $selectedLoan['capital_original'])
            : prestamos_money_to_cents((string) $lastPayment['saldo_capital_despues']);
        $lastPaymentNumber = $lastPayment === null ? 0 : (int) $lastPayment['numero_cuota'];
        $statement = $database->prepare(
            'SELECT monto, aplicado_despues_cuota FROM dbo.prestamos_ajustes_capital WHERE id_prestamo = ?'
        );
        $statement->execute([(int) $selectedLoan['id_prestamo']]);
        $adjustments = $statement->fetchAll();
        $totalAdjustmentsCents = prestamos_balance_with_adjustments(0, 0, $adjustments);
        $currentBalanceCents = prestamos_balance_with_adjustments($currentBalanceCents, $lastPaymentNumber, $adjustments);
        $paidMonthCount = count($loanPayments);

        if ($currentBalanceCents > 0 && $selectedLoan['modalidad'] === 'cuota_fija') {
            $timezone = new DateTimeZone('America/Costa_Rica');
            $today = new DateTimeImmutable('today', $timezone);
            $firstDueDate = new DateTimeImmutable(
                substr((string) $selectedLoan['fecha_primer_vencimiento'], 0, 10),
                $timezone
            );
            $dueInstallments = prestamos_due_installments(
                $firstDueDate,
                $today,
                $paymentsByInstallment
            );
            foreach ($dueInstallments as $installment) {
                if ($installment['paid']) {
                    continue;
                }
                $pendingMonthCount++;
                if ($oldestPendingInstallment === null) {
                    $oldestPendingInstallment = $installment;
                }
            }
        }

        $statement = $database->prepare(
            'SELECT receipt.id_comprobante, receipt.id_pago, receipt.nombre_archivo
             FROM dbo.prestamos_comprobantes AS receipt
             INNER JOIN dbo.prestamos_pagos AS payment ON payment.id_pago = receipt.id_pago
             WHERE payment.id_prestamo = ?
             ORDER BY payment.numero_cuota, receipt.id_comprobante'
        );
        $statement->execute([(int) $selectedLoan['id_prestamo']]);
        foreach ($statement->fetchAll() as $receipt) {
            $receiptsByPayment[(int) $receipt['id_pago']][] = $receipt;
        }
    }
} catch (PDOException $error) {
    error_log('Loans module dashboard query failed: ' . $error->getMessage());
    http_response_code(503);
    require __DIR__ . '/unavailable.php';
    exit;
}

$token = csrf_token();
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Control de pagos - Rojas Rodriguez</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <header class="topbar">
        <div>
            <h1>Control de pagos - Rojas Rodriguez</h1>
        </div>
        <form method="post" action="logout.php">
            <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
            <button class="button button-secondary" type="submit">Cerrar sesión</button>
        </form>
    </header>
    <main>
        <section class="section-heading">
            <div>
                <p class="eyebrow">CUENTA</p>
                <h2><?= h((string) $user['usuario']) ?></h2>
            </div>
            <span class="badge">
                <?= $user['rol'] === 'admin' ? 'Administrador' : 'Prestatario' ?>
            </span>
        </section>

        <?php if ($flash !== null): ?>
            <p class="notice notice-success" role="status"><?= h($flash) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p class="notice notice-error" role="alert"><?= h($error) ?></p>
        <?php endif; ?>

        <?php if ($user['rol'] === 'admin'): ?>
            <section class="panel borrowers-panel">
                <div class="panel-heading admin-panel-heading">
                    <div>
                        <p class="eyebrow">ADMINISTRACIÓN</p>
                        <h2>Prestatarios</h2>
                    </div>
                    <details class="account-details" <?= $showAccountForm ? 'open' : '' ?>>
                        <summary class="button button-primary account-toggle">Nueva cuenta</summary>
                        <div class="account-panel-content">
                            <p class="eyebrow">NUEVA CUENTA</p>
                            <h2>Crear cuenta de prestatario</h2>
                            <p class="field-note">
                                La contraseña temporal se guarda como hash. El prestatario deberá cambiarla al iniciar sesión.
                                Comparte la contraseña temporal por un medio seguro, no por este sitio.
                            </p>
                            <form class="account-form" method="post" action="index.php">
                                <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                                <input type="hidden" name="action" value="crear_prestatario">
                                <label class="field">
                                    Nombre
                                    <input class="text-input" name="nombre" type="text" maxlength="250"
                                        value="<?= h(post_string('nombre')) ?>" autocomplete="name" required>
                                </label>
                                <label class="field">
                                    Usuario para iniciar sesión
                                    <input class="text-input" name="usuario" type="text" maxlength="250"
                                        value="<?= h(post_string('usuario')) ?>" autocomplete="off" required>
                                </label>
                                <label class="field">
                                    Contraseña temporal (mínimo 6 caracteres)
                                    <input class="text-input" name="contrasenia" type="password"
                                        autocomplete="new-password" minlength="6" required>
                                </label>
                                <label class="field">
                                    Confirmar contraseña temporal
                                    <input class="text-input" name="confirmar_contrasenia" type="password"
                                        autocomplete="new-password" minlength="6" required>
                                </label>
                                <button class="button button-primary" type="submit">Crear cuenta</button>
                            </form>
                        </div>
                    </details>
                </div>
                <?php if ($borrowers === []): ?>
                    <p class="empty-state">Aún no hay cuentas de prestatario.</p>
                <?php else: ?>
                    <nav class="borrower-list" aria-label="Cuentas de prestatarios">
                        <?php foreach ($borrowers as $borrower): ?>
                            <a class="borrower-link"
                                href="index.php?prestatario=<?= (int) $borrower['id_prestatario'] ?>">
                                <?= h((string) $borrower['nombre']) ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                <?php endif; ?>
                <?php if ($selectedBorrower !== null): ?>
                    <h3 class="selected-borrower">
                        Cuenta seleccionada: <?= h((string) $selectedBorrower['nombre']) ?>
                    </h3>
                <?php endif; ?>
            </section>

            <?php if ($selectedBorrower !== null && $selectedLoan === null): ?>
                <section class="panel">
                    <p class="eyebrow">CONDICIONES DEL PRÉSTAMO</p>
                    <h2>Registrar préstamo para <?= h((string) $selectedBorrower['nombre']) ?></h2>
                    <p class="field-note">
                        Elige cuota fija al 2% mensual o abonos libres sin intereses.
                    </p>
                    <form class="account-form" method="post" action="index.php">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="action" value="crear_prestamo">
                        <input type="hidden" name="id_prestatario"
                            value="<?= (int) $selectedBorrower['id_prestatario'] ?>">
                        <label class="field">
                            Modalidad
                            <select class="text-input" name="modalidad">
                                <option value="cuota_fija">Cuota fija al 2% mensual</option>
                                <option value="abono_libre">Abonos libres sin intereses</option>
                            </select>
                        </label>
                        <label class="field">
                            Capital original (₡)
                            <input class="text-input" name="capital_original" type="number"
                                min="1" step="1" value="<?= h(post_string('capital_original') ?: '6000000') ?>" required>
                        </label>
                        <label class="field">
                            Cálculo para cuota fija
                            <select class="text-input" name="calculo_cuota">
                                <option value="manual">Cuota indicada manualmente</option>
                                <option value="60_meses">Calcular a 60 meses</option>
                            </select>
                        </label>
                        <label class="field">
                            Cuota mensual manual (₡; solo si se selecciona cálculo manual)
                            <input class="text-input" name="cuota_mensual" type="number"
                                min="0.01" step="0.01" value="<?= h(post_string('cuota_mensual') ?: '172608') ?>">
                        </label>
                        <label class="field">
                            Tasa mensual
                            <input class="text-input" type="text" value="2% fija / 0% abonos libres" readonly>
                        </label>
                        <label class="field">
                            Fecha del primer vencimiento
                            <input class="text-input" name="fecha_primer_vencimiento" type="date"
                                value="<?= h(post_string('fecha_primer_vencimiento')) ?>">
                        </label>
                        <button class="button button-primary" type="submit">Guardar condiciones</button>
                    </form>
                </section>
            <?php endif; ?>

        <?php elseif ($selectedBorrower !== null): ?>
            <section class="panel">
                <p class="eyebrow">TU CUENTA</p>
                <h2><?= h((string) $selectedBorrower['nombre']) ?></h2>
            </section>
            <?php if ($selectedLoan === null): ?>
                <section class="panel">
                    <p class="empty-state">El administrador aún no ha registrado las condiciones de tu préstamo.</p>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <section class="panel">
                <p class="notice notice-error" role="alert">
                    Esta cuenta aún no está vinculada a un perfil de prestatario. Contacta al administrador.
                </p>
            </section>
        <?php endif; ?>

        <?php if ($selectedBorrower !== null && $selectedLoan !== null): ?>
            <section class="panel">
                <p class="eyebrow">
                    <?= $user['rol'] === 'admin' ? 'DETALLE DEL PRÉSTAMO' : 'TU PRÉSTAMO' ?>
                </p>
                <h2>
                    <?= (int) $selectedLoan['activo'] === 1 ? 'Préstamo activo' : 'Préstamo liquidado' ?>
                    <?php if ($user['rol'] === 'admin'): ?>
                        - <?= h((string) $selectedBorrower['nombre']) ?>
                    <?php endif; ?>
                </h2>
                <div class="metrics loan-metrics">
                    <article class="metric-card">
                        <span>Capital original</span>
                        <strong>₡<?= number_format((float) $selectedLoan['capital_original'], 0, ',', '.') ?></strong>
                    </article>
                    <?php if ($totalAdjustmentsCents > 0): ?>
                        <article class="metric-card">
                            <span>Capital adicional</span>
                            <strong>₡<?= number_format($totalAdjustmentsCents / 100, 2, ',', '.') ?></strong>
                        </article>
                    <?php endif; ?>
                    <article class="metric-card">
                        <span>Saldo de capital</span>
                        <strong>₡<?= number_format($currentBalanceCents / 100, 2, ',', '.') ?></strong>
                    </article>
                    <article class="metric-card">
                        <span>Interés mensual</span>
                        <strong><?= number_format((int) $selectedLoan['tasa_mensual_puntos_base'] / 100, 2, ',', '.') ?>%</strong>
                    </article>
                    <?php if ($selectedLoan['modalidad'] === 'cuota_fija'): ?>
                    <article class="metric-card">
                        <span>Cuota mensual</span>
                        <strong>₡<?= number_format((float) $selectedLoan['cuota_mensual'], 2, ',', '.') ?></strong>
                    </article>
                    <article class="metric-card">
                        <span>Meses pagados</span>
                        <strong><?= $paidMonthCount ?></strong>
                    </article>
                    <article class="metric-card">
                        <span>Cuotas vencidas pendientes</span>
                        <strong><?= $pendingMonthCount ?></strong>
                    </article>
                    <article class="metric-card">
                        <span>Primer vencimiento</span>
                        <strong><?= h(date('d/m/Y', strtotime((string) $selectedLoan['fecha_primer_vencimiento']))) ?></strong>
                    </article>
                    <?php endif; ?>
                </div>
                <p class="field-note">
                    <?php if ($selectedLoan['modalidad'] === 'abono_libre'): ?>
                    Abonos libres sin intereses ni fechas de vencimiento, hasta liquidar el saldo.
                    <?php else: ?>
                    Los pagos se aplican a la cuota pendiente más antigua. Si se registra después del vencimiento,
                    el interés de esa cuota se condona; el pago completo se aplica al capital.
                    <?php endif; ?>
                </p>
            </section>

            <?php if ($user['rol'] === 'admin' && (int) $selectedLoan['activo'] === 1
                && $selectedLoan['modalidad'] === 'abono_libre'): ?>
                <section class="panel">
                    <p class="eyebrow">REGISTRAR ABONO</p>
                    <h2>Abono libre</h2>
                    <form class="account-form" method="post" action="registrar_pago.php"
                        enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="id_prestamo" value="<?= (int) $selectedLoan['id_prestamo'] ?>">
                        <input type="hidden" name="id_prestatario" value="<?= (int) $selectedBorrower['id_prestatario'] ?>">
                        <label class="field">
                            Monto del abono (₡)
                            <input class="text-input" name="monto_abono" type="number" min="0.01"
                                max="<?= h(prestamos_cents_to_money($currentBalanceCents)) ?>" step="0.01" required>
                        </label>
                        <label class="field">
                            Fecha real del pago
                            <input class="text-input" name="fecha_pago" type="date"
                                value="<?= h((new DateTimeImmutable('today', new DateTimeZone('America/Costa_Rica')))->format('Y-m-d')) ?>"
                                max="<?= h((new DateTimeImmutable('today', new DateTimeZone('America/Costa_Rica')))->format('Y-m-d')) ?>" required>
                        </label>
                        <label class="field">
                            Comprobante (opcional; PDF, JPG o PNG, máximo 2 MB)
                            <input class="text-input" name="comprobante" type="file"
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                        </label>
                        <button class="button button-primary" type="submit">Registrar abono</button>
                    </form>
                </section>
            <?php endif; ?>

            <?php if (
                $user['rol'] === 'admin'
                && (int) $selectedLoan['activo'] === 1
                && $selectedLoan['modalidad'] === 'cuota_fija'
                && $oldestPendingInstallment !== null
            ): ?>
                <?php
                $defaultPaymentDate = $oldestPendingInstallment['due_date'];
                if ($loanPayments !== []) {
                    $lastPaymentDate = substr(
                        (string) $loanPayments[count($loanPayments) - 1]['fecha_pago'],
                        0,
                        10
                    );
                    if ($lastPaymentDate > $defaultPaymentDate) {
                        $defaultPaymentDate = $lastPaymentDate;
                    }
                }
                $paymentWillBeLate = $defaultPaymentDate > $oldestPendingInstallment['due_date'];
                $scheduledPayment = prestamos_calculate_installment(
                    $currentBalanceCents,
                    prestamos_money_to_cents((string) $selectedLoan['cuota_mensual']),
                    (int) $selectedLoan['tasa_mensual_puntos_base'],
                    $paymentWillBeLate
                );
                ?>
                <section class="panel">
                    <p class="eyebrow">REGISTRAR PAGO</p>
                    <h2>Cuota <?= (int) $oldestPendingInstallment['number'] ?>
                        (vencimiento <?= h(date('d/m/Y', strtotime($oldestPendingInstallment['due_date']))) ?>)</h2>
                    <p class="field-note">
                        Monto de la cuota completa: ₡<?= number_format($scheduledPayment['payment_cents'] / 100, 2, ',', '.') ?>.
                        Confirma la fecha real del pago; si fue después del vencimiento, el interés de esa cuota se condona.
                        La última cuota se ajusta al saldo restante para evitar cobrar de más.
                    </p>
                    <form class="account-form" method="post" action="registrar_pago.php"
                        enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h($token) ?>">
                        <input type="hidden" name="id_prestamo" value="<?= (int) $selectedLoan['id_prestamo'] ?>">
                        <input type="hidden" name="id_prestatario"
                            value="<?= (int) $selectedBorrower['id_prestatario'] ?>">
                        <label class="field">
                            Fecha real del pago
                            <input class="text-input" name="fecha_pago" type="date"
                                value="<?= h($defaultPaymentDate) ?>"
                                max="<?= h((new DateTimeImmutable('today', new DateTimeZone('America/Costa_Rica')))->format('Y-m-d')) ?>"
                                required>
                        </label>
                        <label class="field">
                            Comprobante (opcional; PDF, JPG o PNG, máximo 2 MB)
                            <input class="text-input" name="comprobante" type="file"
                                accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                        </label>
                        <button class="button button-primary" type="submit">Registrar cuota completa</button>
                    </form>
                </section>
            <?php elseif ($user['rol'] === 'admin' && (int) $selectedLoan['activo'] === 1
                && $selectedLoan['modalidad'] === 'cuota_fija'): ?>
                <section class="panel">
                    <p class="empty-state">No hay una cuota vencida pendiente de registro.</p>
                </section>
            <?php endif; ?>

            <section class="panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow">HISTORIAL</p>
                        <h2>Pagos realizados</h2>
                    </div>
                </div>
                <?php if ($loanPayments === []): ?>
                    <p class="empty-state">Todavía no hay pagos registrados.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th><?= $selectedLoan['modalidad'] === 'abono_libre' ? 'Abono' : 'Cuota' ?></th>
                                    <?php if ($selectedLoan['modalidad'] === 'cuota_fija'): ?>
                                        <th>Vencimiento</th>
                                    <?php endif; ?>
                                    <th>Fecha de pago</th>
                                    <th>Monto</th>
                                    <th>Interés</th>
                                    <th>Abono a capital</th>
                                    <th>Saldo de capital</th>
                                    <th>Comprobante</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($loanPayments as $payment): ?>
                                    <tr>
                                        <td><?= (int) $payment['numero_cuota'] ?></td>
                                        <?php if ($selectedLoan['modalidad'] === 'cuota_fija'): ?>
                                            <td><?= h(date('d/m/Y', strtotime((string) $payment['fecha_vencimiento']))) ?></td>
                                        <?php endif; ?>
                                        <td><?= h(date('d/m/Y', strtotime((string) $payment['fecha_pago']))) ?></td>
                                        <td>₡<?= number_format((float) $payment['monto_pagado'], 2, ',', '.') ?></td>
                                        <td>₡<?= number_format((float) $payment['interes_aplicado'], 2, ',', '.') ?></td>
                                        <td>₡<?= number_format((float) $payment['abono_capital'], 2, ',', '.') ?></td>
                                        <td>₡<?= number_format((float) $payment['saldo_capital_despues'], 2, ',', '.') ?></td>
                                        <td>
                                            <?php foreach ($receiptsByPayment[(int) $payment['id_pago']] ?? [] as $receipt): ?>
                                                <span><?= h((string) $receipt['nombre_archivo']) ?></span>
                                                <br>
                                                <a href="comprobante.php?id=<?= (int) $receipt['id_comprobante'] ?>"
                                                    target="_blank" rel="noopener">Ver</a>
                                                <span aria-hidden="true"> · </span>
                                                <a href="comprobante.php?id=<?= (int) $receipt['id_comprobante'] ?>&amp;download=1">
                                                    Descargar
                                                </a>
                                            <?php endforeach; ?>
                                            <?php if (($receiptsByPayment[(int) $payment['id_pago']] ?? []) === []): ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="panel">
            <p class="field-note">
                Los comprobantes se guardan fuera del directorio público. Solo el administrador puede registrarlos.
            </p>
        </section>
    </main>
</body>
</html>
