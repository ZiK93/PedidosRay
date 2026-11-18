<?php
session_start();
$usuario = $_SESSION['user'];
$flag = false;
$id_cliente = $_POST['data_id_cliente'] ?? null;

if ($id_cliente !== null && $id_cliente !== '') {
    $items = [];
    foreach ($_POST as $product_slug => $cantidad) {
        if ($product_slug === 'data_id_cliente' || $cantidad === '' || $cantidad === '0') {
            continue;
        }

        $items[$product_slug] = $cantidad;
    }

    if ($items) {
        require_once('../config.php');
        $conn = connect_to_database();
        $fecha = getActualDate();
        $existingOrder = db_query(
            $conn,
            'SELECT id_pedido FROM pedido WHERE fk_cliente = ? AND fecha = ? AND usuario = ?',
            [$id_cliente, $fecha, $usuario]
        )->fetchColumn();

        if ($existingOrder === false) {
            $conn->beginTransaction();
            $pedidoParameters = [$id_cliente, $fecha, $usuario];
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
            }
            db_execute(
                $conn,
                'UPDATE cliente SET completado = 1 WHERE id_cliente = ? AND usuario = ?',
                [$id_cliente, $usuario]
            );
            $conn->commit();
            $flag = true;
        }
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
