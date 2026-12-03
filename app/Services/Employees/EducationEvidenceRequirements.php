<?php

namespace App\Services\Employees;

use App\Models\EmployeeEducationRecord;

class EducationEvidenceRequirements
{
    /** @return list<string> */
    public static function fields(EmployeeEducationRecord $record): array
    {
        if ($record->qualification_status !== 'completed') {
            return [];
        }
        $level = strtolower(trim($record->qualification));
        if (in_array($level, ['professional certification', 'professional_certification'], true)
            || str_starts_with($level, 'professional certification:')) {
            return ['certificate_document_id'];
        }

        return ['marksheet_document_id', 'certificate_document_id'];
    }
}
