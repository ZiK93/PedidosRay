<?php
session_start();
$usuario = $_SESSION['user'];
$flag = 'false';
$id_producto = $_POST['id_producto'] ?? null;
$newpos = $_POST['newpos'] ?? null;
$columna = $_POST['columna'] ?? null;
$operacion = $_POST['operacion'] ?? '';

if ($operacion === 'editpos' && $id_producto !== null && $newpos !== null && $columna !== null) {
    require_once('../config.php');
    $conn = connect_to_database();
    $newpos = (int) $newpos;
    $producto = db_query(
        $conn,
        'SELECT id_producto, pos FROM producto WHERE id_producto = ? AND usuario = ?',
        [$id_producto, $usuario]
    )->fetchObject();
    $maxpos = (int) db_query(
        $conn,
        'SELECT COALESCE(MAX(pos), 0) FROM producto WHERE columna = ? AND usuario = ?',
        [$columna, $usuario]
    )->fetchColumn();

    if ($producto !== false && $newpos <= $maxpos) {
        $oldpos = (int) $producto->pos;

        if ($oldpos !== $newpos) {
            if ($oldpos > $newpos) {
                $products = db_query(
                    $conn,
                    'SELECT id_producto, pos FROM producto WHERE pos >= ? AND pos < ? AND columna = ? AND usuario = ? ORDER BY pos ASC',
                    [$newpos, $oldpos, $columna, $usuario]
                );
                while ($product = $products->fetchObject()) {
                    db_execute(
                        $conn,
                        'UPDATE producto SET pos = ? WHERE id_producto = ? AND usuario = ?',
                        [(int) $product->pos + 1, $product->id_producto, $usuario]
                    );
                }

                db_execute(
                    $conn,
                    'UPDATE producto SET pos = ? WHERE id_producto = ? AND usuario = ?',
                    [$newpos, $id_producto, $usuario]
                );
                $flag = 'true';
            } elseif ($oldpos < $newpos) {
                $products = db_query(
                    $conn,
                    'SELECT id_producto, pos FROM producto WHERE pos > ? AND pos < ? AND columna = ? AND usuario = ? ORDER BY pos ASC',
                    [$oldpos, $newpos, $columna, $usuario]
                );
                while ($product = $products->fetchObject()) {
                    db_execute(
                        $conn,
                        'UPDATE producto SET pos = ? WHERE id_producto = ? AND usuario = ?',
                        [(int) $product->pos - 1, $product->id_producto, $usuario]
                    );
                }

                db_execute(
                    $conn,
                    'UPDATE producto SET pos = ? WHERE id_producto = ? AND usuario = ?',
                    [$newpos - 1, $id_producto, $usuario]
                );
                $flag = 'true';
            }
        }
    }

    echo $flag;
}

if ($operacion === 'eliminar' && $id_producto !== null && $newpos !== null && $columna !== null) {
    require_once('../config.php');
    $conn = connect_to_database();
    $newpos = (int) $newpos;

    if (db_execute(
        $conn,
        'DELETE FROM producto WHERE id_producto = ? AND usuario = ?',
        [$id_producto, $usuario]
    )) {
        $products = db_query(
            $conn,
            'SELECT id_producto, pos FROM producto WHERE pos > ? AND columna = ? AND usuario = ? ORDER BY pos ASC',
            [$newpos, $columna, $usuario]
        );
        while ($product = $products->fetchObject()) {
            db_execute(
                $conn,
                'UPDATE producto SET pos = ? WHERE id_producto = ? AND usuario = ?',
                [(int) $product->pos - 1, $product->id_producto, $usuario]
            );
        }
        $flag = 'true';
    }

    echo $flag;
}
?>
