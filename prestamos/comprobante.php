<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/receipt_storage.php';

$database = database_or_unavailable();
try {
    $user = require_authenticated_user($database);
    $receiptId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if ($receiptId === false || $receiptId === null || $receiptId < 1) {
        http_response_code(404);
        exit('Comprobante no encontrado.');
    }

    $statement = $database->prepare(
        "SELECT c.clave_almacenamiento, c.tipo_contenido, c.tamano_bytes, c.id_comprobante,
                p.id_usuario
         FROM dbo.prestamos_comprobantes AS c
         INNER JOIN dbo.prestamos_pagos AS pay ON pay.id_pago = c.id_pago
         INNER JOIN dbo.prestamos AS loan ON loan.id_prestamo = pay.id_prestamo
         INNER JOIN dbo.prestamos_prestatarios AS p
            ON p.id_prestatario = loan.id_prestatario
         WHERE c.id_comprobante = ?"
    );
    $statement->execute([$receiptId]);
    $receipt = $statement->fetch();
    if (
        $receipt === false
        || ($user['rol'] !== 'admin' && (int) $receipt['id_usuario'] !== (int) $user['id_usuario'])
    ) {
        http_response_code(404);
        exit('Comprobante no encontrado.');
    }

    $allowedMimeTypes = ['application/pdf', 'image/jpeg', 'image/png'];
    if (!in_array($receipt['tipo_contenido'], $allowedMimeTypes, true)) {
        error_log('Loans module receipt has an unsupported stored content type.');
        http_response_code(500);
        exit('No se pudo mostrar el comprobante.');
    }

    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    $contents = prestamos_load_receipt(
        (string) $receipt['clave_almacenamiento'],
        (int) $receipt['tamano_bytes']
    );
    $download = ($_GET['download'] ?? null) === '1';
    header('Content-Type: ' . $receipt['tipo_contenido']);
    header(
        'Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="comprobante-'
        . (int) $receipt['id_comprobante'] . '.' . $extensions[$receipt['tipo_contenido']] . '"'
    );
    header('Content-Length: ' . strlen($contents));
    header('X-Content-Type-Options: nosniff');
    echo $contents;
} catch (PDOException $error) {
    error_log('Loans module receipt query failed: ' . $error->getMessage());
    http_response_code(503);
    require __DIR__ . '/unavailable.php';
} catch (RuntimeException $error) {
    error_log('Loans module receipt storage failed: ' . $error->getMessage());
    http_response_code(503);
    exit('No se pudo recuperar el comprobante.');
}
