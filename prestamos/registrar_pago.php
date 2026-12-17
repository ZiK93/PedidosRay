<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/loan_logic.php';
require_once __DIR__ . '/receipt_storage.php';

if (!isset($_SESSION['prestamos_user_id'])) {
    header('Location: login.php');
    exit;
}

$database = database_or_unavailable();
try {
    $user = require_authenticated_user($database);
} catch (PDOException $error) {
    error_log('Loans module payment authorization query failed: ' . $error->getMessage());
    http_response_code(503);
    require __DIR__ . '/unavailable.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $user['rol'] !== 'admin') {
    http_response_code(403);
    exit('Acceso denegado.');
}

$loanId = filter_var(
    $_POST['id_prestamo'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$returnBorrowerId = filter_var(
    $_POST['id_prestatario'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($loanId === false || $returnBorrowerId === false) {
    http_response_code(400);
    exit('Préstamo no válido.');
}

$redirect = static function (int $borrowerId): never {
    header('Location: index.php?prestatario=' . $borrowerId);
    exit;
};

if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
    unset($_SESSION['prestamos_csrf']);
    $_SESSION['prestamos_error'] = 'La sesión del formulario venció. Inténtalo de nuevo.';
    $redirect($returnBorrowerId);
}

$timezone = new DateTimeZone('America/Costa_Rica');
$paidDateInput = post_string('fecha_pago');
$paidDate = DateTimeImmutable::createFromFormat('!Y-m-d', $paidDateInput, $timezone);
$today = new DateTimeImmutable('today', $timezone);
if (
    $paidDate === false
    || $paidDate->format('Y-m-d') !== $paidDateInput
    || $paidDate > $today
) {
    $_SESSION['prestamos_error'] = 'Ingresa una fecha de pago válida, no futura.';
    $redirect($returnBorrowerId);
}

$storedReceipt = null;
try {
    $database->beginTransaction();
    $statement = $database->prepare(
        "SELECT loan.id_prestamo, loan.id_prestatario, loan.capital_original,
                loan.tasa_mensual_puntos_base, loan.cuota_mensual,
                loan.fecha_primer_vencimiento, loan.modalidad
         FROM dbo.prestamos AS loan WITH (UPDLOCK, HOLDLOCK)
         INNER JOIN dbo.prestamos_prestatarios AS borrower
            ON borrower.id_prestatario = loan.id_prestatario
         INNER JOIN dbo.prestamos_usuarios AS borrower_user
            ON borrower_user.id_usuario = borrower.id_usuario
         WHERE loan.id_prestamo = ? AND loan.activo = 1
            AND loan.id_prestatario = ? AND borrower_user.activo = 1"
    );
    $statement->execute([$loanId, $returnBorrowerId]);
    $loan = $statement->fetch();
    if ($loan === false) {
        $database->rollBack();
        $_SESSION['prestamos_error'] = 'El préstamo seleccionado no está activo.';
        $redirect($returnBorrowerId);
    }

    $statement = $database->prepare(
        'SELECT numero_cuota, fecha_pago, saldo_capital_despues
         FROM dbo.prestamos_pagos
         WHERE id_prestamo = ?
         ORDER BY numero_cuota'
    );
    $statement->execute([(int) $loan['id_prestamo']]);
    $payments = $statement->fetchAll();
    $paymentsByInstallment = [];
    foreach ($payments as $payment) {
        $paymentsByInstallment[(int) $payment['numero_cuota']] = true;
    }

    $oldestPendingInstallment = null;
    if ($loan['modalidad'] === 'cuota_fija') {
        $firstDueDate = new DateTimeImmutable(
            substr((string) $loan['fecha_primer_vencimiento'], 0, 10),
            $timezone
        );
        $dueInstallments = prestamos_due_installments($firstDueDate, $today, $paymentsByInstallment);
        foreach ($dueInstallments as $installment) {
            if (!$installment['paid']) {
                $oldestPendingInstallment = $installment;
                break;
            }
        }
        if ($oldestPendingInstallment === null) {
            $database->rollBack();
            $_SESSION['prestamos_error'] = 'No hay una cuota vencida pendiente de registro.';
            $redirect($returnBorrowerId);
        }
    }

    $lastPayment = $payments === [] ? null : $payments[count($payments) - 1];
    if (
        $lastPayment !== null
        && $paidDate < new DateTimeImmutable((string) $lastPayment['fecha_pago'], $timezone)
    ) {
        $database->rollBack();
        $_SESSION['prestamos_error'] =
            'La fecha de pago no puede ser anterior a un pago ya registrado.';
        $redirect($returnBorrowerId);
    }

    $balanceCents = $lastPayment === null
        ? prestamos_money_to_cents((string) $loan['capital_original'])
        : prestamos_money_to_cents((string) $lastPayment['saldo_capital_despues']);
    $lastPaymentNumber = $lastPayment === null ? 0 : (int) $lastPayment['numero_cuota'];
    $statement = $database->prepare(
        'SELECT monto, aplicado_despues_cuota FROM dbo.prestamos_ajustes_capital
         WHERE id_prestamo = ? AND aplicado_despues_cuota >= ?'
    );
    $statement->execute([(int) $loan['id_prestamo'], $lastPaymentNumber]);
    $balanceCents = prestamos_balance_with_adjustments($balanceCents, $lastPaymentNumber, $statement->fetchAll());

    if ($loan['modalidad'] === 'abono_libre') {
        try {
            $paymentCents = prestamos_money_to_cents(post_string('monto_abono'));
        } catch (InvalidArgumentException | OverflowException $error) {
            throw new InvalidArgumentException('Ingresa un monto de abono válido, con hasta dos decimales.');
        }
        $calculation = prestamos_calculate_free_payment($balanceCents, $paymentCents);
        $paymentNumber = $lastPaymentNumber + 1;
        $dueDate = null;
    } else {
        $monthlyPaymentCents = prestamos_money_to_cents((string) $loan['cuota_mensual']);
        $latePayment = $paidDate->format('Y-m-d') > $oldestPendingInstallment['due_date'];
        $calculation = prestamos_calculate_installment(
            $balanceCents,
            $monthlyPaymentCents,
            (int) $loan['tasa_mensual_puntos_base'],
            $latePayment
        );
        $paymentNumber = $oldestPendingInstallment['number'];
        $dueDate = $oldestPendingInstallment['due_date'];
    }

    $storedReceipt = prestamos_store_receipt($_FILES['comprobante'] ?? null);
    $statement = $database->prepare(
        'INSERT INTO dbo.prestamos_pagos
            (id_prestamo, numero_cuota, fecha_vencimiento, fecha_pago, monto_pagado,
             interes_aplicado, abono_capital, saldo_capital_despues, registrado_por)
         OUTPUT INSERTED.id_pago
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        (int) $loan['id_prestamo'],
        $paymentNumber,
        $dueDate,
        $paidDate->format('Y-m-d'),
        prestamos_cents_to_money($calculation['payment_cents']),
        prestamos_cents_to_money($calculation['interest_cents']),
        prestamos_cents_to_money($calculation['principal_cents']),
        prestamos_cents_to_money($calculation['balance_cents']),
        (int) $user['id_usuario'],
    ]);
    $paymentId = (int) $statement->fetchColumn();

    if ($storedReceipt !== null) {
        $statement = $database->prepare(
            'INSERT INTO dbo.prestamos_comprobantes
                (id_pago, clave_almacenamiento, nombre_archivo, tipo_contenido,
                 tamano_bytes, cargado_por)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            $paymentId,
            $storedReceipt['filename'],
            $storedReceipt['display_name'],
            $storedReceipt['mime_type'],
            $storedReceipt['size'],
            (int) $user['id_usuario'],
        ]);
    }

    if ($calculation['balance_cents'] === 0) {
        $statement = $database->prepare(
            'UPDATE dbo.prestamos SET activo = 0 WHERE id_prestamo = ? AND activo = 1'
        );
        $statement->execute([(int) $loan['id_prestamo']]);
    }

    $database->commit();
    $_SESSION['prestamos_flash'] = $storedReceipt === null
        ? 'Pago registrado correctamente.'
        : 'Pago y comprobante registrados correctamente.';
    $redirect($returnBorrowerId);
} catch (PDOException $error) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    prestamos_remove_stored_receipt($storedReceipt);
    error_log('Loans module payment recording failed: ' . $error->getMessage());
    $_SESSION['prestamos_error'] = 'No se pudo registrar el pago. No se guardó ningún cambio.';
    $redirect($returnBorrowerId);
} catch (InvalidArgumentException | DomainException $error) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    prestamos_remove_stored_receipt($storedReceipt);
    $_SESSION['prestamos_error'] = $error instanceof DomainException
        ? 'La cuota configurada no permite reducir el saldo; revisa las condiciones del préstamo.'
        : $error->getMessage();
    $redirect($returnBorrowerId);
} catch (RuntimeException $error) {
    if ($database->inTransaction()) {
        $database->rollBack();
    }
    prestamos_remove_stored_receipt($storedReceipt);
    error_log('Loans module payment processing failed: ' . $error->getMessage());
    $_SESSION['prestamos_error'] = 'No se pudo procesar el pago. No se guardó ningún cambio.';
    $redirect($returnBorrowerId);
}
