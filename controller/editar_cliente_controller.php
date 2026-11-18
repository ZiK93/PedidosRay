<?php
session_start();
$usuario = $_SESSION['user'];
$flag = 'false';
$id_cliente = $_POST['id_cliente'] ?? null;
$operacion = $_POST['operacion'] ?? '';

if ($operacion === 'editar' && $id_cliente !== null && isset($_POST['nombre_cliente'])) {
    require_once('../config.php');
    $conn = connect_to_database();

    if (db_execute(
        $conn,
        'UPDATE cliente SET nombre = ? WHERE id_cliente = ? AND usuario = ?',
        [$_POST['nombre_cliente'], $id_cliente, $usuario]
    )) {
        $flag = 'true';
    }
    echo $flag;
}

if ($operacion === 'eliminar' && $id_cliente !== null) {
    require_once('../config.php');
    $conn = connect_to_database();

    if (db_execute(
        $conn,
        'DELETE FROM cliente WHERE id_cliente = ? AND usuario = ?',
        [$id_cliente, $usuario]
    )) {
        $flag = 'true';
    }
    echo $flag;
}
?>