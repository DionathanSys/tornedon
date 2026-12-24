<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Company;
use App\Models\Product;
use App\Models\SefazDistributionDocument;
use App\Models\User;
use App\Services\Access\UserAccessService;
use App\Services\Audit\AuditRecorder;
use App\Services\NcmService;
use App\Services\Product\ProductUnitConversionService;
use App\Services\ProductTax\ProductTaxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class LinkSefazProduct
{
    public function execute(Company $company, User $user, int $documentId, int $index, ?int $productId, ?string $unit): array
    {
        return DB::transaction(function () use ($company, $user, $documentId, $index, $productId, $unit): array {
            $document = SefazDistributionDocument::where('company_id', $company->id)->lockForUpdate()->findOrFail($documentId);
            Gate::forUser($user)->authorize('update', $document);
            $items = array_values($document->items_json ?? []);
            if (! isset($items[$index])) {
                throw ValidationException::withMessages(['product_id' => 'Item não encontrado. Atualize a página do DF-e.']);
            }
            $product = null;
            $message = null;
            $warning = false;
            if ($productId !== null) {
                $product = Product::where('company_id', $company->id)->lockForUpdate()->findOrFail($productId);
                $unit = mb_strtoupper(trim((string) $unit));
                if (! app(ProductUnitConversionService::class)->isAllowedUnit($product, $unit)) {
                    throw ValidationException::withMessages(['product_unit' => 'Selecione uma unidade cadastrada no produto.']);
                }
                [$message, $warning] = $this->completeNcm($company, $user, $document, $items[$index], $product);
            }
            $items[$index]['product_id'] = $product?->id;
            $items[$index]['product_name'] = $product?->name;
            $items[$index]['product_unit'] = $product ? $unit : null;
            app(SefazDistributionDocumentService::class)->updateItemMappings($document, $items, $user->id);

            return ['message' => $message, 'warning' => $warning];
        });
    }

    private function completeNcm(Company $company, User $user, SefazDistributionDocument $document, array $item, Product $product): array
    {
        $ncm = trim((string) ($item['ncm'] ?? $item['ncm_code'] ?? ''));
        $current = $product->tax()->lockForUpdate()->first()?->ncm_code;
        if (! preg_match('/^(?!00000000)[0-9]{8}$/D', $ncm)) {
            return [blank($current) ? 'NCM pendente: o XML não contém oito dígitos válidos.' : 'NCM do XML ausente ou inválido. Cadastro preservado.', true];
        }
        if (filled($current)) {
            return $current === $ncm ? ["NCM {$ncm} conferido.", false]
                : ["NCM divergente: XML {$ncm}, cadastro {$current}. Confira a classificação. O cadastro foi mantido.", true];
        }
        $catalog = app(NcmService::class);
        if ($catalog->hasData() && ! $catalog->isValid($ncm)) {
            return ["NCM pendente: {$ncm} não consta na tabela vigente. Confira a classificação.", true];
        }
        if (! app(UserAccessService::class)->allows($user, $company, 'products.update') || ! Gate::forUser($user)->allows('update', $product)) {
            return ['NCM pendente: é necessária permissão para alterar o produto.', true];
        }
        $tax = app(ProductTaxService::class)->update($product->id, $user->id, ['ncm_code' => $ncm]);
        if (! $tax) {
            throw ValidationException::withMessages(['product_id' => 'Não foi possível salvar o NCM. Confira o cadastro fiscal do produto.']);
        }
        app(AuditRecorder::class)->recordModelEvent($product, 'product.ncm_from_dfe', 'NCM preenchido pelo vínculo do DF-e',
            ['ncm_code' => $current], ['ncm_code' => $ncm], $user->id,
            metadata: ['distribution_document_id' => $document->id, 'line' => $item['line'] ?? null]);

        return ["NCM {$ncm} preenchido no cadastro do produto.", false];
    }
}
