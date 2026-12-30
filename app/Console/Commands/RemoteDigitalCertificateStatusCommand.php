<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Fiscal\Certificates\DigitalCertificateRotation;
use App\Services\Fiscal\Certificates\IntegranotasCertificateClient;
use Illuminate\Console\Command;

class RemoteDigitalCertificateStatusCommand extends Command
{
    protected $signature = 'certificates:remote-status {--company= : ID obrigatório da empresa}';

    protected $description = 'Consulta somente a validade remota, sem enviar/substituir certificados';

    public function handle(DigitalCertificateRotation $rotation, IntegranotasCertificateClient $client): int
    {
        try {
            if (! $this->option('company')) {
                $this->error('Informe --company=ID.');

                return self::FAILURE;
            }
            $company = Company::findOrFail($this->option('company'));
            [$environment, $token] = $rotation->configuration($company);
            $metadata = $client->metadata($environment, $token);
            $this->info('Empresa '.$company->id.' — '.($environment === 1 ? 'Produção' : 'Homologação').' — validade remota: '.$metadata['valid_until']);
            $this->warn('A API não informa fingerprint; esta consulta não confirma igualdade com o certificado local.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Consulta remota não confirmada. Confira empresa, ambiente, token e disponibilidade.');

            return self::FAILURE;
        }
    }
}
