<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_id
 * @property string $company_name
 * @property string|null $vat_number
 * @property string|null $fiscal_code
 * @property string|null $rea_number
 * @property string|null $sector
 * @property string|null $ateco_code
 * @property string|null $ateco_description
 * @property string $company_size
 * @property string|null $legal_form
 * @property string|null $share_capital
 * @property string|null $address
 * @property string|null $registered_office_address
 * @property string|null $registered_office_city
 * @property string|null $registered_office_province
 * @property string|null $city
 * @property string|null $province
 * @property bool $is_multi_site
 * @property int $sites_count
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $notification_email
 * @property string|null $pec
 * @property string|null $sdi_code
 * @property string|null $contact_phone
 * @property string|null $notes
 * @property string|null $google_drive_folder_id
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $deleted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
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

    /**
     * Limita la query ai clienti visibili all'utente.
     * Stessa logica di Project::visibleTo, applicata alla chiave primaria.
     */
    #[Scope]
    protected function visibleTo(Builder $query, ?User $user): void
    {
        if ($user === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $clientIds = $user->visibleClientIds();

        // null = nessun limite (admin)
        if ($clientIds === null) {
            return;
        }

        $query->whereIn($query->getModel()->getTable().'.id', $clientIds);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(ClientSite::class);
    }

    /**
     * Utenti dello studio a cui questo cliente è assegnato.
     */
    public function assignedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'client_user_assignments')
            ->withTimestamps();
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
