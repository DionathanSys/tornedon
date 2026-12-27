<?php

namespace App\Services\Fiscal;

use App\Enum\Tax\TaxRegime;
use Illuminate\Validation\ValidationException;

final class NfseRtcTaxAdapter
{
    public function group(array $memory): array
    {
        if ($memory['identity']['model'] !== 'nacional') {
            $this->fail('Contrato RTC municipal/IPM não verificado. Não copiar campos nacionais para o leiaute municipal.');
        }
        if ($memory['tax_regime'] === TaxRegime::SIMPLES_NACIONAL->value || $memory['regime'] !== 'regular') {
            $this->fail('Transmissão SN/mista pendente de contrato: o schema nacional v2 não mapeia regApIBSCBSSN/cAtvSN/gTribSN. regApTribSN não os substitui.');
        }
        if (($memory['parameters']['base_policy']['nfse']['authority'] ?? null) !== 'provider') {
            $this->fail('Declare na regra que o autorizador calcula os valores finais, conferidos contra a memória manual local.');
        }
        if ($memory['status'] !== 'calculated' || $memory['signature']['classification'] !== '000001') {
            $this->fail('Condicionalidade de grupos sem tributação/especiais NFS-e exige contrato verificado; não inventar campos obrigatórios.');
        }

        return ['consumidor_final' => $memory['signature']['personal_use'] ? '1' : '0',
            'codigo_fornecimento' => $memory['signature']['operation_code'], 'situacao_tributaria' => $memory['signature']['cst'],
            'classificacao_tributaria' => $memory['signature']['classification']];
    }

    public function service(array $service, array $memory): array
    {
        $service['ibs_cbs'] = $this->group($memory);
        $service['endereco_local_prestacao'] = ['codigo_municipio_prestacao' => $memory['provider_context']['service_city_code']];
        $service['valor_servicos'] = (float) $memory['inputs']['total_price'];
        if ($memory['inputs']['discount_amount'] !== '0.00') {
            $service['valor_desconto_incondicionado'] = (float) $memory['inputs']['discount_amount'];
        } else {
            unset($service['valor_desconto_incondicionado']);
        }
        $service['tributos_municipais'] = ['tipo_operacao' => '1', 'aliquota_iss' => (float) $memory['signature']['iss_rate']];
        if ($memory['signature']['iss_withheld']) {
            $service['tributos_municipais']['responsavel_retencao'] = '2';
        }
        // Schema v2 has no valor_base_calculo_iss, gTribSN, or client IBS/CBS amounts/rates here.
        unset($service['tributos_nacionais'], $service['tributos_totais']);

        return $service;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['rtc' => $message]);
    }
}
