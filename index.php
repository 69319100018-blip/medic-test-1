<?php
declare(strict_types=1);

// Static assets remain the existing HTML/CSS/JS application.
// Route PHP requests to the API front controller; never expose source files.
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// PHP built-in server compatibility for local development.
if (PHP_SAPI === 'cli-server' && $path !== '/') {
    $candidate = realpath(__DIR__ . $path);
    $root = realpath(__DIR__);
    if ($candidate && $root && str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)
        && is_file($candidate) && strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) !== 'php') {
        return false;
    }
}

if ($path === '/health' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/api/index.php';
    exit;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['error' => 'not found'], JSON_UNESCAPED_UNICODE);
