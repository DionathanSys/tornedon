<?php

namespace App\Console\Commands;

use App\Services\Financial\Banking\BankSlipRecoveryService;
use Illuminate\Console\Command;

final class RecoverBankSlipsCommand extends Command
{
    protected $signature = 'bank-slips:recover {--limit= : Máximo de consultas por execução (1 a 1000)}';

    protected $description = 'Agenda consultas de boletos pendentes ou sem documentos, sem reemitir cobranças.';

    public function handle(BankSlipRecoveryService $recovery): int
    {
        $limit = $this->option('limit') ?? config('banking.recovery.batch_size', 100);
        if (filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]) === false) {
            $this->error('O limite deve ser um inteiro entre 1 e 1000.');

            return self::FAILURE;
        }
        $count = $recovery->dispatchDue((int) $limit);
        $this->info("Consultas de recuperação de boletos agendadas: {$count}");

        return self::SUCCESS;
    }
}
