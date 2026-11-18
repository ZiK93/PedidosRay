<?php

function required_database_setting(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException('Missing required database setting: ' . $name);
    }

    return $value;
}

function connect_to_database(): PDO
{
    $driver = strtolower(getenv('DB_CONNECTION') ?: 'mysql');

    if ($driver === 'sqlsrv') {
        $server = required_database_setting('AZURE_SQL_SERVER');
        $database = required_database_setting('AZURE_SQL_DATABASE');
        $username = required_database_setting('AZURE_SQL_USERNAME');
        $password = required_database_setting('AZURE_SQL_PASSWORD');
        $dsn = 'sqlsrv:Server=tcp:' . $server . ',1433;Database=' . $database . ';Encrypt=yes;TrustServerCertificate=no';
    } elseif ($driver === 'mysql') {
        $server = required_database_setting('MYSQL_HOST');
        $database = required_database_setting('MYSQL_DATABASE');
        $username = required_database_setting('MYSQL_USERNAME');
        $password = required_database_setting('MYSQL_PASSWORD');
        $dsn = 'mysql:host=' . $server . ';dbname=' . $database . ';charset=utf8mb4';
    } else {
        throw new RuntimeException('Unsupported database driver: ' . $driver);
    }

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function db_query(PDO $connection, string $sql, array $parameters = []): PDOStatement
{
    $statement = $connection->prepare($sql);
    $statement->execute($parameters);

    return $statement;
}

function db_execute(PDO $connection, string $sql, array $parameters = []): bool
{
    db_query($connection, $sql, $parameters);

    return true;
}
