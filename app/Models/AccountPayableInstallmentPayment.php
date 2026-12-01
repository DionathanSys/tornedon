<?php

namespace App\Models;

use App\Models\Concerns\HasGroupedFinancialEffect;
use App\Models\Concerns\TracksFinancialAuthorship;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class AccountPayableInstallmentPayment extends Model
{
    use HasGroupedFinancialEffect;
    use TracksFinancialAuthorship;

    protected $fillable = [
        'account_payable_installment_id',
        'company_id',
        'payment_date',
        'origin',
        'bank_confirmed_at',
        'amount',
        'returned_amount',
        'interest_amount',
        'fine_amount',
        'discount_amount',
        'bank_account_id',
        'financial_account_id',
        'description',
        'notes',
    ];

    protected $casts = [
        'payment_date' => 'date',
        'bank_confirmed_at' => 'datetime',
        'amount' => 'float',
        'returned_amount' => 'float',
        'interest_amount' => 'float',
        'fine_amount' => 'float',
        'discount_amount' => 'float',
    ];

    public function installment(): BelongsTo
    {
        return $this->belongsTo(AccountPayableInstallment::class, 'account_payable_installment_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function cashMovements(): MorphMany
    {
        return $this->morphMany(CashMovement::class, 'origin');
    }
}
