<?php
declare(strict_types=1);

function prestamos_database(): PDO
{
    $environment = getenv('PRESTAMOS_ENV');
    if ($environment === 'azure') {
        if (strtolower(getenv('DB_CONNECTION') ?: '') !== 'sqlsrv') {
            throw new RuntimeException('The loans module requires the Azure SQL connection.');
        }

        require_once dirname(__DIR__) . '/config.php';
        $database = connect_to_database();
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlsrv') {
            throw new RuntimeException('The loans module requires PDO_SQLSRV.');
        }
        $database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        return $database;
    }

    if ($environment !== 'local') {
        throw new RuntimeException('PRESTAMOS_ENV must be configured as local or azure.');
    }

    $server = strtolower(trim((string) getenv('PRESTAMOS_DB_SERVER')));
    $localServers = [
        'localhost',
        'localhost\\sqlexpress',
        '127.0.0.1',
        '127.0.0.1\\sqlexpress',
        '.',
        '.\\sqlexpress',
        '(localdb)\\mssqllocaldb',
    ];
    if (!in_array($server, $localServers, true)) {
        throw new RuntimeException('PRESTAMOS_DB_SERVER must point to a local SQL Server instance.');
    }

    $database = trim((string) getenv('PRESTAMOS_DB_DATABASE'));
    if ($database === '') {
        throw new RuntimeException('Missing required database setting: PRESTAMOS_DB_DATABASE');
    }
    if (!in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('The PDO_SQLSRV extension is required for the loans module.');
    }

    $dsn = 'sqlsrv:Server=' . $server . ';Database=' . $database
        . ';Encrypt=no;TrustServerCertificate=yes';
    $trustedConnection = getenv('PRESTAMOS_DB_TRUSTED_CONNECTION') === '1';
    if ($trustedConnection) {
        $username = null;
        $password = null;
    } else {
        $dsn .= ';Authentication=SqlPassword';
        $username = getenv('PRESTAMOS_DB_USERNAME');
        $password = getenv('PRESTAMOS_DB_PASSWORD');
        if ($username === false || $username === '' || $password === false || $password === '') {
            throw new RuntimeException('Database credentials are not configured.');
        }
    }

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
