<?php

namespace App\Services\Fiscal\Sefaz;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

final class NfeXmlIdentity
{
    public const NAMESPACE = 'http://www.portalfiscal.inf.br/nfe';

    /** @return array{key:string, full:bool, xpath:DOMXPath, context:DOMElement, root:string} */
    public function parse(string $xml): array
    {
        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype !== null) {
            throw new InvalidArgumentException('XML inválido ou contendo DOCTYPE.');
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('nfe', self::NAMESPACE);
        $root = $dom->documentElement;
        if ($root?->namespaceURI !== self::NAMESPACE) {
            throw new InvalidArgumentException('Namespace de NF-e inválido.');
        }
        $name = $root->localName;
        if ($name === 'resNFe') {
            if ($xpath->query('/nfe:resNFe/nfe:chNFe')->length !== 1) {
                throw new InvalidArgumentException('O resumo deve conter exatamente uma chave de acesso.');
            }
            $key = trim($xpath->evaluate('string(/nfe:resNFe/nfe:chNFe)'));
            $context = $root;
        } elseif (in_array($name, ['nfeProc', 'procNFe', 'NFe'], true)) {
            $path = $name === 'NFe' ? '/nfe:NFe/nfe:infNFe' : "/nfe:{$name}/nfe:NFe/nfe:infNFe";
            $nodes = $xpath->query($path);
            if ($nodes->length !== 1) {
                throw new InvalidArgumentException('O XML deve conter exatamente uma infNFe.');
            }
            $context = $nodes->item(0);
            if (! $context instanceof DOMElement) {
                throw new InvalidArgumentException('infNFe inválida.');
            }
            if (preg_match('/^NFe([0-9]{44})$/D', $context->getAttribute('Id'), $matches) !== 1) {
                throw new InvalidArgumentException('Id da infNFe inválido.');
            }
            $key = $matches[1];
            if ($name !== 'NFe') {
                $protocols = $xpath->query("/nfe:{$name}/nfe:protNFe/nfe:infProt/nfe:chNFe");
                if ($protocols->length !== 1 || trim($protocols->item(0)->textContent) !== $key) {
                    throw new InvalidArgumentException('A chave do protocolo diverge do Id da infNFe ou está ausente.');
                }
            }
        } else {
            throw new InvalidArgumentException('Tipo de XML incompatível com a inbox de NF-e.');
        }
        if (preg_match('/^[0-9]{44}$/D', $key) !== 1) {
            throw new InvalidArgumentException('Chave de acesso inválida.');
        }

        return ['key' => $key, 'full' => $name !== 'resNFe', 'xpath' => $xpath, 'context' => $context, 'root' => $name];
    }
}
