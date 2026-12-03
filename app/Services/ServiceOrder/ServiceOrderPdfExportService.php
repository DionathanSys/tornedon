<?php

namespace App\Services\ServiceOrder;

use App\Jobs\FinalizeServiceOrderPdfExportJob;
use App\Jobs\RenderServiceOrderPdfExportPartJob;
use App\Models\Company;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderPdfExport;
use App\Models\User;
use App\Services\Access\CompanyAuthorization;
use App\Services\ServiceOrder\Support\ServiceOrderPdfDataFormatter;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;
use ZipArchive;

class ServiceOrderPdfExportService
{
    public function create(int $companyId, int $userId, array $orderIds, int $ordersPerPdf = 25, bool $includeServicePhotos = false): ServiceOrderPdfExport
    {
        Validator::make([
            'order_ids' => $orderIds,
            'orders_per_pdf' => $ordersPerPdf,
        ], [
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['required', 'integer', 'distinct'],
            'orders_per_pdf' => ['required', 'integer', 'min:1', 'max:25'],
        ])->validate();

        abort_unless($this->authorizedQuery($companyId, $userId)->whereIn('id', $orderIds)->count() === count($orderIds), 403);

        $export = ServiceOrderPdfExport::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'status' => 'pending',
            'order_ids' => array_values($orderIds),
            'orders_per_pdf' => $ordersPerPdf,
            'include_service_photos' => $includeServicePhotos,
            'total_parts' => (int) ceil(count($orderIds) / $ordersPerPdf),
        ]);

        $jobs = [];
        for ($part = 0; $part < $export->total_parts; $part++) {
            $jobs[] = new RenderServiceOrderPdfExportPartJob($export->id, $part);
        }
        $jobs[] = new FinalizeServiceOrderPdfExportJob($export->id);

        try {
            Bus::chain($jobs)->onQueue('default')->dispatch();
        } catch (Throwable $exception) {
            $this->fail($export->id);
            throw $exception;
        }

        return $export;
    }

    public function authorizedQuery(int $companyId, int $userId): Builder
    {
        $user = User::query()->findOrFail($userId);
        $company = Company::query()->findOrFail($companyId);
        $access = app(CompanyAuthorization::class);
        abort_unless($user->isActive() && $company->is_active && $access->membership($user, $company), 403);

        $query = ServiceOrder::query()->where('company_id', $companyId);
        if ($access->isManaged($user, $company)) {
            $access->scopeQuery($query, $user, $company, 'service_orders.view');
            $access->scopeQuery($query, $user, $company, 'service_orders.export');
        }

        return $query;
    }

    public function renderPart(int $exportId, int $part): void
    {
        $export = ServiceOrderPdfExport::query()->find($exportId);
        if (! $export?->isProcessing()) {
            return;
        }

        throw_unless($part >= 0 && $part < $export->total_parts, RuntimeException::class, 'Parte de exportação inválida.');
        $ids = array_slice($export->order_ids, $part * $export->orders_per_pdf, $export->orders_per_pdf);
        $orders = $this->authorizedQuery($export->company_id, $export->user_id)
            ->whereIn('id', $ids)
            ->with(['customer', 'company', 'equipment.owner', 'technician', 'supervisor', 'salesperson', 'items.service', 'requisition.items.product'])
            ->get()->keyBy('id');
        abort_unless($orders->count() === count($ids), 403);
        $export->update(['status' => 'processing']);
        $formatter = app(ServiceOrderPdfDataFormatter::class);
        $documents = [];

        try {
            foreach ($ids as $id) {
                $order = $orders->get($id);
                $documents[] = ['record' => $order, 'pdfData' => $formatter->format($order, $export->include_service_photos)];
            }

            // PDF's built-in Helvetica avoids embedding the large DejaVu font tables per part.
            $pdf = Pdf::loadView('pdf.service-order-batch', ['documents' => $documents, 'useCoreFonts' => true])->setPaper('a4');
            $contents = $pdf->output();
            throw_unless(str_starts_with($contents, '%PDF-'), RuntimeException::class, 'PDF inválido na exportação.');
            throw_unless(Storage::disk('local')->put($export->partPath($part), $contents), RuntimeException::class, 'Não foi possível salvar o PDF.');
        } finally {
            // Release Dompdf's cyclic layout tree before the next job runs in this worker.
            unset($pdf, $contents, $documents, $orders, $order, $formatter);
            gc_collect_cycles();
        }
    }

    public function finalize(int $exportId): void
    {
        $export = ServiceOrderPdfExport::query()->find($exportId);
        if (! $export?->isProcessing()) {
            return;
        }

        abort_unless($this->authorizedQuery($export->company_id, $export->user_id)->whereIn('id', $export->order_ids)->count() === count($export->order_ids), 403);
        $disk = Storage::disk('local');
        $zipPath = $export->directory().'/ordens-servico-detalhadas.zip';
        $disk->makeDirectory($export->directory());
        $zip = new ZipArchive;
        throw_unless($zip->open($disk->path($zipPath), ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, RuntimeException::class, 'Não foi possível criar o ZIP.');

        try {
            for ($part = 0; $part < $export->total_parts; $part++) {
                $path = $export->partPath($part);
                throw_unless($disk->exists($path), RuntimeException::class, 'PDF ausente na exportação.');
                throw_unless($zip->addFile($disk->path($path), basename($path)), RuntimeException::class, 'Não foi possível adicionar o PDF ao ZIP.');
            }
        } catch (Throwable $exception) {
            $zip->close();
            throw $exception;
        }
        throw_unless($zip->close(), RuntimeException::class, 'Não foi possível concluir o ZIP.');

        $export->update([
            'status' => 'completed',
            'zip_path' => $zipPath,
            'download_expires_at' => now()->addDay(),
            'finished_at' => now(),
        ]);
        $disk->deleteDirectory($export->directory().'/parts');

        Notification::make()
            ->title('PDFs das ordens de serviço disponíveis')
            ->body(count($export->order_ids)." ordens em {$export->total_parts} PDF(s). O download expira em 24 horas.")
            ->success()
            ->actions([
                Action::make('download_service_order_pdf_zip')->label('Baixar ZIP')
                    ->url(URL::temporarySignedRoute('service-order-pdf-exports.download', $export->download_expires_at, ['export' => $export->id]), shouldOpenInNewTab: true),
            ])
            ->sendToDatabase($export->user);
    }

    public function fail(int $exportId): void
    {
        $updated = ServiceOrderPdfExport::query()->whereKey($exportId)->whereIn('status', ['pending', 'processing'])->update([
            'status' => 'failed',
            'error_message' => 'Não foi possível concluir a exportação. Tente novamente com menos ordens por PDF.',
            'finished_at' => now(),
        ]);
        if (! $updated) {
            return;
        }

        $export = ServiceOrderPdfExport::query()->find($exportId);
        Storage::disk('local')->deleteDirectory($export->directory());
        if ($export->user) {
            Notification::make()->title('Falha na exportação das ordens de serviço')
                ->body($export->error_message)->danger()->sendToDatabase($export->user);
        }
    }
}
