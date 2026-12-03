<?php

namespace App\Http\Controllers;

use App\Models\ServiceOrderPdfExport;
use App\Services\ServiceOrder\ServiceOrderPdfExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ServiceOrderPdfExportDownloadController extends Controller
{
    public function __invoke(Request $request, ServiceOrderPdfExport $export, ServiceOrderPdfExportService $service): StreamedResponse
    {
        abort_unless((int) $request->user()->id === (int) $export->user_id, 403);
        abort_unless($export->isDownloadAvailable(), 410);
        abort_unless($service->authorizedQuery($export->company_id, $export->user_id)->whereIn('id', $export->order_ids)->count() === count($export->order_ids), 403);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($export->zip_path), 404);

        return $disk->download($export->zip_path, 'ordens-servico-detalhadas-'.$export->id.'.zip', ['Content-Type' => 'application/zip']);
    }
}
