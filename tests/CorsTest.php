<?php

/** The decisions of Cors. HttpTest.php checks that they arrive over real HTTP. */

declare(strict_types=1);

use App\Core\Cors;
use App\Core\Request;
use App\Core\Router;

const FRONTEND = 'http://localhost:5173';

function corsRequest(string $method, ?string $origin, ?string $asksFor = null): Request
{
    $headers = ($origin === null ? [] : ['Origin' => $origin])
        + ($asksFor === null ? [] : ['Access-Control-Request-Method' => $asksFor]);

    return new Request($method, '/api/v1/users', headers: $headers);
}

test('CORS: an allowed origin is echoed back and may read Retry-After', function (): void {
    $cors = new Cors(FRONTEND . ', https://hr.example.com');

    foreach ([FRONTEND, 'https://hr.example.com'] as $origin) {
        assertSame(
            ['Vary' => 'Origin', 'Access-Control-Allow-Origin' => $origin, 'Access-Control-Expose-Headers' => 'Retry-After'],
            $cors->headers(corsRequest('GET', $origin)),
        );
    }
});

test('CORS: any other origin gets no permission', function (): void {
    $cors = new Cors(FRONTEND);
    $others = [
        'http://localhost:3000', 'https://localhost:5173', 'http://localhost', 'http://127.0.0.1:5173',
        'http://localhost:5173.evil.example', 'http://evil.example', 'HTTP://LOCALHOST:5173', 'null', '*', '',
    ];

    foreach ($others as $origin) {
        foreach ([corsRequest('GET', $origin), corsRequest('OPTIONS', $origin, 'DELETE')] as $request) {
            assertSame([$origin, ['Vary' => 'Origin'], false], [$origin, $cors->headers($request), $cors->isPreflight($request)]);
        }
    }
    assertSame(['Vary' => 'Origin'], $cors->headers(corsRequest('GET', null)));
});

test('CORS: a preflight from an allowed origin states the methods and headers', function (): void {
    $cors = new Cors(FRONTEND);
    $request = corsRequest('OPTIONS', FRONTEND, 'PUT');

    assertSame(true, $cors->isPreflight($request));
    assertSame([
        'Vary' => 'Origin',
        'Access-Control-Allow-Origin' => FRONTEND,
        'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE',
        'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
        'Access-Control-Max-Age' => '600',
    ], $cors->headers($request));
});

test('CORS: only an OPTIONS request that asks for a method is a preflight', function (): void {
    $cors = new Cors(FRONTEND);

    assertSame(false, $cors->isPreflight(corsRequest('OPTIONS', FRONTEND)));
    assertSame(false, $cors->isPreflight(corsRequest('GET', FRONTEND, 'GET')));
});

test('CORS: it is off until an origin is configured', function (): void {
    foreach (['', '  ', ' , '] as $setting) {
        $cors = new Cors($setting);
        assertSame([], $cors->headers(corsRequest('GET', FRONTEND)));
        assertSame(false, $cors->isPreflight(corsRequest('OPTIONS', FRONTEND, 'GET')));
    }
});

test('CORS: a wildcard or a malformed origin is refused at start', function (): void {
    foreach (['*', 'null', 'localhost:5173', FRONTEND . '/', FRONTEND . '/app', 'https://*.example.com', FRONTEND . ',*'] as $setting) {
        assertThrows(InvalidArgumentException::class, fn () => new Cors($setting));
    }
});

test('CORS: the allowed methods are the ones the routes use', function (): void {
    $router = new Router();
    (require dirname(__DIR__) . '/routes/api.php')($router, repositories());
    $used = array_unique(array_map(static fn (string $route): string => strtok($route, ' '), $router->routes()));
    $allowed = explode(', ', Cors::METHODS);
    sort($used);
    sort($allowed);

    assertSame($used, $allowed);
});
