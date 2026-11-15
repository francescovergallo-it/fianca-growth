<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientOperator extends Model
{
    use HasFactory;

    protected $fillable = [
        'client_id',
        'source_org_chart_id',
        'full_name',
        'role',
        'department',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sourceOrgChart(): BelongsTo
    {
        return $this->belongsTo(ProjectOrgChart::class, 'source_org_chart_id');
    }
}

