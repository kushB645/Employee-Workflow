<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'qualification',
    'course',
    'institution',
    'board_or_university',
    'passing_year',
    'score_type',
    'score_value',
])]
class EmployeeEducationRecord extends Model
{
    protected $table = 'educational_records';

    protected function casts(): array
    {
        return [
            'passing_year' => 'integer',
            'score_value' => 'decimal:3',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
