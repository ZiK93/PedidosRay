<?php
session_start();

$usuario = $_POST['usuario'] ?? null;
$contrasenia = $_POST['contrasenia'] ?? null;
$user = 'false';

if (isset($usuario) && isset($contrasenia)) {
    require_once('../config.php');
    $conn = connect_to_database();
    $result = db_query(
        $conn,
        'SELECT usuario, pago FROM usuarios WHERE usuario = ? AND contrasenia = ?',
        [$usuario, $contrasenia]
    );
    $obj = $result->fetchObject();

    if ($obj !== false) {
        $user = 'true';
        $_SESSION['user'] = $obj->usuario;
        $_SESSION['pago'] = $obj->pago;
    }
}

echo $user;
?>
