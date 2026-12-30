<?php

namespace Tests\Support;

trait CreatesDigitalCertificates
{
    private array $certificateTestFiles = [];

    private function certificateFixture(string $document = '12345678000199', int $days = 365, bool $withDocument = true): array
    {
        $config = tempnam(sys_get_temp_dir(), 'a1_test_cfg_');
        $caPath = tempnam(sys_get_temp_dir(), 'a1_test_root_');
        $this->certificateTestFiles[] = $config;
        $this->certificateTestFiles[] = $caPath;
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n[leaf]\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=clientAuth\n".
            ($withDocument ? "subjectAltName=otherName:2.16.76.1.3.3;UTF8:{$document}\n" : ''));
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
        $caKey = openssl_pkey_new($options);
        $caCsr = openssl_csr_new(['commonName' => 'TEST ONLY ROOT'], $caKey, $options);
        $ca = openssl_csr_sign($caCsr, null, $caKey, 3650, $options + ['x509_extensions' => 'ca']);
        openssl_x509_export($ca, $caPem);
        file_put_contents($caPath, $caPem);
        $key = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'TEST HOLDER:'.$document], $key, $options);
        $cert = openssl_csr_sign($csr, $ca, $caKey, $days, $options + ['x509_extensions' => 'leaf']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        openssl_pkcs12_export($cert, $pfx, $key, 'test-password', ['extracerts' => [$caPem]]);
        config(['digital-certificates.ca_bundle' => $caPath]);

        return ['pfx' => $pfx, 'material' => ['cert' => $certPem, 'pkey' => $keyPem, 'extracerts' => [$caPem]]];
    }

    private function cleanCertificateFixtures(): void
    {
        foreach ($this->certificateTestFiles as $file) {
            @unlink($file);
        }
    }
}
