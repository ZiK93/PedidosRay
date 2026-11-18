<?php
session_start();
$usuario = $_SESSION['user'];
$flag = 'false';
$nombre_producto = $_POST['nombre_producto'] ?? null;
$columna = $_POST['columna'] ?? null;

if ($nombre_producto !== null && $columna !== null) {
    require_once('../config.php');
    $conn = connect_to_database();

    $slug = str_replace([' ', '.', ','], '_', $nombre_producto);
    $slug = strtolower($slug) . '_' . $usuario;
    $slugExiste = (int) db_query(
        $conn,
        'SELECT COUNT(*) FROM producto WHERE slug = ? AND usuario = ?',
        [$slug, $usuario]
    )->fetchColumn();

    if ($slugExiste === 0) {
        $maxPos = (int) db_query(
            $conn,
            'SELECT COALESCE(MAX(pos), 0) FROM producto WHERE columna = ? AND usuario = ?',
            [$columna, $usuario]
        )->fetchColumn() + 1;

        if (db_execute(
            $conn,
            'INSERT INTO producto (nombre, slug, columna, usuario, pos) VALUES (?, ?, ?, ?, ?)',
            [$nombre_producto, $slug, $columna, $usuario, $maxPos]
        )) {
            $flag = 'true';
        }
    }
}

echo $flag;
?>