<?php
session_start();
$usuario = $_SESSION['user'];
$flag = 'false';
$columna = $_POST['columna'] ?? null;

if ($columna !== null) {
    require_once('../config.php');
    $conn = connect_to_database();
    $maxPos = (int) db_query(
        $conn,
        'SELECT COALESCE(MAX(pos), 0) FROM producto WHERE columna = ? AND usuario = ?',
        [$columna, $usuario]
    )->fetchColumn() + 1;

    if (db_execute(
        $conn,
        'INSERT INTO producto (nombre, slug, columna, usuario, pos) VALUES (?, ?, ?, ?, ?)',
        ['xxxxx', 'xxxxx', $columna, $usuario, $maxPos]
    )) {
        $flag = 'true';
    }
}

echo $flag;
?>