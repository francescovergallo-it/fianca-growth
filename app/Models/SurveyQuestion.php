<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyQuestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'area_id',
        'code',
        'question_text',
        'question_type',
        'options',
        'normative_ref',
        'help_text',
        'is_critical',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_critical' => 'boolean',
        ];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(SurveyArea::class, 'area_id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class, 'question_id');
    }
}
