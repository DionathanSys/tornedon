<?php

namespace App\Services\Fiscal\Certificates;

use App\Models\Company;

class DigitalCertificateValidator
{
    public function read(#[\SensitiveParameter] string $pfx, #[\SensitiveParameter] string $password): array
    {
        if ($pfx === '' || strlen($pfx) > 1048576 || ! @openssl_pkcs12_read($pfx, $material, $password)) {
            while (openssl_error_string() !== false) {
            }
            throw new CertificateException('Não foi possível abrir o A1. Verifique a senha e a compatibilidade do arquivo PKCS#12.');
        }

        return $material;
    }

    public function validate(Company $company, #[\SensitiveParameter] array $material, bool $migration = false): array
    {
        $cert = $material['cert'] ?? '';
        $key = $material['pkey'] ?? '';
        $parsed = @openssl_x509_parse($cert);
        if (! is_array($parsed) || $key === '' || ! @openssl_x509_check_private_key($cert, $key)) {
            throw new CertificateException('O A1 não contém certificado e chave privada correspondentes.');
        }
        if (($parsed['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($parsed['validTo_time_t'] ?? 0) <= time()) {
            throw new CertificateException('O certificado está vencido ou ainda não é válido.');
        }
        if (str_contains($parsed['extensions']['basicConstraints'] ?? '', 'CA:TRUE') ||
            ! str_contains($parsed['extensions']['keyUsage'] ?? '', 'Digital Signature')) {
            throw new CertificateException('O certificado não permite assinatura digital de titular.');
        }
        $details = openssl_pkey_get_details(openssl_pkey_get_private($key));
        // Current SEFAZ XMLDSIG implementation uses RSA-SHA256, not ECDSA.
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048 ||
            ! preg_match('/sha(?:224|256|384|512)/i', (string) ($parsed['signatureTypeSN'] ?? ''))) {
            throw new CertificateException('Este fluxo exige certificado A1 com chave RSA de pelo menos 2048 bits e assinatura SHA-2, compatível com a manifestação SEFAZ.');
        }
        $document = app(CertificateDocument::class)->cnpj($cert);
        $expected = preg_replace('/\D/', '', (string) $company->document_number);
        if ($document === null || strlen($expected) !== 14 ||
            ($migration ? substr($document, 0, 8) !== substr($expected, 0, 8) : $document !== $expected)) {
            throw new CertificateException('O CNPJ do certificado não corresponde à empresa. Novos envios exigem o CNPJ completo do emitente.');
        }
        $this->validateChain($cert, $material['extracerts'] ?? []);

        return [
            'fingerprint_sha256' => strtolower(openssl_x509_fingerprint($cert, 'sha256')),
            'holder_document' => $document,
            'holder_name' => mb_substr((string) ($parsed['subject']['CN'] ?? ''), 0, 255),
            'issuer' => mb_substr((string) ($parsed['issuer']['CN'] ?? ''), 0, 255),
            'valid_from' => date('Y-m-d H:i:s', $parsed['validFrom_time_t']),
            'valid_until' => date('Y-m-d H:i:s', $parsed['validTo_time_t']),
        ];
    }

    private function validateChain(string $cert, array $chain): void
    {
        $ca = config('digital-certificates.ca_bundle');
        if (! is_string($ca) || ! is_file($ca) || ! is_readable($ca)) {
            throw new CertificateException('Configure o bundle de raízes confiáveis ICP-Brasil antes de utilizar certificados.');
        }
        // Only PUBLIC intermediates are temporarily written; never PFX, password or private key.
        $file = null;
        try {
            if ($chain !== []) {
                $file = tempnam(sys_get_temp_dir(), 'a1_chain_');
                if ($file === false || file_put_contents($file, implode("\n", $chain)) === false) {
                    throw new CertificateException('Falha ao preparar a cadeia pública do certificado.');
                }
            }
            if (@openssl_x509_checkpurpose($cert, X509_PURPOSE_SSL_CLIENT, [$ca], $file) !== true) {
                throw new CertificateException('Não foi possível validar a cadeia ICP-Brasil ou o uso TLS do certificado.');
            }
        } finally {
            if (is_string($file)) {
                @unlink($file);
            }
        }
    }
}
