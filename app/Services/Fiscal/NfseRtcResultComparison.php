<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;

/** Compares authorized XML with manual local expectations. Never imports rates or recalculates the note. */
final class NfseRtcResultComparison
{
    public function record(FiscalDocument $document, ?string $xml): void
    {
        if (! $document->isNfse()) {
            return;
        }
        $memory = data_get($document->items()->first()?->fiscal_snapshot, 'metadata.rtc_nfse');
        if (! is_array($memory)) {
            return;
        }
        try {
            $result = $this->compare($document, $memory, $xml);
        } catch (\Throwable) {
            $result = ['status' => 'pending', 'message' => 'Retorno XML sem dados verificáveis para conferência RTC.'];
        }
        $logs = $document->logs ?? [];
        $logs['rtc_nfse_comparison'] = $result + ['comparison_version' => 2, 'scope' => 'local_expectations_only',
            'checked_at' => now()->toIso8601String()];
        $document->update(['logs' => $logs]);
    }

    private function compare(FiscalDocument $document, array $memory, ?string $input): array
    {
        if (! $input) {
            return ['status' => 'pending', 'message' => 'XML autorizado ausente; valores ausentes não equivalem a zero.'];
        }
        $xml = str_starts_with(ltrim($input), '<') ? $input : base64_decode($input, true);
        if (! is_string($xml) || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return ['status' => 'pending', 'message' => 'XML inválido para conferência RTC.'];
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $nodes = $root ? $root->xpath('//*[local-name()="infNFSe"]') : [];
        if (count($nodes) !== 1) {
            return ['status' => 'pending', 'message' => 'Retorno não contém uma única NFS-e nacional verificável.'];
        }
        $info = $nodes[0];
        $get = function (string $path) use ($info): ?string {
            $xpath = './'.implode('/', array_map(fn ($name) => '*[local-name()="'.$name.'"]', explode('/', $path)));
            $values = $info->xpath($xpath);

            return count($values) === 1 ? trim((string) $values[0]) : null;
        };
        $issuer = $get('DPS/infDPS/prest/CNPJ');
        if ($issuer === null || $issuer !== preg_replace('/\D/', '', (string) $document->company->document_number)) {
            return ['status' => 'pending', 'message' => 'Emitente do XML ausente ou diferente da empresa da nota.'];
        }
        $identity = [];
        foreach (['DPS/infDPS/nDPS' => $document->rps_number, 'DPS/infDPS/serie' => $document->rps_series] as $path => $value) {
            $actual = $get($path);
            $normalize = fn ($number) => is_scalar($number) && preg_match('/^[0-9]+$/D', (string) $number)
                ? (ltrim((string) $number, '0') ?: '0') : null;
            $expectedNumber = $normalize($value);
            $actualNumber = $normalize($actual);
            $identity[$path] = ['expected' => $value, 'actual' => $actual,
                'status' => $expectedNumber === null || $actualNumber === null ? 'missing'
                    : ($expectedNumber === $actualNumber ? 'matched' : 'different')];
        }
        if (collect($identity)->contains(fn ($field) => $field['status'] !== 'matched')) {
            return ['status' => collect($identity)->contains(fn ($field) => $field['status'] === 'different') ? 'different' : 'pending',
                'identity' => $identity, 'message' => 'Número/série da DPS ausentes ou diferentes do RPS registrado; valores não conferidos.'];
        }
        $expected = ['valores/vBC' => $memory['taxes']['iss']['base'], 'valores/vISSQN' => $memory['taxes']['iss']['amount']];
        if (isset($memory['base_calculation']['bases']['regular'])) {
            $expected['IBSCBS/valores/vBC'] = $memory['base_calculation']['bases']['regular']['amount'];
        }
        if (isset($memory['base_calculation']['bases']['sn'])) {
            $expected['IBSCBS/valores/vReceitaBrutaSN'] = $memory['base_calculation']['bases']['sn']['amount'];
        }
        foreach (['ibs' => ['pIBSSN', 'vIBSSN'], 'cbs' => ['pCBSSN', 'vCBSSN']] as $name => [$rate, $amount]) {
            if ($memory['taxes'][$name]['status'] === 'calculated' && ($name === 'ibs' || $memory['regime'] !== 'regular')) {
                $expected['IBSCBS/totCIBS/gTribSN/'.$rate] = $memory['taxes'][$name]['rate'];
                $expected['IBSCBS/totCIBS/gTribSN/'.$amount] = $memory['taxes'][$name]['amount'];
            }
        }
        $fields = [];
        $missing = $different = false;
        foreach ($expected as $path => $value) {
            $actual = $get($path);
            $scale = str_contains($path, '/p') ? 4 : 2;
            if ($actual === null || ! preg_match('/^[0-9]+(\.[0-9]{1,'.$scale.'})?$/D', $actual)) {
                $missing = true;
                $status = 'missing';
            } else {
                $status = bccomp($actual, $value, $scale) === 0 ? 'matched' : 'different';
                $different = $different || $status === 'different';
            }
            $fields[$path] = ['expected' => $value, 'actual' => $actual, 'status' => $status];
        }

        return ['status' => $different ? 'different' : ($missing || $memory['regime'] === 'regular' ? 'pending' : 'matched'), 'identity' => $identity, 'fields' => $fields,
            'message' => $memory['regime'] === 'regular' ? 'Bases/ISS conferidos quando presentes; totais regulares exigem confronto completo com XML de homologação.' : 'Conferência da memória local; não altera parâmetros ou valores autorizados.'];
    }
}
