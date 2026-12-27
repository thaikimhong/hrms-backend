<?php

/** The rules every repository keeps: unique values and conditional updates. */

declare(strict_types=1);

use App\Core\Storage\ConflictException;
use App\Core\Storage\DuplicateValueException;
use App\Core\Storage\RepositoryInterface;

// Helpers are in support/helpers.php.

/** Departments have two unique fields: name, and managerId, which may be null. */
function emptyDepartments(): RepositoryInterface
{
    return freshRepositories()->departments();
}

test('a duplicate value cannot be created, ignoring letter case', function (): void {
    $departments = emptyDepartments();
    $departments->create(['name' => 'Sales', 'managerId' => null]);

    $e = assertThrows(DuplicateValueException::class, fn () => $departments->create(['name' => 'SALES', 'managerId' => null]));
    assertSame(['name'], $e->fields);
    assertSame(1, count($departments->findAll()));
});

test('null values do not count as duplicates', function (): void {
    $departments = emptyDepartments();
    $departments->create(['name' => 'A', 'managerId' => null]);
    $departments->create(['name' => 'B', 'managerId' => null]);

    assertSame(2, count($departments->findAll()));
});

test('an update cannot take another record\'s value, but may keep its own', function (): void {
    $departments = emptyDepartments();
    $departments->create(['name' => 'Sales', 'managerId' => null]);
    $departments->create(['name' => 'Legal', 'managerId' => null]);
    $before = $departments->findAll();

    assertThrows(DuplicateValueException::class, fn () => $departments->update(2, ['name' => 'sales']));
    assertThrows(DuplicateValueException::class, fn () => $departments->updateIfMatches(2, ['name' => 'Legal'], ['name' => 'Sales']));
    assertSame($before, $departments->findAll());
    assertSame('SALES', $departments->update(1, ['name' => 'SALES'])['name']);
});

test('fields can be unique in combination', function (): void {
    $repositories = freshRepositories();
    $repositories->departments()->create(['name' => 'IT', 'managerId' => null]);
    $repositories->departments()->create(['name' => 'HR', 'managerId' => null]);
    $positions = $repositories->positions();
    $positions->create(['name' => 'Clerk', 'description' => null, 'departmentId' => 1]);
    $positions->create(['name' => 'Clerk', 'description' => null, 'departmentId' => 2]);

    $e = assertThrows(DuplicateValueException::class, fn () => $positions->create(['name' => 'clerk', 'description' => null, 'departmentId' => 1]));
    assertSame(['departmentId', 'name'], $e->fields);
});

test('a conditional update changes nothing when a value differs', function (): void {
    $departments = emptyDepartments();
    $departments->create(['name' => 'Sales', 'managerId' => null]);

    foreach ([['name' => 'Legal'], ['name' => 'sales'], ['managerId' => 1], ['name' => 'Sales', 'managerId' => 1]] as $expected) {
        assertThrows(ConflictException::class, fn () => $departments->updateIfMatches(1, $expected, ['name' => 'X']));
    }

    assertSame('Sales', $departments->findById(1)['name']);
    assertThrows(InvalidArgumentException::class, fn () => $departments->updateIfMatches(1, [], ['name' => 'X']));
});

test('concurrent creates of the same value: exactly one wins', function (): void {
    $folder = freshDatabase();
    $printed = writeConcurrently($folder, 'unique', 8, 10);

    assertSame([10, 70], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
    assertSame(10, count(repositories()->departments()->findAll()));
});

test('concurrent conditional updates: exactly one wins', function (): void {
    $folder = freshDatabase();
    for ($i = 1; $i <= 10; $i++) {
        repositories()->departments()->create(['name' => "New $i", 'managerId' => null]);
    }

    $printed = writeConcurrently($folder, 'approve', 8, 10);

    assertSame([10, 70], [substr_count($printed, 'won'), substr_count($printed, 'lost')]);
});
