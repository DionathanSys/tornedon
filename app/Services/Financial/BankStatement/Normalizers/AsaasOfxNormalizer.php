<?php

namespace App\Services\Financial\BankStatement\Normalizers;

final class AsaasOfxNormalizer extends AbstractBankOfxNormalizer
{
    protected function supportedBankIds(): array
    {
        return ['461'];
    }

    public function institutionName(): string
    {
        return 'Asaas';
    }
}
