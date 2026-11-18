<?php
session_start();
$usuario = $_SESSION['user'];
$flag = 0;
$cliente = $_POST['data_id_cliente'] ?? null;

if ($cliente !== null && $cliente !== '') {
    $dataCliente = explode('|', $cliente);
    if (count($dataCliente) === 2) {
        $id_cliente = $dataCliente[0];
        $id_pedido = $dataCliente[1];
        $items = [];
        foreach ($_POST as $product_slug => $cantidad) {
            if ($product_slug === 'data_id_cliente' || $cantidad === '' || $cantidad === '0') {
                continue;
            }

            $items[$product_slug] = $cantidad;
        }

        require_once('../config.php');
        $conn = connect_to_database();
        $conn->beginTransaction();
        db_execute(
            $conn,
            'DELETE FROM pedido WHERE id_pedido = ? AND usuario = ?',
            [$id_pedido, $usuario]
        );
        db_execute(
            $conn,
            'DELETE FROM detalle WHERE fk_pedido = ? AND usuario = ?',
            [$id_pedido, $usuario]
        );
        $pedidoParameters = [$id_cliente, getActualDate(), $usuario];
        if (strtolower(getenv('DB_CONNECTION') ?: 'mysql') === 'sqlsrv') {
            $id_nuevo_pedido = (int) db_query(
                $conn,
                'INSERT INTO pedido (fk_cliente, fecha, usuario) OUTPUT INSERTED.id_pedido VALUES (?, ?, ?)',
                $pedidoParameters
            )->fetchColumn();
        } else {
            db_execute(
                $conn,
                'INSERT INTO pedido (fk_cliente, fecha, usuario) VALUES (?, ?, ?)',
                $pedidoParameters
            );
            $id_nuevo_pedido = (int) $conn->lastInsertId();
        }

        foreach ($items as $product_slug => $cantidad) {
            db_execute(
                $conn,
                'INSERT INTO detalle (fk_pedido, slug_producto, cantidad, usuario) VALUES (?, ?, ?, ?)',
                [$id_nuevo_pedido, $product_slug, $cantidad, $usuario]
            );
            db_execute(
                $conn,
                'UPDATE cliente SET completado = 1 WHERE id_cliente = ? AND usuario = ?',
                [$id_cliente, $usuario]
            );
            $flag = 1;
        }

        if ($flag === 0) {
            db_execute(
                $conn,
                'DELETE FROM pedido WHERE id_pedido = ? AND usuario = ?',
                [$id_nuevo_pedido, $usuario]
            );
            db_execute(
                $conn,
                'UPDATE cliente SET completado = 0 WHERE id_cliente = ? AND usuario = ?',
                [$id_cliente, $usuario]
            );
            $flag = 99;
        }

        $conn->commit();
    }
}

echo $flag;

function getActualDate()
{
    $date = new DateTime(date('d-M-Y H:i:s'));
    $date->setTimezone(new DateTimeZone('America/Costa_Rica'));

    return $date->format('d-M-Y');
}
?>
