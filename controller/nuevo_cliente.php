<?php
session_start();
$usuario = $_SESSION['user'];
$nombre_cliente = $_POST['nombre_cliente'] ?? '';

require_once('../config.php');
$conn = connect_to_database();

if (db_execute(
    $conn,
    'INSERT INTO cliente (nombre, usuario) VALUES (?, ?)',
    [$nombre_cliente, $usuario]
)) {
    echo 'true';
} else {
    echo 'false';
}
?>