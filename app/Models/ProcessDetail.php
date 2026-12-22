<?php

namespace App\Models;

use App\Blameable;
use App\HasActivityLogs;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ProcessDetail extends Model
{
    use HasFactory, Blameable, HasActivityLogs, HasUuids;

    protected $table = 'process_function_details';

    protected $fillable = [
        'uuid',
        'header_id',
        'order',
        'previous_problem',
        'requirements',
        'potential_failure_mode',
        'potential_effect_of_failure',
        'potential_cause_of_failure',
        'classification',
        'occurrence',
        'detection',
        'rpn',
        'recommended_action',
        'severity',
        'controls_prevention',
        'controls_detection',
        'responsibility',
        'target_completion_date',
        'action_taken_completion_date',
        'result_severity',
        'result_occurrence',
        'result_detection',
        'result_rpn',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'order' => 'integer',
        'occurrence' => 'integer',
        'detection' => 'integer',
        'rpn' => 'integer',
        'severity' => 'integer',
        'result_severity' => 'integer',
        'result_occurrence' => 'integer',
        'result_detection' => 'integer',
        'result_rpn' => 'integer',
        'target_completion_date' => 'date',
        'action_taken_completion_date' => 'date',
    ];

    public function header(): BelongsTo
    {
        return $this->belongsTo(ProcessHeader::class, 'header_id', 'id');
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }
}
