<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Client extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'company_name',
        'vat_number',
        'fiscal_code',
        'rea_number',
        'sector',
        'ateco_code',
        'ateco_description',
        'company_size',
        'legal_form',
        'share_capital',
        'address',
        'registered_office_address',
        'registered_office_city',
        'registered_office_province',
        'city',
        'province',
        'is_multi_site',
        'sites_count',
        'contact_name',
        'contact_email',
        'notification_email',
        'pec',
        'sdi_code',
        'contact_phone',
        'notes',
        'google_drive_folder_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_multi_site' => 'boolean',
            'share_capital' => 'decimal:2',
        ];
    }

    public function sites(): HasMany
    {
        return $this->hasMany(ClientSite::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function operators(): HasMany
    {
        return $this->hasMany(ClientOperator::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
