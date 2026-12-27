<?php

namespace App\Services\Fiscal;

use App\Models\Address;
use App\Models\FiscalDocument;
use App\Models\FiscalProfile;
use App\Models\FiscalRegimePeriod;
use App\Models\FiscalRevenueCategory;
use App\Models\FiscalRule;
use App\Models\Product;
use App\Models\RequisitionItem;
use App\Models\Service;
use Illuminate\Support\Collection;

/** One document, one configuration read. Never retained across requests or companies. */
final class FiscalResolutionData
{
    public readonly ?FiscalProfile $profile;

    public readonly ?FiscalRegimePeriod $period;

    public readonly Collection $rules;

    public readonly Collection $categories;

    public readonly Collection $rates;

    public readonly Collection $products;

    public readonly Collection $services;

    public readonly Collection $origins;

    public readonly ?Address $recipientAddress;

    public function __construct(public readonly FiscalDocument $document, Collection $items)
    {
        $company = $document->company;
        $this->recipientAddress = $document->customer?->resolveAddressForCompany($company->id);
        $this->profile = FiscalProfile::whereBelongsTo($company)->where('is_active', true)->first();
        $fiscalDate = $document->isNfse() ? ($document->service_provided_at ?? $document->issued_at) : $document->issued_at;
        $this->period = app(FiscalRegimeResolver::class)->resolve($company, $fiscalDate);
        $this->rules = FiscalRule::whereBelongsTo($company)->where('is_active', true)->get();
        $this->categories = FiscalRevenueCategory::whereBelongsTo($company)->get()->keyBy('id');
        $this->rates = $this->period?->rates()->whereBelongsTo($company)->get() ?? collect();
        $this->products = Product::with('tax')->whereBelongsTo($company)->whereIn('id', $items->pluck('product_id')->filter())->get()->keyBy('id');
        $this->services = Service::whereBelongsTo($company)->whereIn('id', $items->pluck('service_id')->filter())->get()->keyBy('id');
        $this->origins = RequisitionItem::with('requisition.productionOrder')
            ->whereHas('requisition', fn ($query) => $query->where('company_id', $company->id))
            ->whereIn('id', $items->pluck('requisition_item_id')->filter())->get()->keyBy('id');
    }
}
