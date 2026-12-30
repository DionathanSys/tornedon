<?php

namespace App\Services\Fiscal\Certificates;

class DigitalCertificateEncryption
{
    private function master(string $version): string
    {
        $key = base64_decode((string) config("digital-certificates.keys.{$version}"), true);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new CertificateException('Chave de criptografia de certificados ausente ou inválida.');
        }

        return $key;
    }

    public function encrypt(#[\SensitiveParameter] array $material, string $context): array
    {
        $version = (string) config('digital-certificates.key_version');
        $master = $this->master($version);
        $key = random_bytes(32);
        try {
            return [
                'key_version' => $version,
                'encrypted_data_key' => $this->seal($key, $master, 'key:'.$context),
                'payload' => $this->seal(json_encode($material, JSON_THROW_ON_ERROR), $key, 'material:'.$context),
            ];
        } finally {
            sodium_memzero($key);
            sodium_memzero($master);
        }
    }

    public function decrypt(string $payload, string $wrappedKey, string $version, string $context): array
    {
        $master = $this->master($version);
        $key = $this->open($wrappedKey, $master, 'key:'.$context);
        try {
            return json_decode($this->open($payload, $key, 'material:'.$context), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new CertificateException('Falha de integridade no certificado digital.');
        } finally {
            sodium_memzero($key);
            sodium_memzero($master);
        }
    }

    public function rewrap(string $wrappedKey, string $from, string $to, string $context): string
    {
        $oldMaster = $this->master($from);
        $newMaster = $this->master($to);
        $key = $this->open($wrappedKey, $oldMaster, 'key:'.$context);
        try {
            return $this->seal($key, $newMaster, 'key:'.$context);
        } finally {
            sodium_memzero($key);
            sodium_memzero($oldMaster);
            sodium_memzero($newMaster);
        }
    }

    private function seal(#[\SensitiveParameter] string $plain, #[\SensitiveParameter] string $key, string $context): string
    {
        $nonce = random_bytes(24);

        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, 'v1:'.$context, $nonce, $key));
    }

    private function open(string $encoded, #[\SensitiveParameter] string $key, string $context): string
    {
        $binary = base64_decode($encoded, true);
        if (! is_string($binary) || strlen($binary) < 40) {
            throw new CertificateException('Envelope de certificado inválido.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($binary, 24), 'v1:'.$context, substr($binary, 0, 24), $key);
        if ($plain === false) {
            throw new CertificateException('Falha de integridade no certificado digital.');
        }

        return $plain;
    }
}
