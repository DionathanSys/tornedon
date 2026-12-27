<?php

// Atualização manual pelo mantenedor: fornecer via stdin o HTML salvo de
// https://dfe-portal.svrs.rs.gov.br/Cff/ClassificacaoTributaria e revisar o diff.
// Não importar percentuais nem dados de contribuintes.
require __DIR__.'/../vendor/autoload.php';

use App\Enum\Tax\IbsCbsCst;

if (! preg_match('/var dadosOriginais\s*=\s*(\[.*\]);/m', stream_get_contents(STDIN), $matches)) {
    throw new RuntimeException('Dados do catálogo não encontrados.');
}
$catalog = [];
foreach (json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR) as $group) {
    $cst = IbsCbsCst::from($group['Cst'])->value;
    foreach ($group['ClassificacoesTributarias'] as $item) {
        $code = $item['CodClassTrib'];
        if (! preg_match('/^\d{6}$/D', $code) || $item['Cst'] !== $cst || isset($catalog[$code])) {
            throw new RuntimeException("Revisar classificação {$code}.");
        }
        $catalog[$code] = [
            'cst' => $cst, 'name' => $item['NomeReduzido'] ?: $item['NomeClassTrib'],
            'from' => substr(max($group['DthIniVig'], $item['DthIniVig']), 0, 10),
            'until' => substr(min($group['DthFimVig'] ?? '9999-12-31', $item['DthFimVig'] ?? '9999-12-31'), 0, 10),
            'nfe' => $item['IndNfe'], 'nfse' => $item['IndNfse'], 'tpRBSN' => $item['TipoRbSn'],
            'flags' => array_keys(array_filter($group, fn ($value) => $value === true)),
        ];
    }
}
if (count(array_unique(array_column($catalog, 'cst'))) !== count(IbsCbsCst::cases())) {
    throw new RuntimeException('Catálogo incompleto.');
}
$rows = [];
foreach ($catalog as $code => $row) {
    $rows[] = '  "'.$code.'": '.json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
file_put_contents(__DIR__.'/../resources/ibs-cbs-catalog.json', "{\n".implode(",\n", $rows)."\n}\n");
