<?php

namespace App\Services\Fiscal\Certificates;

/** Minimal bounded DER traversal: read CNPJ only from SAN otherName OID 2.16.76.1.3.3. */
class CertificateDocument
{
    public function cnpj(string $pem): ?string
    {
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem), true);
        if (! is_string($der) || $der === '' || ! str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
            return null;
        }
        try {
            $certificate = $this->first($der, 0x30);
            $tbs = $this->first($certificate[1], 0x30);
            foreach ($this->nodes($tbs[1]) as [$tag, $value]) {
                if ($tag !== 0xA3) {
                    continue;
                }
                $extensions = $this->first($value, 0x30);
                foreach ($this->nodes($extensions[1]) as $extension) {
                    $fields = $this->nodes($extension[1]);
                    if (($fields[0] ?? null) !== [6, "\x55\x1d\x11"]) {
                        continue;
                    }
                    $octet = end($fields);
                    if ($octet[0] !== 4) {
                        continue;
                    }
                    $names = $this->first($octet[1], 0x30);
                    $documents = [];
                    foreach ($this->nodes($names[1]) as [$nameTag, $name]) {
                        if ($nameTag !== 0xA0) {
                            continue;
                        }
                        $other = $this->nodes($name);
                        if (($other[0] ?? null) !== [6, "\x60\x4c\x01\x03\x03"] || ($other[1][0] ?? null) !== 0xA0) {
                            continue;
                        }
                        $text = $this->nodes($other[1][1]);
                        if (count($text) === 1 && in_array($text[0][0], [4, 12, 19, 22], true) && preg_match('/^\d{14}$/D', $text[0][1])) {
                            $documents[] = $text[0][1];
                        }
                    }
                    $documents = array_unique($documents);

                    return count($documents) === 1 ? reset($documents) : null;
                }
            }
        } catch (CertificateException) {
            return null;
        }

        return null;
    }

    private function first(string $der, int $tag): array
    {
        $nodes = $this->nodes($der);
        if (! isset($nodes[0]) || $nodes[0][0] !== $tag) {
            throw new CertificateException('Estrutura DER inválida.');
        }

        return $nodes[0];
    }

    private function nodes(string $der): array
    {
        $nodes = [];
        $size = strlen($der);
        for ($pos = 0; $pos < $size;) {
            if ($pos + 2 > $size) {
                throw new CertificateException('DER inválido.');
            }
            $tag = ord($der[$pos++]);
            $length = ord($der[$pos++]);
            if ($length & 0x80) {
                $bytes = $length & 0x7F;
                if ($bytes === 0 || $bytes > 4 || $pos + $bytes > $size) {
                    throw new CertificateException('DER inválido.');
                }
                $length = 0;
                for ($i = 0; $i < $bytes; $i++) {
                    $length = ($length << 8) | ord($der[$pos++]);
                }
            }
            if ($length > $size - $pos) {
                throw new CertificateException('DER inválido.');
            }
            $nodes[] = [$tag, substr($der, $pos, $length)];
            $pos += $length;
        }

        return $nodes;
    }
}
