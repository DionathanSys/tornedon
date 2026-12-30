<?php

namespace App\Services\Fiscal\Certificates;

use App\Models\Company;
use Symfony\Component\Process\Process;

/** CLI migration only. Never inject this importer in an operational certificate loader. */
class LegacyCertificateImporter
{
    public function path(Company $company): string
    {
        $reference = (string) $company->certificate;
        if (! preg_match('~^certificates/'.preg_quote((string) $company->id, '~').'/[a-zA-Z0-9_.-]+\.(pfx|p12)$~iD', $reference)) {
            throw new CertificateException('Referência antiga fora do diretório autorizado da empresa.');
        }
        $root = realpath(storage_path('app/private'));
        $path = realpath(storage_path('app/private/'.$reference));
        if (! $root || ! $path || $path !== $root.'/'.$reference || is_link(storage_path('app/private/'.$reference)) || ! is_file($path) || ! is_readable($path)) {
            throw new CertificateException('Arquivo antigo não encontrado no diretório privado autorizado.');
        }
        if (filesize($path) < 1 || filesize($path) > 1048576) {
            throw new CertificateException('Tamanho do certificado antigo inválido.');
        }

        return $path;
    }

    public function read(Company $company, #[\SensitiveParameter] string $password, bool $allowLegacy): array
    {
        if (! app()->runningInConsole()) {
            throw new CertificateException('Importação antiga permitida somente pela ferramenta CLI.');
        }
        $path = $this->path($company);
        $binary = file_get_contents($path);
        try {
            return app(DigitalCertificateValidator::class)->read($binary, $password);
        } catch (CertificateException $e) {
            if (! $allowLegacy) {
                throw $e;
            }
        }
        if (str_contains($password, "\n") || str_contains($password, "\r")) {
            throw new CertificateException('Reexporte o PFX: a senha não é compatível com o importador CLI.');
        }
        // Password on stdin, decrypted PEM on stdout. No private PEM file, shell or global provider change.
        $process = new Process(['openssl', 'pkcs12', '-legacy', '-in', $path, '-passin', 'stdin', '-nodes'], null, null, $password."\n", 20);
        try {
            $process->run();
            if (! $process->isSuccessful() || strlen($process->getOutput()) > 2097152) {
                throw new CertificateException('Falha na importação isolada. Verifique a senha ou reexporte o certificado.');
            }
            $pem = $process->getOutput();
            preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $certs);
            preg_match('/-----BEGIN (?:RSA |EC )?PRIVATE KEY-----.*?-----END (?:RSA |EC )?PRIVATE KEY-----/s', $pem, $key);
            foreach ($certs[0] ?? [] as $index => $certificate) {
                if (isset($key[0]) && @openssl_x509_check_private_key($certificate, $key[0])) {
                    $chain = $certs[0];
                    unset($chain[$index]);

                    return ['cert' => $certificate, 'pkey' => $key[0], 'extracerts' => array_values($chain)];
                }
            }
            throw new CertificateException('A importação não retornou certificado e chave privada correspondentes.');
        } catch (\Throwable) {
            throw new CertificateException('Não foi possível importar o certificado com compatibilidade isolada. Verifique a senha ou reexporte o PFX.');
        } finally {
            $process->clearOutput();
            $process->clearErrorOutput();
            $process->setInput(null);
            unset($pem, $binary, $key);
        }
    }
}
