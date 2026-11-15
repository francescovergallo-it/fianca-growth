<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GrantReference extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'funding_entity',
        'description',
        'google_drive_folder_id',
        'awarded_practice_drive_file_id',
        'closed_practice_drive_file_id',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }
}
