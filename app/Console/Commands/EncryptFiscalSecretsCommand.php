<?php

namespace App\Console\Commands;

use App\Models\CompanyPreference;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class EncryptFiscalSecretsCommand extends Command
{
    protected $signature = 'certificates:encrypt-fiscal-secrets {--dry-run}';

    protected $description = 'Criptografa tokens/segredo webhook existentes e invalida suas entradas antigas no cache';

    public function handle(): int
    {
        $failed = false;
        foreach (CompanyPreference::whereIn('key', CompanyPreference::FISCAL_SECRET_KEYS)->get(['id']) as $candidate) {
            try {
                DB::transaction(function () use ($candidate): void {
                    $preference = CompanyPreference::lockForUpdate()->findOrFail($candidate->id);
                    $raw = json_decode($preference->getRawOriginal('value'), true);
                    $value = $preference->value;
                    $encrypted = is_array($raw) && isset($raw['__fiscal_secret_v1']);
                    if (! $this->option('dry-run')) {
                        if (! $encrypted) {
                            $preference->value = $value;
                            $preference->save();
                        }
                        Cache::forget('company_preference_'.$preference->company_id.'_'.$preference->key);
                    }
                    $this->info('Empresa '.$preference->company_id.' — '.$preference->key.': '.($encrypted ? 'CRIPTOGRAFADO' : ($this->option('dry-run') ? 'APTO' : 'PROTEGIDO')));
                });
            } catch (\Throwable) {
                $failed = true;
                $this->error('Falha na preferência '.$candidate->id.'; confira a APP_KEY sem alterar seu valor.');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
