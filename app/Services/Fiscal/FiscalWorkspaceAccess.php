<?php

namespace App\Services\Fiscal;

use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\Access\UserAccessService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

final class FiscalWorkspaceAccess
{
    public function document(User $actor, int $companyId, int $id, string $ability = 'view'): FiscalDocument
    {
        $record = FiscalDocument::where('company_id', $companyId)->findOrFail($id);
        abort_unless($this->allows($actor, $companyId, $record, 'fiscal_documents.'.$ability), 403);

        return $record;
    }

    public function invoice(User $actor, int $companyId, int $id): Invoice
    {
        $record = Invoice::where('company_id', $companyId)->findOrFail($id);
        abort_unless($this->allows($actor, $companyId, $record, 'invoices.view'), 403);

        return $record;
    }

    public function allows(User $actor, int $companyId, Model $record, string $permission): bool
    {
        $actor = User::find($actor->id);
        $company = Company::find($companyId);
        if (! $actor || ! $company || ! $company->is_active || ! $actor->isActive() || (int) $record->company_id !== $companyId) {
            return false;
        }
        $authorization = app(CompanyAuthorization::class);
        if (! $authorization->membership($actor, $company) || ! app(UserAccessService::class)->allows($actor, $company, $permission)) {
            return false;
        }

        return ! $authorization->requiresRoleAuthorization($actor, $company, Filament::getCurrentPanel()?->getId())
            || $authorization->allowsRecord($actor, $company, $permission, $record);
    }
}
