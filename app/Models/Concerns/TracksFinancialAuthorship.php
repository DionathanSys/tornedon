<?php

namespace App\Models\Concerns;

use App\Models\AccountPayableInstallmentPayment;
use App\Models\AccountReceivableInstallmentPayment;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/** @mixin Model */
trait TracksFinancialAuthorship
{
    protected bool $financialActorAssigned = false;

    public function setAttribute($key, $value)
    {
        if ($key === 'updated_by') {
            $this->financialActorAssigned = true;
        }

        return parent::setAttribute($key, $value);
    }

    public static function bootTracksFinancialAuthorship(): void
    {
        static::creating(function ($record): void {
            $record->created_by = $record->created_by ?: Auth::id();
            $record->updated_by = $record->created_by;
            $name = $record->created_by ? User::find($record->created_by)?->name : 'Sistema';
            $record->created_by_name = $name;
            $record->updated_by_name = $name;
        });

        static::updating(function ($record): void {
            if (! $record->isDirty()) {
                return;
            }

            // Never rewrite the original creator when editing a financial record.
            $record->created_by = $record->getRawOriginal('created_by');
            $record->created_by_name = $record->getRawOriginal('created_by_name');
            $actor = Auth::id() ?? ($record->financialActorAssigned ? $record->updated_by : null);
            $record->updated_by = $actor;
            $record->updated_by_name = $actor ? User::find($actor)?->name : 'Sistema';
        });

        foreach (['created', 'updated', 'deleted'] as $event) {
            static::$event(function ($record) use ($event): void {
                $audit = app(AuditRecorder::class);
                // Use persisted attributes only: financial accessors can run queries.
                $fields = array_keys($record->getAttributes());
                $before = $event === 'created' ? null : $audit->snapshot(
                    $record->newInstance()->setRawAttributes($record->getRawOriginal())->setAppends([]), $fields,
                );
                $after = $event === 'deleted' ? null : $audit->snapshot((clone $record)->setAppends([]), $fields);

                $audit->recordModelEvent(
                    $record,
                    'financial_record.'.$event,
                    match ($event) {
                        'created' => 'Registro financeiro criado',
                        'updated' => 'Registro financeiro atualizado',
                        default => 'Registro financeiro excluído',
                    },
                    $before,
                    $after,
                    $event === 'created' ? $record->created_by : ($event === 'deleted' ? Auth::id() : $record->updated_by),
                    metadata: $record->financialHistoryMetadata(),
                );
            });
        }

        static::saved(function ($record): void {
            $record->financialActorAssigned = false;
        });
    }

    public function financialHistoryMetadata(): array
    {
        $metadata = [];
        foreach (['account_payable_id', 'account_receivable_id', 'account_payable_installment_id', 'account_receivable_installment_id'] as $key) {
            if ($this->getAttribute($key)) {
                $metadata[$key] = $this->getAttribute($key);
            }
        }

        // Do not cache installment here: settlement can still change its competence/totals.
        if ($this instanceof AccountPayableInstallmentPayment) {
            $metadata['account_payable_id'] = $this->installment()->value('account_payable_id');
        } elseif ($this instanceof AccountReceivableInstallmentPayment) {
            $metadata['account_receivable_id'] = $this->installment()->value('account_receivable_id');
        }

        return $metadata;
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
