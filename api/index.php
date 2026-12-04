<?php
declare(strict_types=1);

// Entry point. With `php -S localhost:8000 -t public` requests to /api/* are
// forwarded here by public/router.php. On Apache, public/api -> this folder.
require __DIR__ . '/routes/index.php';
