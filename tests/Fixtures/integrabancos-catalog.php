<?php

// Small documentation response fixture; production reads the provider's catalog.
$banks = [
    '461' => ['Asaas', ['client_secret'], ['client_secret']],
    '1' => ['Banco do Brasil', ['client_id', 'client_secret', 'id_aplicacao'], ['client_id', 'client_secret', 'id_aplicacao', 'certificado', 'certificado_senha']],
    '403' => ['Cora', ['client_id', 'certificado_chave_publica', 'certificado_chave_privada'], ['client_id', 'certificado_chave_publica', 'certificado_chave_privada']],
    '364' => ['Efí', ['client_id', 'client_secret'], ['client_id', 'client_secret', 'certificado']],
    '77' => ['Inter', ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada'], ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada']],
    '341' => ['Itaú', ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada'], ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada']],
    '33' => ['Santander', ['client_id', 'client_secret', 'certificado', 'certificado_senha'], ['client_id', 'client_secret', 'certificado', 'certificado_senha']],
    '756' => ['Sicoob', ['client_id', 'certificado_chave_publica', 'certificado_chave_privada'], ['client_id', 'certificado_chave_publica', 'certificado_chave_privada']],
    '748' => ['Sicredi', ['client_id', 'client_secret'], ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada']],
    '237' => ['Bradesco', ['client_id', 'client_secret', 'certificado', 'certificado_senha'], ['client_id', 'client_secret', 'certificado', 'certificado_senha']],
    '41' => ['Banrisul', ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada'], ['client_id', 'client_secret', 'certificado_chave_publica', 'certificado_chave_privada']],
];
$result = [];
foreach ($banks as $code => [$name, $boleto, $pix]) {
    $schemas = [];
    foreach (['cobranca' => $boleto, 'pix' => $pix] as $group => $fields) {
        $properties = [];
        foreach ($fields as $field) {
            $file = in_array($field, ['certificado', 'certificado_chave_publica', 'certificado_chave_privada'], true);
            $properties[$field] = ['type' => 'string', 'required' => ! ((int) $code === 41 && $group === 'cobranca' && $file),
                'description' => $file ? 'Arquivo do certificado ou chave.' : 'Credencial fornecida pelo banco.',
                ...($file ? ['rules' => ['Enviar em base64']] : ['maxLength' => 1000])];
        }
        $schemas[$group] = ['auth' => ['type' => 'object', 'properties' => ['autenticacao' => ['type' => 'object', 'properties' => $properties]]]];
    }
    $result[] = ['data' => ['id' => (int) $code, 'name' => $name, 'status' => 1], 'schemas' => $schemas];
}

return ['banks' => $result];
