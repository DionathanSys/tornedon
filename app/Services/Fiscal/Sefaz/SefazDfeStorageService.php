<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SefazDfeStorageService
{
    public function storeRawResponse(Company $company, string $xml): string
    {
        $path = sprintf(
            'sefaz/distribution/company-%d/batches/%s-resposta-sefaz.xml',
            $company->id,
            now()->format('YmdHis').'-'.Str::random(8),
        );

        $this->put($path, $xml);

        return $path;
    }

    public function storeSummaryXml(Company $company, string $documentKey, string $nsu, string $xml): string
    {
        $path = sprintf(
            'sefaz/distribution/company-%d/%s/summary/%s-%s.xml',
            $company->id,
            $documentKey,
            $nsu !== '' ? $nsu : 'sem-nsu',
            hash('sha256', $xml),
        );

        $this->put($path, $xml);

        return $path;
    }

    public function storeFullXml(Company $company, string $documentKey, string $nsu, string $xml): string
    {
        $path = sprintf(
            'sefaz/distribution/company-%d/%s/full/%s-%s.xml',
            $company->id,
            $documentKey,
            $nsu !== '' ? $nsu : 'sem-nsu',
            hash('sha256', $xml),
        );

        $this->put($path, $xml);

        return $path;
    }

    public function read(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return Storage::disk('local')->get($path);
    }

    public function storeReceiptXml(Company $company, string $xml): string
    {
        $path = sprintf('sefaz/distribution/company-%d/receipts/%s.xml', $company->id, hash('sha256', $xml));
        $this->put($path, $xml);

        return $path;
    }

    private function put(string $path, string $xml): void
    {
        if (! Storage::disk('local')->put($path, $xml)) {
            throw new \RuntimeException('Não foi possível preservar o XML do recebimento DF-e.');
        }
    }

    public function absolutePath(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return Storage::disk('local')->path($path);
    }
}
