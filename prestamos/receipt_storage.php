<?php
declare(strict_types=1);

function prestamos_receipt_storage_mode(): string
{
    $configuredMode = getenv('PRESTAMOS_RECEIPT_STORAGE');
    $mode = $configuredMode === false || $configuredMode === ''
        ? (getenv('PRESTAMOS_ENV') === 'azure' ? 'azure_blob' : 'local')
        : strtolower($configuredMode);

    if (!in_array($mode, ['local', 'azure_blob'], true)) {
        throw new RuntimeException('PRESTAMOS_RECEIPT_STORAGE must be local or azure_blob.');
    }
    if (getenv('PRESTAMOS_ENV') === 'azure' && $mode !== 'azure_blob') {
        throw new RuntimeException('Azure deployments must store receipts in Azure Blob Storage.');
    }

    return $mode;
}

function prestamos_blob_request(
    string $method,
    string $filename,
    ?string $body = null,
    ?string $contentType = null
): string {
    if (!in_array($method, ['GET', 'PUT', 'DELETE'], true)) {
        throw new InvalidArgumentException('Unsupported Blob Storage operation.');
    }
    if (!preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpg|png)\z/', $filename)) {
        throw new RuntimeException('The receipt storage key is invalid.');
    }

    $containerUrl = getenv('PRESTAMOS_BLOB_CONTAINER_URL');
    $sasToken = getenv('PRESTAMOS_BLOB_SAS_TOKEN');
    $urlParts = is_string($containerUrl) ? parse_url($containerUrl) : false;
    if (
        !is_array($urlParts)
        || strtolower((string) ($urlParts['scheme'] ?? '')) !== 'https'
        || !str_ends_with(strtolower((string) ($urlParts['host'] ?? '')), '.blob.core.windows.net')
        || empty($urlParts['path'])
        || count(array_filter(explode('/', trim((string) $urlParts['path'], '/')))) !== 1
        || isset($urlParts['query'])
        || isset($urlParts['fragment'])
        || !is_string($sasToken)
        || $sasToken === ''
    ) {
        throw new RuntimeException('Azure Blob Storage settings are incomplete or invalid.');
    }

    parse_str(ltrim($sasToken, '?'), $sasParameters);
    $permissions = (string) ($sasParameters['sp'] ?? '');
    foreach (['r', 'c', 'w', 'd'] as $requiredPermission) {
        if (!str_contains($permissions, $requiredPermission)) {
            throw new RuntimeException('The Blob Storage SAS token must allow read, create, write, and delete.');
        }
    }
    if (
        str_contains($permissions, 'l')
        || ($sasParameters['sr'] ?? '') !== 'c'
    ) {
        throw new RuntimeException('The Blob Storage SAS token must be container-scoped and must not allow listing.');
    }
    if (
        empty($sasParameters['sig'])
        || empty($sasParameters['sv'])
        || empty($sasParameters['se'])
    ) {
        throw new RuntimeException('The Blob Storage SAS token is missing required fields.');
    }

    $url = rtrim($containerUrl, '/') . '/' . rawurlencode($filename)
        . '?' . ltrim($sasToken, '?');
    $headers = ['x-ms-version: 2023-11-03'];
    if ($method === 'PUT') {
        if ($body === null || $contentType === null) {
            throw new InvalidArgumentException('Blob uploads require content and a content type.');
        }
        $headers[] = 'x-ms-blob-type: BlockBlob';
        $headers[] = 'x-ms-blob-content-type: ' . $contentType;
    }

    $httpOptions = [
        'method' => $method,
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 30,
        'follow_location' => 0,
    ];
    if ($body !== null) {
        $httpOptions['content'] = $body;
    }
    $context = stream_context_create([
        'http' => $httpOptions,
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\AHTTP\/\S+\s+([0-9]{3})/', $header, $matches)) {
            $status = (int) $matches[1];
        }
    }

    if ($method === 'DELETE' && $status === 404) {
        return '';
    }

    $expectedStatuses = [
        'GET' => [200],
        'PUT' => [201],
        'DELETE' => [202, 204],
    ];
    if (!in_array($status, $expectedStatuses[$method], true)) {
        throw new RuntimeException('Azure Blob Storage request failed with HTTP ' . $status . '.');
    }

    return is_string($response) ? $response : '';
}

function prestamos_receipt_directory(): string
{
    $configuredDirectory = getenv('PRESTAMOS_RECEIPTS_DIR');
    if ($configuredDirectory !== false && trim($configuredDirectory) !== '') {
        $directory = trim($configuredDirectory);
    } else {
        $localAppData = getenv('LOCALAPPDATA');
        $baseDirectory = $localAppData !== false && $localAppData !== ''
            ? $localAppData
            : sys_get_temp_dir();
        $directory = $baseDirectory . DIRECTORY_SEPARATOR . 'PedidosRay'
            . DIRECTORY_SEPARATOR . 'Prestamos' . DIRECTORY_SEPARATOR . 'Comprobantes';
    }

    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The private receipt directory could not be created.');
    }

    return $directory;
}

function prestamos_local_receipt_path(string $filename): string
{
    if (!preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpg|png)\z/', $filename)) {
        throw new RuntimeException('The receipt storage key is invalid.');
    }

    return prestamos_receipt_directory() . DIRECTORY_SEPARATOR . $filename;
}

function prestamos_store_receipt(mixed $upload): ?array
{
    if (!is_array($upload)) {
        return null;
    }

    $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('El comprobante debe tener un tamaño máximo de 2 MB.');
    }
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('El comprobante no se pudo cargar correctamente.');
    }

    $temporaryPath = $upload['tmp_name'] ?? null;
    $size = $upload['size'] ?? null;
    if (
        !is_string($temporaryPath)
        || !is_uploaded_file($temporaryPath)
        || !is_int($size)
        || $size < 1
        || $size > 2 * 1024 * 1024
    ) {
        throw new InvalidArgumentException('El comprobante debe tener un tamaño máximo de 2 MB.');
    }

    $file = fopen($temporaryPath, 'rb');
    if ($file === false) {
        throw new RuntimeException('The uploaded receipt could not be read.');
    }
    $signature = fread($file, 8);
    fclose($file);
    if ($signature === false) {
        throw new RuntimeException('The uploaded receipt could not be inspected.');
    }

    $mimeType = null;
    if (str_starts_with($signature, '%PDF-')) {
        $mimeType = 'application/pdf';
    } elseif (substr($signature, 0, 3) === "\xFF\xD8\xFF") {
        $mimeType = 'image/jpeg';
    } elseif ($signature === "\x89PNG\r\n\x1A\n") {
        $mimeType = 'image/png';
    }
    $extensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if ($mimeType === null || !isset($extensions[$mimeType])) {
        throw new InvalidArgumentException('Solo se permiten comprobantes PDF, JPG o PNG.');
    }

    $extension = $extensions[$mimeType];
    $filename = bin2hex(random_bytes(16)) . '.' . $extension;
    $storageMode = prestamos_receipt_storage_mode();
    $path = null;
    if ($storageMode === 'azure_blob') {
        $contents = file_get_contents($temporaryPath);
        if (!is_string($contents) || strlen($contents) !== $size) {
            throw new RuntimeException('The uploaded receipt could not be read completely.');
        }
        prestamos_blob_request('PUT', $filename, $contents, $mimeType);
    } else {
        $path = prestamos_local_receipt_path($filename);
        if (!move_uploaded_file($temporaryPath, $path)) {
            throw new RuntimeException('The uploaded receipt could not be moved to private storage.');
        }
    }

    return [
        'filename' => $filename,
        'display_name' => 'Comprobante.' . $extension,
        'mime_type' => $mimeType,
        'size' => $size,
        'path' => $path,
        'storage' => $storageMode,
    ];
}

function prestamos_load_receipt(string $filename, int $expectedSize): string
{
    if ($expectedSize < 1 || $expectedSize > 2 * 1024 * 1024) {
        throw new RuntimeException('The stored receipt size is invalid.');
    }

    if (prestamos_receipt_storage_mode() === 'azure_blob') {
        $contents = prestamos_blob_request('GET', $filename);
    } else {
        $path = prestamos_local_receipt_path($filename);
        if (!is_file($path)) {
            throw new RuntimeException('The receipt file is missing from private storage.');
        }
        $contents = file_get_contents($path);
    }

    if (!is_string($contents) || strlen($contents) !== $expectedSize) {
        throw new RuntimeException('The receipt file is missing or has an invalid size.');
    }

    return $contents;
}

function prestamos_remove_stored_receipt(?array $receipt): void
{
    if ($receipt === null) {
        return;
    }

    if (($receipt['storage'] ?? null) === 'azure_blob') {
        try {
            prestamos_blob_request('DELETE', (string) $receipt['filename']);
        } catch (RuntimeException $error) {
            error_log('Loans module could not remove an uncommitted Blob receipt: ' . $error->getMessage());
        }

        return;
    }

    $path = $receipt['path'] ?? null;
    if (is_string($path) && is_file($path) && !unlink($path)) {
        error_log('Loans module could not remove an uncommitted receipt file.');
    }
}
