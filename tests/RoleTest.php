<?php

declare(strict_types=1);

test('roles: an ADMIN creates, reads, replaces and deletes a role', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');

    $created = $send('POST', '/api/v1/roles', ['name' => ' AUDITOR ', 'description' => 'Reads reports', 'id' => 99], $admin);
    assertSame([201, ['id' => 4, 'name' => 'AUDITOR', 'description' => 'Reads reports']], [$created->status, $created->body['data']]);
    assertSame([1, 2, 3, 4], array_column($send('GET', '/api/v1/roles', token: $admin)->body['data'], 'id'));

    $replaced = $send('PUT', '/api/v1/roles/4', ['name' => 'REVIEWER'], $admin);
    assertSame([200, ['id' => 4, 'name' => 'REVIEWER', 'description' => null]], [$replaced->status, $replaced->body['data']]);

    assertSame(204, $send('DELETE', '/api/v1/roles/4', token: $admin)->status);
    assertSame(404, $send('GET', '/api/v1/roles/4', token: $admin)->status);
    assertSame(404, $send('PUT', '/api/v1/roles/4', ['name' => 'X'], $admin)->status);
    assertSame(404, $send('DELETE', '/api/v1/roles/4', token: $admin)->status);
});

test('roles: a MANAGER only reads, an EMPLOYEE has no access, and a token is needed', function (): void {
    [$send] = secured();
    $manager = login($send, 'manager');
    $employee = login($send, 'employee');

    assertSame([200, 200], [$send('GET', '/api/v1/roles', token: $manager)->status, $send('GET', '/api/v1/roles/1', token: $manager)->status]);

    $writes = [['POST', '/api/v1/roles'], ['PUT', '/api/v1/roles/3'], ['DELETE', '/api/v1/roles/3']];
    foreach ($writes as [$method, $path]) {
        assertSame(403, $send($method, $path, ['name' => 'X'], $manager)->status);
    }
    foreach ([['GET', '/api/v1/roles'], ['GET', '/api/v1/roles/1'], ...$writes] as [$method, $path]) {
        assertSame(403, $send($method, $path, ['name' => 'X'], $employee)->status);
        assertSame(401, $send($method, $path, ['name' => 'X'])->status);
    }
});

test('roles: the name is required, short enough and unique ignoring letter case', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');

    foreach ([null, '', '   ', 5, str_repeat('a', 21)] as $name) {
        $response = $send('POST', '/api/v1/roles', ['name' => $name], $admin);
        assertSame([422, ['name']], [$response->status, array_keys($response->body['error']['fields'])]);
    }
    assertSame(422, $send('POST', '/api/v1/roles', ['name' => 'X', 'description' => str_repeat('a', 501)], $admin)->status);
    assertSame(409, $send('POST', '/api/v1/roles', ['name' => 'admin'], $admin)->status);
});

test('roles: a predefined role keeps its name and cannot be deleted', function (): void {
    [$send, $repositories] = secured();
    $admin = login($send, 'admin');

    foreach ([1 => 'ADMIN', 2 => 'MANAGER', 3 => 'EMPLOYEE'] as $id => $name) {
        assertSame(409, $send('PUT', "/api/v1/roles/$id", ['name' => 'OTHER'], $admin)->status);
        assertSame(409, $send('PUT', "/api/v1/roles/$id", ['name' => strtolower($name)], $admin)->status);
        assertSame(409, $send('DELETE', "/api/v1/roles/$id", token: $admin)->status);
        assertSame($name, $repositories->roles()->findById($id)['name']);
    }

    $edited = $send('PUT', '/api/v1/roles/3', ['name' => 'EMPLOYEE', 'description' => 'Staff'], $admin);
    assertSame([200, 'Staff'], [$edited->status, $edited->body['data']['description']]);
});

test('roles: an added role in use cannot be deleted, and grants what an EMPLOYEE has', function (): void {
    [$send] = secured();
    $admin = login($send, 'admin');
    $send('POST', '/api/v1/roles', ['name' => 'AUDITOR'], $admin);
    assertSame(201, $send('POST', '/api/v1/users', userBody(['roleId' => 4, 'email' => 'auditor@example.com', 'password' => TEST_PASSWORD]), $admin)->status);
    $auditor = login($send, 'auditor');

    assertSame(409, $send('DELETE', '/api/v1/roles/4', token: $admin)->status);
    assertSame(200, $send('GET', '/api/v1/departments', token: $auditor)->status);
    assertSame(403, $send('GET', '/api/v1/users', token: $auditor)->status);
    assertSame(403, $send('GET', '/api/v1/users/1', token: $auditor)->status);
    assertSame(403, $send('GET', '/api/v1/roles', token: $auditor)->status);
    assertSame(403, $send('POST', '/api/v1/departments', ['name' => 'Sales'], $auditor)->status);
});
