<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enum\AccountReceivable\Status;
use App\Models\Concerns\HasFinancialConsideration;
use App\Models\Concerns\HasInstallmentPaymentMethod;
use App\Models\Concerns\ProtectsFinancialHistory;
use App\Models\Concerns\SkipsGeneratedColumns;
use App\Models\Concerns\TracksFinancialAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccountReceivableInstallment extends Model
{
    use HasFinancialConsideration;
    use HasInstallmentPaymentMethod;
    use ProtectsFinancialHistory;
    use SkipsGeneratedColumns;
    use TracksFinancialAuthorship;

    protected $fillable = [
        'account_receivable_id',
        'company_id',
        'sequence_number',
        'payment_method',
        'status',
        'due_date',
        'competence_date',
        'received_date',
        'original_amount',
        'interest_amount',
        'fine_amount',
        'discount_amount',
        'due_amount',
        'received_amount',
        'balance_amount',
        'financial_account_id',
        'auto_bank_slip_issuance',
        'auto_pix_charge_issuance',
        'chart_account_id',
        'financial_category_id',
        'cost_center_id',
        'result_center_id',
        'description',
        'notes',
    ];

    protected $casts = [
        'status' => Status::class,
        'due_date' => 'date',
        'competence_date' => 'date',
        'received_date' => 'date',
        'original_amount' => MoneyCast::class,
        'interest_amount' => MoneyCast::class,
        'fine_amount' => MoneyCast::class,
        'discount_amount' => MoneyCast::class,
        'due_amount' => MoneyCast::class,
        'received_amount' => MoneyCast::class,
        'balance_amount' => MoneyCast::class,
        'auto_bank_slip_issuance' => 'boolean',
        'auto_pix_charge_issuance' => 'boolean',
    ];

    public function accountReceivable(): BelongsTo
    {
        return $this->belongsTo(AccountReceivable::class);
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function financialCategory(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class, 'financial_category_id');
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

    public function payments(): HasMany
    {
        return $this->hasMany(AccountReceivableInstallmentPayment::class, 'account_receivable_installment_id');
    }

    public function bankSlips(): HasMany
    {
        return $this->hasMany(BankSlip::class, 'account_receivable_installment_id');
    }

    public function latestBankSlip(): HasOne
    {
        return $this->hasOne(BankSlip::class, 'account_receivable_installment_id')->latestOfMany();
    }

    public function pixCharges(): HasMany
    {
        return $this->hasMany(PixCharge::class, 'account_receivable_installment_id');
    }

    public function latestPixCharge(): HasOne
    {
        return $this->hasOne(PixCharge::class, 'account_receivable_installment_id')->latestOfMany();
    }
}
