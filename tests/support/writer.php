<?php

/** Usage: php writer.php <directory> <start-file> create|update|unique|approve|throttle|holiday|leave-type|holiday-move|leave-request <writer-number> <times> */

declare(strict_types=1);

use App\Core\Auth\AuthenticatedUser;
use App\Core\Auth\TooManyAttemptsException;
use App\Core\Autoloader;
use App\Core\Storage\ConflictException;
use App\Core\Storage\JsonRepository;
use App\Modules\Auth\Services\LoginThrottle;
use App\Modules\Holiday\Services\HolidayService;
use App\Modules\LeaveRequest\Services\LeaveRequestService;
use App\Modules\LeaveType\Services\LeaveTypeService;
use App\Modules\Repositories;

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__, 2) . '/src/Core/Autoloader.php';
Autoloader::register('App\\', dirname(__DIR__, 2) . '/src');

[, $directory, $startFile, $mode, $writer, $times] = $argv;
$repository = new JsonRepository('items', $directory, unique: ['email']);

// Wait, so that all writers begin at the same moment.
while (!file_exists($startFile)) {
    usleep(1000);
    clearstatcache();
}

for ($i = 1; $i <= (int) $times; $i++) {
    if ($mode === 'create') {
        $repository->create(['writer' => (int) $writer, 'n' => $i]);
    } elseif ($mode === 'update') {
        // Each writer changes its own field of the same record.
        $repository->update(1, ["field$writer" => $i]);
    } elseif ($mode === 'throttle') {
        $repositories = new Repositories($directory);
        try {
            (new LoginThrottle($repositories->loginAttempts(), $repositories->integrityLock()))
                ->attempt('a@example.com', '192.0.2.1');
            echo 'won ';
        } catch (TooManyAttemptsException) {
            echo 'lost ';
        }
    } elseif (in_array($mode, ['holiday', 'leave-type', 'holiday-move', 'leave-request'], true)) {
        $repositories = new Repositories($directory);
        $holidays = new HolidayService($repositories->holidays(), $repositories->holidayGroups(), $repositories->integrityLock());
        $holiday = static fn (string $name, string $from, string $to): array =>
            ['holidayGroupId' => 1, 'name' => $name, 'fromDate' => $from, 'toDate' => $to];
        $leaveTypes = new LeaveTypeService($repositories->leaveTypes(), $repositories->integrityLock(), $repositories->leaveRequests());
        $leaveRequests = new LeaveRequestService(
            $repositories->leaveRequests(), $repositories->users(), $repositories->departments(),
            $repositories->leaveTypes(), $repositories->holidays(), $repositories->integrityLock(),
        );
        try {
            match ($mode) {
                // Ten-day blocks: the writers' ranges differ but all overlap. Names differ only in case.
                'holiday' => $holidays->create($holiday(
                    "Writer $writer",
                    sprintf('2027-%02d-%02d', $i, $writer),
                    sprintf('2027-%02d-%02d', $i, $writer + 6),
                )),
                'leave-type' => $leaveTypes->create([
                    'name' => ($writer % 2 === 0 ? 'TYPE ' : 'type ') . $i, 'isPaid' => true, 'requiresApproval' => true,
                ]),
                // Five weeks of one employee. The writers' periods differ but all overlap.
                'leave-request' => $leaveRequests->create(new AuthenticatedUser(1, 'EMPLOYEE', 0), [
                    'leaveTypeId' => 1,
                    'startDate' => sprintf('2027-%02d-%02d', $i, $writer),
                    'endDate' => sprintf('2027-%02d-%02d', $i, $writer + 9),
                    'reason' => 'Race',
                ]),
                // Each writer moves its own holiday to the dates the others want.
                'holiday-move' => $holidays->replace((int) $writer, $holiday('Moved', '2027-12-30', '2027-12-31')),
            };
            echo 'won ';
        } catch (ConflictException) {
            echo 'lost ';
        }
    } else {
        // Every writer attempts the same thing; only one may succeed.
        try {
            $mode === 'unique'
                ? $repository->create(['email' => "user$i@example.com"])
                : $repository->updateIfMatches($i, ['status' => 'NEW'], ['status' => 'DONE', 'by' => (int) $writer]);
            echo 'won ';
        } catch (ConflictException) {
            echo 'lost ';
        }
    }
}
