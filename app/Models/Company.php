<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Company extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'document_number',
        'address',
        'phone',
        'email',
        'certificate',
        'logo_path',
        'municipal_tax_id',
        'state_tax_id',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'address' => 'array',
        'is_active' => 'boolean',
    ];

    protected $appends = [
        'service_provision_location',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function hrPeople(): HasMany
    {
        return $this->hasMany(HrPerson::class);
    }

    public function purchaseReceipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function hrEntries(): HasMany
    {
        return $this->hasMany(HrEntry::class);
    }

    public function hrReceipts(): HasMany
    {
        return $this->hasMany(HrReceipt::class);
    }

    public function partners(): BelongsToMany
    {
        return $this->belongsToMany(Partner::class, 'company_partner', 'company_id', 'partner_id');
    }

    public function preferences(): HasMany
    {
        return $this->hasMany(CompanyPreference::class);
    }

    public function digitalCertificates(): HasMany
    {
        return $this->hasMany(CompanyDigitalCertificate::class);
    }

    public function activeDigitalCertificate(): HasOne
    {
        // Match both the active pointer and its owning company, including eager loading/whereHas.
        return $this->hasOne(CompanyDigitalCertificate::class)
            ->where('status', 'active')
            ->whereIn('company_digital_certificates.id', self::query()
                ->select('active_digital_certificate_id')
                ->whereColumn('companies.id', 'company_digital_certificates.company_id'));
    }

    public function pendingDigitalCertificate(): HasOne
    {
        return $this->hasOne(CompanyDigitalCertificate::class)->ofMany(['id' => 'max'],
            fn ($query) => $query->whereIn('status', ['pending', 'reconciliation_required']));
    }

    public function latestDigitalCertificate(): HasOne
    {
        return $this->hasOne(CompanyDigitalCertificate::class)->latestOfMany();
    }

    public function commitmentSettings(): HasMany
    {
        return $this->hasMany(CommitmentSetting::class);
    }

    public function commitments(): HasMany
    {
        return $this->hasMany(CustomerCommitment::class);
    }

    public function commitmentImports(): HasMany
    {
        return $this->hasMany(CommitmentImport::class);
    }

    public function entitlements(): HasMany
    {
        return $this->hasMany(CompanyEntitlement::class);
    }

    public function bankAccountConnections(): HasMany
    {
        return $this->hasMany(BankAccountConnection::class);
    }

    public function integraBancosIssuers(): HasMany
    {
        return $this->hasMany(IntegraBancosIssuer::class);
    }

    public function fiscalProfile(): HasOne
    {
        return $this->hasOne(FiscalProfile::class);
    }

    public function equipments(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    public function sefazDistributionDocuments(): HasMany
    {
        return $this->hasMany(SefazDistributionDocument::class);
    }

    public function sefazItemMappings(): HasMany
    {
        return $this->hasMany(SefazItemMapping::class);
    }

    public function cardPaymentProfiles(): HasMany
    {
        return $this->cardInstitutions();
    }

    public function cardInstitutions(): HasMany
    {
        return $this->hasMany(CardInstitution::class);
    }

    public function companyCreditCards(): HasMany
    {
        return $this->hasMany(CompanyCreditCard::class);
    }

    public function companyCardTransactions(): HasMany
    {
        return $this->hasMany(CompanyCardTransaction::class);
    }

    public function companyCardStatements(): HasMany
    {
        return $this->hasMany(CompanyCardStatement::class);
    }

    public function productSequence(): HasOne
    {
        return $this->hasOne(ProductSequence::class);
    }

    public function serviceSequence(): HasOne
    {
        return $this->hasOne(ServiceSequence::class);
    }

    public function quoteSequence(): HasOne
    {
        return $this->hasOne(QuoteSequence::class);
    }

    public function requisitionSequence(): HasOne
    {
        return $this->hasOne(RequisitionSequence::class);
    }

    public function serviceOrderSequence(): HasOne
    {
        return $this->hasOne(ServiceOrderSequence::class);
    }

    public function productionOrderSequence(): HasOne
    {
        return $this->hasOne(ProductionOrderSequence::class);
    }

    public function productionRequestSequence(): HasOne
    {
        return $this->hasOne(ProductionRequestSequence::class);
    }

    public function invoiceSequence(): HasOne
    {
        return $this->hasOne(InvoiceSequence::class);
    }

    public function nfeSequences(): HasMany
    {
        return $this->hasMany(NfeSequence::class);
    }

    public function nfseSequences(): HasMany
    {
        return $this->hasMany(NfseSequence::class);
    }

    public function serviceProvisionLocation(): Attribute
    {
        return Attribute::make(
            get: function () {
                $address = $this->address ?? [];
                $city = $address['city'] ?? '';
                $state = $address['state'] ?? '';

                if (! $city && ! $state) {
                    return '';
                }

                return trim("{$city} - {$state}", ' -');
            }
        );
    }

    /**
     * Busca uma preferência desta empresa
     */
    public function getPreference(string $key, mixed $default = null): mixed
    {
        return CompanyPreference::get($key, $this->id, $default);
    }

    /**
     * Define uma preferência desta empresa
     */
    public function setPreference(string $key, mixed $value): CompanyPreference
    {
        return CompanyPreference::set($key, $value, $this->id);
    }

    /**
     * Remove uma preferência desta empresa
     */
    public function removePreference(string $key): bool
    {
        return CompanyPreference::remove($key, $this->id);
    }
}
