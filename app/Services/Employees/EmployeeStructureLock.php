<?php

namespace App\Services\Employees;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

class EmployeeStructureLock
{
    private const NAME = 'eev_workforce_employee_structure_v1';

    public function run(Closure $operation): mixed
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Employee structure mutations must own their transaction.');
        }

        $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [self::NAME]);

        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('Employee structure is busy; retry the operation.');
        }

        try {
            return $connection->transaction($operation, 5);
        } finally {
            try {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::NAME]);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
