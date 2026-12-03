<?php

namespace App\Console\Commands;

use App\Models\ServiceOrderPdfExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PruneExpiredServiceOrderPdfExportsCommand extends Command
{
    protected $signature = 'service-order-pdf-exports:prune-expired';

    protected $description = 'Remove ZIPs expirados e arquivos temporários de exportações de ordens de serviço.';

    public function handle(): int
    {
        if (! Schema::hasTable('service_order_pdf_exports')) {
            return self::SUCCESS;
        }

        ServiceOrderPdfExport::query()
            ->where(function ($query): void {
                $query->where('status', 'completed')->where('download_expires_at', '<=', now());
            })
            ->orWhere(function ($query): void {
                $query->whereIn('status', ['pending', 'processing', 'failed'])->where('updated_at', '<=', now()->subDay());
            })
            ->chunkById(100, function ($exports): void {
                foreach ($exports as $export) {
                    Storage::disk('local')->deleteDirectory($export->directory());
                    $export->update(['status' => 'expired', 'zip_path' => null]);
                }
            });

        return self::SUCCESS;
    }
}
