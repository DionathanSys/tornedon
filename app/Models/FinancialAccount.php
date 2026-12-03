<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enum\Financial\FinancialAccountType;
use App\Models\Concerns\TracksFinancialAuthorship;
use App\Support\Financial\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinancialAccount extends Model
{
    use SoftDeletes;
    use TracksFinancialAuthorship;

    protected $fillable = [
        'company_id',
        'name',
        'type',
        'institution_name',
        'branch',
        'account_number',
        'pix_key',
        'opening_balance',
        'reconciliation_amount_tolerance',
        'reconciliation_date_tolerance_days',
        'opened_at',
        'is_active',
        'is_default',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'type' => FinancialAccountType::class,
        'opening_balance' => MoneyCast::class,
        'reconciliation_amount_tolerance' => MoneyCast::class,
        'reconciliation_date_tolerance_days' => 'integer',
        'opened_at' => 'date',
        'is_active' => 'boolean',
        'is_default' => 'boolean',
    ];

    protected $appends = [
        'current_balance',
    ];

    protected static function booted(): void
    {
        static::saved(function (self $account): void {
            if (! $account->is_default) {
                return;
            }

            static::query()
                ->where('company_id', $account->company_id)
                ->whereKeyNot($account->getKey())
                ->where('is_default', true)
                ->each(fn (self $other) => $other->update(['is_default' => false]));
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function cashMovements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function statementImports(): HasMany
    {
        return $this->hasMany(BankStatementImport::class);
    }

    public function bankAccountConnections(): HasMany
    {
        return $this->hasMany(BankAccountConnection::class);
    }

    public function companyCreditCardsAsDefault(): HasMany
    {
        return $this->hasMany(CompanyCreditCard::class, 'default_financial_account_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeDefault(Builder $query): Builder
    {
        return $query->where('is_default', true);
    }

    public function getCurrentBalanceAttribute(): float
    {
        $balance = Money::stored($this, 'opening_balance');
        $balance += (int) $this->cashMovements()->effective()
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE -amount END), 0) as net_amount', ['inflow'])
            ->toBase()->value('net_amount');

        return (float) Money::decimal($balance);
    }

    public function getDisplayNameAttribute(): string
    {
        $type = $this->type?->description();

        return $type ? "{$this->name} ({$type})" : $this->name;
    }

    public static function optionsForCompany(int $companyId): array
    {
        return static::query()
            ->where('company_id', $companyId)
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (self $account) => [$account->id => $account->display_name])
            ->toArray();
    }

    public static function defaultIdForCompany(int $companyId): ?int
    {
        return static::query()
            ->where('company_id', $companyId)
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->value('id');
    }
}
