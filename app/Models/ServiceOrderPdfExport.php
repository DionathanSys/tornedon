<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceOrderPdfExport extends Model
{
    protected $fillable = [
        'company_id', 'user_id', 'status', 'order_ids', 'orders_per_pdf',
        'include_service_photos', 'total_parts', 'zip_path',
        'download_expires_at', 'error_message', 'finished_at',
    ];

    protected $casts = [
        'order_ids' => 'array',
        'orders_per_pdf' => 'integer',
        'include_service_photos' => 'boolean',
        'total_parts' => 'integer',
        'download_expires_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function directory(): string
    {
        return "private/service-order-pdf-exports/{$this->id}";
    }

    public function partPath(int $part): string
    {
        return $this->directory().'/parts/'.sprintf('ordens-servico-%03d.pdf', $part + 1);
    }

    public function isProcessing(): bool
    {
        return in_array($this->status, ['pending', 'processing'], true);
    }

    public function isDownloadAvailable(): bool
    {
        return $this->status === 'completed'
            && filled($this->zip_path)
            && $this->download_expires_at?->isFuture();
    }
}
