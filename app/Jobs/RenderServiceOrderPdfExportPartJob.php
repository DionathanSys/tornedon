<?php

namespace App\Jobs;

use App\Services\ServiceOrder\ServiceOrderPdfExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RenderServiceOrderPdfExportPartJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $exportId, public readonly int $part)
    {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function handle(ServiceOrderPdfExportService $service): void
    {
        $service->renderPart($this->exportId, $this->part);
    }

    public function failed(?Throwable $exception): void
    {
        app(ServiceOrderPdfExportService::class)->fail($this->exportId);
    }
}
