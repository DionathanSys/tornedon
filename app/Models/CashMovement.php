<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enum\Financial\CashMovementDirection;
use App\Models\Concerns\HasAttachments;
use App\Models\Concerns\HasGroupedFinancialEffect;
use App\Models\Concerns\TracksFinancialAuthorship;
use App\Support\Financial\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class CashMovement extends Model
{
    public const FINANCIAL_RETURN = 'financial_return';

    use HasAttachments;
    use HasGroupedFinancialEffect;
    use TracksFinancialAuthorship;

    protected $fillable = [
        'company_id',
        'financial_account_id',
        'financial_category_id',
        'chart_account_id',
        'cost_center_id',
        'result_center_id',
        'direction',
        'transaction_date',
        'competence_date',
        'amount',
        'description',
        'origin_type',
        'origin_id',
        'counterparty_partner_id',
        'manual_counterparty_name',
        'counterparty_financial_account_id',
        'transfer_group_id',
        'notes',
        'participants_snapshot',
        'reversed_at',
        'reversal_of_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'direction' => CashMovementDirection::class,
        'transaction_date' => 'date',
        'competence_date' => 'date',
        'amount' => MoneyCast::class,
        'participants_snapshot' => 'array',
        'reversed_at' => 'datetime',
    ];

    protected $appends = [
        'signed_amount',
        'origin_label',
        'party_from_label',
        'party_to_label',
        'account_from_label',
        'account_to_label',
        'counterparty_label',
        'tracking_label',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    public function financialCategory(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class);
    }

    public function chartAccount(): BelongsTo
    {
        return $this->belongsTo(ChartAccount::class, 'chart_account_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    public function resultCenter(): BelongsTo
    {
        return $this->belongsTo(ResultCenter::class, 'result_center_id');
    }

    public function counterpartyPartner(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'counterparty_partner_id');
    }

    public function counterpartyFinancialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'counterparty_financial_account_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    public function statementLines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }

    public function statementAllocations(): HasMany
    {
        return $this->hasMany(BankStatementAllocation::class);
    }

    public function hasStatementLinks(): bool
    {
        if (array_key_exists('statement_lines_exists', $this->attributes) && array_key_exists('statement_allocations_exists', $this->attributes)) {
            return (bool) $this->statement_lines_exists || (bool) $this->statement_allocations_exists;
        }

        return $this->statementLines()->exists() || $this->statementAllocations()->exists();
    }

    public function transferGroupRecords(): HasMany
    {
        return $this->hasMany(self::class, 'transfer_group_id', 'transfer_group_id')
            ->where('origin_type', 'manual')->whereNull('reversal_of_id')->orderBy('id');
    }

    public function payablePayment(): BelongsTo
    {
        return $this->belongsTo(AccountPayableInstallmentPayment::class, 'origin_id');
    }

    public function receivablePayment(): BelongsTo
    {
        return $this->belongsTo(AccountReceivableInstallmentPayment::class, 'origin_id');
    }

    public function scopeReconciled(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereHas('statementLines')->orWhereHas('statementAllocations'));
    }

    public function scopeUnreconciled(Builder $query): Builder
    {
        return $query->whereDoesntHave('statementLines')->whereDoesntHave('statementAllocations');
    }

    public function scopeReconcilable(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('reversed_at')
            ->orWhereHas('reversals', fn (Builder $reversals) => $reversals->where('origin_type', self::FINANCIAL_RETURN)))
            ->where(fn (Builder $query) => $query->whereNull('reversal_of_id')->orWhere('origin_type', self::FINANCIAL_RETURN));
    }

    public function isReconcilable(): bool
    {
        return (! $this->reversal_of_id || $this->origin_type === self::FINANCIAL_RETURN)
            && (! $this->reversed_at || $this->reversals()->where('origin_type', self::FINANCIAL_RETURN)->exists());
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeUnreversed(Builder $query): Builder
    {
        return $query->whereNull('reversal_of_id');
    }

    public function isTransfer(): bool
    {
        if ($this->origin_type !== 'manual' || blank($this->transfer_group_id)) {
            return false;
        }

        $group = $this->transferGroupMovements();

        if ($group->count() !== 2 || ! $group->contains('id', $this->id)) {
            return false;
        }

        $directions = $group
            ->pluck('direction')
            ->map(fn (CashMovementDirection|string|null $direction) => $direction instanceof CashMovementDirection ? $direction->value : $direction)
            ->sort()
            ->values()
            ->all();

        return $directions === [
            CashMovementDirection::INFLOW->value,
            CashMovementDirection::OUTFLOW->value,
        ] && $group->pluck('financial_account_id')->unique()->count() === 2;
    }

    public function transferCounterpart(): ?self
    {
        if (! $this->isTransfer()) {
            return null;
        }

        return $this->transferGroupMovements()
            ->firstWhere('id', '!=', $this->id);
    }

    /**
     * @return Collection<int, self>
     */
    public function transferGroupMovements(): Collection
    {
        if (blank($this->transfer_group_id)) {
            return new Collection;
        }

        if ($this->relationLoaded('transferGroupRecords')) {
            return $this->transferGroupRecords->where('company_id', $this->company_id)->values();
        }

        return self::query()
            ->where('company_id', $this->company_id)
            ->where('transfer_group_id', $this->transfer_group_id)
            ->where('origin_type', 'manual')
            ->whereNull('reversal_of_id')
            ->orderBy('id')
            ->get();
    }

    public function getSignedAmountAttribute(): float
    {
        return round(((float) $this->amount) * ($this->direction?->multiplier() ?? 1), 2);
    }

    public function getOriginLabelAttribute(): string
    {
        return match ($this->origin_type) {
            null, 'manual' => 'Manual',
            self::FINANCIAL_RETURN => 'Estorno / devolução financeira',
            AccountPayableInstallmentPayment::class => 'Pagamento de conta a pagar',
            AccountReceivableInstallmentPayment::class => 'Recebimento de conta a receber',
            default => Str::headline(class_basename((string) $this->origin_type)),
        };
    }

    public function getPartyFromLabelAttribute(): string
    {
        return match ($this->direction) {
            CashMovementDirection::OUTFLOW => $this->resolveCompanyLabel(),
            CashMovementDirection::INFLOW => $this->resolveCounterpartyPartnerLabel(),
            default => 'Não informado',
        };
    }

    public function getPartyToLabelAttribute(): string
    {
        return match ($this->direction) {
            CashMovementDirection::OUTFLOW => $this->resolveCounterpartyPartnerLabel(),
            CashMovementDirection::INFLOW => $this->resolveCompanyLabel(),
            default => 'Não informado',
        };
    }

    public function getAccountFromLabelAttribute(): string
    {
        return match ($this->direction) {
            CashMovementDirection::OUTFLOW => $this->resolvePrimaryAccountLabel(),
            CashMovementDirection::INFLOW => $this->resolveCounterpartyAccountLabel(),
            default => 'Não informado',
        };
    }

    public function getAccountToLabelAttribute(): string
    {
        return match ($this->direction) {
            CashMovementDirection::OUTFLOW => $this->resolveCounterpartyAccountLabel(),
            CashMovementDirection::INFLOW => $this->resolvePrimaryAccountLabel(),
            default => 'Não informado',
        };
    }

    public function getTrackingLabelAttribute(): string
    {
        $segments = [];

        if ($this->counterparty_partner_id !== null || $this->snapshotValue('counterparty_partner_name') !== null) {
            $segments[] = "{$this->party_from_label} -> {$this->party_to_label}";
        }

        if (
            $this->counterparty_financial_account_id !== null
            || $this->snapshotValue('counterparty_financial_account_name') !== null
        ) {
            $segments[] = "{$this->account_from_label} -> {$this->account_to_label}";
        }

        if ($segments !== []) {
            return implode(' | ', $segments);
        }

        return "{$this->resolvePrimaryAccountLabel()} | {$this->origin_label}";
    }

    public function getCounterpartyLabelAttribute(): string
    {
        return $this->resolveCounterpartyPartnerLabel();
    }

    private function resolveCompanyLabel(): string
    {
        return $this->snapshotValue('company_name')
            ?? $this->company?->name
            ?? 'Empresa';
    }

    private function resolveCounterpartyPartnerLabel(): string
    {
        return $this->snapshotValue('counterparty_partner_name')
            ?? $this->manual_counterparty_name
            ?? $this->counterpartyPartner?->name
            ?? $this->resolveOriginCounterpartyLabel()
            ?? 'Não informado';
    }

    private function resolveOriginCounterpartyLabel(): ?string
    {
        if ($this->origin_type === AccountReceivableInstallmentPayment::class && $this->origin_id !== null) {
            return $this->receivablePayment
                ?->installment
                ?->accountReceivable
                ?->counterparty_label;
        }

        if ($this->origin_type === AccountPayableInstallmentPayment::class && $this->origin_id !== null) {
            return $this->payablePayment
                ?->installment
                ?->accountPayable
                ?->counterparty_label;
        }

        return null;
    }

    private function resolvePrimaryAccountLabel(): string
    {
        return $this->snapshotValue('financial_account_name')
            ?? $this->financialAccount?->display_name
            ?? $this->financialAccount?->name
            ?? 'Não informado';
    }

    private function resolveCounterpartyAccountLabel(): string
    {
        return $this->snapshotValue('counterparty_financial_account_name')
            ?? $this->counterpartyFinancialAccount?->display_name
            ?? $this->counterpartyFinancialAccount?->name
            ?? 'Não informado';
    }

    private function snapshotValue(string $key): mixed
    {
        return data_get($this->participants_snapshot, $key);
    }

    protected function amount(): Attribute
    {
        return Attribute::make(
            set: fn (mixed $value) => abs(Money::cents($value)),
        );
    }
}
