<?php
// Router script for PHP's built-in server:
//   php -S localhost:8000 -t public public/router.php
// Forwards /api/* to the API entry point; serves static files otherwise.
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($uri, '/api/') || $uri === '/api') {
    require dirname(__DIR__) . '/api/index.php';
    return true;
}
// Never serve uploaded files directly
if (str_starts_with($uri, '/uploads/')) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}
return false; // let the built-in server serve static files
