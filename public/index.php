<?php

declare(strict_types=1);

// Single entry point of the API.
[$router, $cors] = require dirname(__DIR__) . '/bootstrap/app.php';

$request = App\Core\Request::fromGlobals();

// Set now, so they are also on the response an exception turns into.
foreach ($cors->headers($request) as $name => $value) {
    header("$name: $value");
}

if ($cors->isPreflight($request)) {
    http_response_code(204);
    exit;
}

$router->dispatch($request)->send();
