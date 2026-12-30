<?php

namespace App\Services\Fiscal\Certificates;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DigitalCertificateStore
{
    public function stage(Company $company, #[\SensitiveParameter] array $material, array $metadata, array $attributes = []): CompanyDigitalCertificate
    {
        $this->requireSecureEndpoint();
        $uuid = (string) Str::uuid();
        $context = $company->id.':'.$uuid;
        $envelope = app(DigitalCertificateEncryption::class)->encrypt($material, $context);
        $path = 'digital-certificates/'.$company->id.'/'.$uuid.'.enc';
        $record = null;
        $databaseAttempted = false;
        try {
            if (! Storage::disk('r2')->put($path, $envelope['payload'], ['visibility' => 'private'])) {
                throw new CertificateException('Não foi possível gravar o certificado no R2.');
            }
            $copy = Storage::disk('r2')->get($path);
            if (! is_string($copy) || ! hash_equals($envelope['payload'], $copy)) {
                throw new CertificateException('A verificação do certificado no R2 falhou.');
            }
            app(DigitalCertificateEncryption::class)->decrypt($copy, $envelope['encrypted_data_key'], $envelope['key_version'], $context);
            $databaseAttempted = true;
            $record = DB::transaction(fn () => CompanyDigitalCertificate::create([
                ...$metadata, ...$attributes,
                'uuid' => $uuid, 'company_id' => $company->id,
                'storage_key' => $path, 'status' => 'pending',
                'encrypted_data_key' => $envelope['encrypted_data_key'],
                'key_version' => $envelope['key_version'],
            ]));
        } catch (\Throwable) {
            if (! $record && ! $databaseAttempted) {
                try {
                    Storage::disk('r2')->delete($path);
                } catch (\Throwable) {
                    // An orphan contains ciphertext only; UUID keys are never reused.
                }
            }
            throw new CertificateException('Falha ao preparar e verificar o certificado no R2. Nenhuma atualização remota foi iniciada.');
        }

        return $record;
    }

    public function load(Company $company, CompanyDigitalCertificate $record): array
    {
        $this->requireSecureEndpoint();
        if ((int) $record->company_id !== (int) $company->id ||
            $record->storage_key !== 'digital-certificates/'.$company->id.'/'.$record->uuid.'.enc') {
            throw new CertificateException('A referência do certificado não pertence à empresa.');
        }
        try {
            $payload = Storage::disk('r2')->get($record->storage_key);
            if (! is_string($payload) || strlen($payload) > 2097152) {
                throw new CertificateException('Certificado indisponível no R2.');
            }
            $material = app(DigitalCertificateEncryption::class)->decrypt($payload, $record->encrypted_data_key, $record->key_version, $company->id.':'.$record->uuid);
            $fingerprint = @openssl_x509_fingerprint($material['cert'] ?? '', 'sha256');
            if (! is_string($fingerprint) || ! hash_equals($record->fingerprint_sha256, strtolower($fingerprint)) ||
                ! @openssl_x509_check_private_key($material['cert'], $material['pkey'] ?? '')) {
                throw new CertificateException('Certificado com integridade inválida.');
            }

            return $material;
        } catch (\Throwable) {
            throw new CertificateException('Não foi possível recuperar e validar o certificado no R2.');
        }
    }

    public function activate(Company $company, CompanyDigitalCertificate $record, bool $synced): void
    {
        DB::transaction(function () use ($company, $record, $synced): void {
            $locked = Company::query()->lockForUpdate()->findOrFail($company->id);
            abort_unless((int) $record->company_id === (int) $locked->id, 403);
            if ($locked->active_digital_certificate_id && $locked->active_digital_certificate_id !== $record->id) {
                CompanyDigitalCertificate::where('company_id', $company->id)->whereKey($locked->active_digital_certificate_id)->update(['status' => 'replaced']);
            }
            $record->update([
                'status' => 'active', 'activated_at' => now(),
                'integranotas_synced_at' => $synced ? now() : null,
            ]);
            $locked->forceFill(['active_digital_certificate_id' => $record->id])->save();
            $this->audit($record, $synced ? 'activated_synced' : 'migrated');
        });
    }

    public function audit(CompanyDigitalCertificate $record, string $event): void
    {
        DB::table('digital_certificate_events')->insert([
            'company_id' => $record->company_id, 'certificate_id' => $record->id,
            'user_id' => auth()->id(), 'event' => $event,
            'ip' => app()->runningInConsole() ? null : request()->ip(), 'created_at' => now(),
        ]);
    }

    private function requireSecureEndpoint(): void
    {
        if (! str_starts_with((string) config('filesystems.disks.r2.endpoint'), 'https://')) {
            throw new CertificateException('Configure um endpoint HTTPS para o disco R2.');
        }
    }
}
