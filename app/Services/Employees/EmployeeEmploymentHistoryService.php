<?php

namespace App\Services\Employees;

use App\Models\Employee;
use App\Models\EmployeeEmploymentHistory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class EmployeeEmploymentHistoryService
{
    private const WRITABLE_FIELDS = [
        'company_name',
        'company_address',
        'joined_on',
        'left_on',
        'designation',
        'department',
        'reporting_manager_name',
        'reporting_manager_email',
        'reporting_manager_phone',
    ];

    public function create(Employee $employee, array $attributes): EmployeeEmploymentHistory
    {
        return DB::transaction(function () use ($employee, $attributes): EmployeeEmploymentHistory {
            $lockedEmployee = $this->lockActiveEmployee($employee);
            $record = $lockedEmployee->employmentHistory()->make(Arr::only($attributes, self::WRITABLE_FIELDS));
            $record->currency = 'INR';
            $this->validateDateRange($record);
            $record->save();

            return $record;
        }, 3);
    }

    public function update(
        Employee $employee,
        EmployeeEmploymentHistory $record,
        array $attributes,
    ): EmployeeEmploymentHistory {
        return DB::transaction(function () use ($employee, $record, $attributes): EmployeeEmploymentHistory {
            $lockedEmployee = $this->lockActiveEmployee($employee);
            $lockedRecord = $lockedEmployee->employmentHistory()
                ->whereKey($record->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedRecord->fill(Arr::only($attributes, self::WRITABLE_FIELDS));
            $this->validateDateRange($lockedRecord);
            $lockedRecord->save();

            return $lockedRecord;
        }, 3);
    }

    private function lockActiveEmployee(Employee $employee): Employee
    {
        $lockedEmployee = Employee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();

        if ($lockedEmployee->status !== 'active' || $lockedEmployee->archived_at !== null) {
            throw new ConflictHttpException('Employment history can no longer be changed for this employee.');
        }

        return $lockedEmployee;
    }

    private function validateDateRange(EmployeeEmploymentHistory $record): void
    {
        if ($record->left_on !== null && $record->left_on->lessThan($record->joined_on)) {
            throw ValidationException::withMessages([
                'left_on' => 'The last working date must be on or after the joining date.',
            ]);
        }
    }
}
