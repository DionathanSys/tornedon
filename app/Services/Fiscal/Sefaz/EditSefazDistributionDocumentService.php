<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\FiscalDocument;
use App\Models\SefazDistributionDocument;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EditSefazDistributionDocumentService
{
    public function update(SefazDistributionDocument $document, array $data, User $actor): SefazDistributionDocument
    {
        abort_unless($actor->isActive() && $actor->isSuperAdmin() && $actor->canAccessTenant($document->company), 403);

        return DB::transaction(function () use ($document, $data, $actor) {
            $locked = SefazDistributionDocument::query()->where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            $data = Validator::make($data, [
                'document_key' => ['required', 'regex:/^[0-9]{44}$/D', Rule::unique('sefaz_distribution_documents')->where('company_id', $locked->company_id)->ignore($locked->id)],
                'document_number' => ['nullable', 'string', 'max:20'],
                'document_series' => ['nullable', 'string', 'max:3'],
                'issuer_name' => ['nullable', 'string', 'max:255'],
                'total_amount' => ['nullable', 'numeric', 'min:0'],
                'issued_at' => ['nullable', 'date'],
                'reason' => ['required', 'string', 'min:10', 'max:2000'],
            ])->validate();
            $xml = app(SefazDfeStorageService::class)->read($locked->full_xml_path ?: $locked->summary_xml_path);
            if ($xml && (new NfeXmlIdentity)->parse($xml)['key'] !== $data['document_key']) {
                throw ValidationException::withMessages(['document_key' => 'A chave deve corresponder ao XML preservado. Utilize a reconciliação para registros conflitantes.']);
            }
            if ($locked->fiscal_document_id && ! FiscalDocument::query()->where('company_id', $locked->company_id)->whereKey($locked->fiscal_document_id)->where('document_key', $data['document_key'])->exists()) {
                throw ValidationException::withMessages(['document_key' => 'A chave diverge da nota de entrada vinculada.']);
            }
            $audit = app(AuditRecorder::class);
            $before = $audit->snapshot($locked);
            $locked->fill(Arr::except($data, ['reason']));
            $locked->last_action = 'super_admin_edited';
            $locked->last_action_at = now();
            $locked->save();
            $audit->recordModelEvent($locked, 'sefaz_distribution.manually_edited', 'DF-e editado por superadministrador', $before, $audit->snapshot($locked), $actor->id, metadata: ['reason' => $data['reason']]);

            return $locked;
        });
    }
}
