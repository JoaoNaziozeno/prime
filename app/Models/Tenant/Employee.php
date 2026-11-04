<?php

namespace App\Models\Tenant;

use App\Models\Master\User;
use App\Traits\HasAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Employee extends Model
{
    use HasFactory, HasAudit;

    protected $connection = 'tenant';

    protected $table = 'employees';

    public const FUNCTION_MECHANIC = 'mechanic';
    public const FUNCTION_ELECTRICIAN = 'electrician';
    public const FUNCTION_BODYWORKER = 'bodyworker';
    public const FUNCTION_ATTENDANT = 'attendant';
    public const FUNCTION_OTHER = 'other';

    public const FUNCTIONS = [
        self::FUNCTION_MECHANIC => 'Mecânico',
        self::FUNCTION_ELECTRICIAN => 'Eletricista',
        self::FUNCTION_BODYWORKER => 'Funileiro',
        self::FUNCTION_ATTENDANT => 'Atendente',
        self::FUNCTION_OTHER => 'Outro',
    ];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    public const ACTIVE_ORDER_STATUSES = [
        'approved',
        'quote_approved',
        'in_progress',
        'waiting_parts',
        'on_hold',
    ];

    protected $fillable = [
        'name',
        'nickname',
        'whatsapp',
        'cpf',
        'function',
        'status',
        'hired_at',
        'color',
        'user_id',
        'invite_token_hash',
        'invite_token_expires_at',
        'invite_sent_at',
        'legacy_driver_id',
    ];

    protected $hidden = [
        'invite_token_hash',
    ];

    protected $casts = [
        'hired_at' => 'date:Y-m-d',
        'invite_token_expires_at' => 'datetime',
        'invite_sent_at' => 'datetime',
        'user_id' => 'integer',
        'legacy_driver_id' => 'integer',
    ];

    protected $appends = [
        'display_name',
        'function_label',
        'admitido_em',
    ];

    public static function normalizeCpf(?string $cpf): ?string
    {
        if ($cpf === null) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $cpf);

        return $digits !== '' ? $digits : null;
    }

    public static function normalizeFunction(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($value), 'UTF-8');

        return match ($normalized) {
            'mechanic', 'mecanico', 'mecânico' => self::FUNCTION_MECHANIC,
            'electrician', 'eletricista' => self::FUNCTION_ELECTRICIAN,
            'bodyworker', 'funileiro', 'lanterneiro' => self::FUNCTION_BODYWORKER,
            'attendant', 'atendente', 'balcao', 'balcão', 'recepcao', 'recepção' => self::FUNCTION_ATTENDANT,
            'other', 'outro' => self::FUNCTION_OTHER,
            default => $value,
        };
    }

    public function setCpfAttribute($value): void
    {
        $this->attributes['cpf'] = self::normalizeCpf($value !== null ? (string) $value : null);
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->nickname ?: $this->name;
    }

    public function getFunctionLabelAttribute(): string
    {
        return self::FUNCTIONS[$this->function] ?? 'Outro';
    }

    public function getAdmitidoEmAttribute(): ?string
    {
        return $this->hired_at?->format('Y-m-d');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function serviceLines(): HasMany
    {
        return $this->hasMany(OrderServiceLine::class, 'employee_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_INACTIVE);
    }

    public function scopeByFunction(Builder $query, string $function): Builder
    {
        return $query->where('function', self::normalizeFunction($function));
    }

    public function scopeWithActiveOrdersCount(Builder $query): Builder
    {
        if (!Schema::connection('tenant')->hasColumn('order_service_lines', 'employee_id')) {
            return $query->selectRaw('employees.*, 0 as active_orders_count');
        }

        $subquery = DB::connection('tenant')
            ->table('order_service_lines')
            ->join('orders_of_service', 'orders_of_service.id', '=', 'order_service_lines.order_of_service_id')
            ->selectRaw('COUNT(DISTINCT order_service_lines.order_of_service_id)')
            ->whereColumn('order_service_lines.employee_id', 'employees.id')
            ->whereNull('orders_of_service.deleted_at')
            ->whereIn('orders_of_service.status', self::ACTIVE_ORDER_STATUSES)
            ->where('order_service_lines.status', '!=', 'cancelled');

        return $query->select('employees.*')->selectSub($subquery, 'active_orders_count');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}

