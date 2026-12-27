<?php

namespace App\Models\Concerns;

use App\Models\FiscalRevenueCategory;
use App\Services\Audit\AuditRecorder;
use App\Services\Fiscal\FiscalRevenueAssignmentValidator;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasFiscalRevenueAssignment
{
    public static function bootHasFiscalRevenueAssignment(): void
    {
        static::saving(function ($item) {
            if ($item->isDirty(['fiscal_revenue_category_id', 'fiscal_activity', 'ibs_cbs_classification_code', 'ibs_cbs_operation_code', 'is_custom_manufacturing', 'company_id'])) {
                app(FiscalRevenueAssignmentValidator::class)->validateItem($item);
            }
        });
        static::updated(function ($item) {
            $fields = ['fiscal_revenue_category_id', 'fiscal_activity', 'ibs_cbs_classification_code', 'ibs_cbs_operation_code'];
            if ($item->wasChanged($fields)) {
                app(AuditRecorder::class)->recordModelEvent($item, 'fiscal_revenue_assignment.updated', 'Enquadramento fiscal do item atualizado',
                    array_intersect_key($item->getRawOriginal(), array_flip($fields)),
                    array_intersect_key($item->attributesToArray(), array_flip($fields)), $item->updated_by);
            }
        });
    }

    public function fiscalRevenueCategory(): BelongsTo
    {
        return $this->belongsTo(FiscalRevenueCategory::class);
    }
}
