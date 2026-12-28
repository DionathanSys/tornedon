<?php

namespace App\Services\Invoice;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Services\Fiscal\FiscalDecimal;
use App\Services\Fiscal\FiscalResolutionData;
use App\Services\Fiscal\NfseConfigService;
use App\Services\Fiscal\NfseRtcParameters;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/** Compatibility only: never calculates taxes, changes sources or chooses a representative service. */
final class InvoiceServiceCompatibilityService
{
    private const LABELS = [
        'service_code' => 'código fiscal do serviço', 'nbs' => 'NBS', 'cnae' => 'CNAE',
        'service_city_code' => 'município da prestação', 'location' => 'local sem município fiscal definido',
        'iss_rate' => 'alíquota ISS', 'iss_withheld' => 'retenção ISS', 'iss_exigibility' => 'exigibilidade ISS',
        'national_cst' => 'CST nacional', 'tax_regime' => 'regime tributário', 'iss_regime' => 'regime de apuração ISS',
        'rtc_regime' => 'regime IBS/CBS', 'activity_code' => 'atividade SN', 'cst' => 'CST IBS/CBS',
        'classification' => 'cClassTrib', 'operation_code' => 'cIndOp', 'personal_use' => 'uso pessoal',
        'ibs_rate' => 'alíquota IBS SN', 'ibs_state_rate' => 'alíquota IBS UF', 'ibs_city_rate' => 'alíquota IBS municipal',
        'cbs_rate' => 'alíquota CBS', 'treatment' => 'tratamento IBS/CBS',
        'category_iss_rate' => 'percentual ISS do enquadramento',
        'service_provided_at' => 'data da prestação', 'competence_at' => 'competência', 'nfse_policy' => 'política de bases/deslocamento NFS-e',
    ];

    public function ensureCompatible(Invoice $invoice, DateTimeInterface|string|null $date = null, ?string $nfseModel = null): array
    {
        // Re-read sources: a previously loaded relation must never bypass this guard.
        // Confirmation/generation already hold the invoice lock; source locks follow the same order.
        $orders = $invoice->serviceOrders()->orderBy('id')->lockForUpdate()
            ->with(['items' => fn ($query) => $query->orderBy('id')->lockForUpdate()])->get();
        if ($orders->isEmpty()) {
            return [];
        }
        foreach ($orders as $order) {
            if ((int) $order->company_id !== (int) $invoice->company_id || (int) $order->customer_id !== (int) $invoice->customer_id) {
                throw ValidationException::withMessages(['services' => 'Há uma OS vinculada de outra empresa ou cliente. Corrija o vínculo da fatura.']);
            }
        }
        $day = CarbonImmutable::parse($date ?? $invoice->invoice_date ?? today());
        $rtc = $day->toDateString() >= '2027-01-01' || $orders->contains(fn ($order) => $order->service_provided_at?->toDateString() >= '2027-01-01');
        $provided = $orders->first()->service_provided_at;
        $competence = $orders->first()->competence_at;
        if ($rtc) {
            $dateErrors = [];
            foreach ($orders as $order) {
                if (! $order->service_provided_at || ! $order->competence_at) {
                    $dateErrors['services.'.$order->id][] = 'OS '.$order->number.': informe data fiscal da prestação e competência na origem; não inferir da emissão/encerramento.';
                } elseif ($order->service_provided_at->toDateString() < '2027-01-01' || $order->service_provided_at->toDateString() > '2032-12-31'
                    || ! $order->service_provided_at->isSameDay($order->competence_at) || $order->service_provided_at->toDateString() > $day->toDateString()) {
                    $dateErrors['services.'.$order->id][] = 'OS '.$order->number.': datas fora do serviço ordinário RTC 2027–2032 (prestação/competência iguais, não posteriores à emissão). Revise o tratamento histórico/especial.';
                } elseif (! $provided?->isSameDay($order->service_provided_at)) {
                    $dateErrors['services.'.$order->id][] = 'OS '.$order->number.': data da prestação difere da primeira OS. Separe as OS em faturas distintas para uma única competência por NFS-e.';
                }
            }
            if ($dateErrors !== []) {
                throw ValidationException::withMessages($dateErrors);
            }
        }
        $model = $nfseModel ?? app(NfseConfigService::class)->resolveNfseModeloPadrao((int) $invoice->company_id)->value;
        $probe = new FiscalDocument(['company_id' => $invoice->company_id, 'customer_id' => $invoice->customer_id,
            'document_type' => 'nfse', 'issued_at' => $day, 'service_provided_at' => $rtc ? $provided : null, 'competence_at' => $rtc ? $competence : null]);
        $probe->setRelation('company', $invoice->company()->firstOrFail());
        $items = $orders->flatMap(fn ($order) => $order->items)->values();
        $data = new FiscalResolutionData($probe, $items);
        $distinct = $items->pluck('service_id')->unique()->count();
        $sources = [];
        $errors = [];
        foreach ($orders as $order) {
            if ((int) $order->company_id !== (int) $invoice->company_id || (int) $order->customer_id !== (int) $invoice->customer_id) {
                throw ValidationException::withMessages(['services' => 'Há uma OS vinculada de outra empresa ou cliente. Corrija o vínculo da fatura.']);
            }
            if ($order->items->isEmpty()) {
                $errors['services.'.$order->id][] = 'OS '.$order->number.': informe os itens de serviço na origem antes de confirmar.';
            }
            foreach ($order->items as $item) {
                $service = $data->services->get($item->service_id);
                $label = 'OS '.($order->number ?: $order->id).', item #'.$item->id;
                try {
                    if (! $service || ! $service->is_active) {
                        throw ValidationException::withMessages(['service' => 'Cadastro de serviço ausente, inativo ou de outra empresa.']);
                    }
                    $parameters = $this->parameters($order, $service, $data, $rtc, $rtc || $distinct > 1);
                    if ($rtc && ($parameters['signature']['nfse_policy']['nfse']['travel'] ?? null) !== 'service'
                        && FiscalDecimal::money((string) ($order->travel_value ?? '0')) !== '0.00') {
                        throw ValidationException::withMessages(['travel' => 'Deslocamento comercial exige tratamento fiscal explícito na regra; não omitir da NFS-e.']);
                    }
                    if ($model === 'municipal' && (string) ($probe->company->address['city_code'] ?? '') === NfseConfigService::PINHALZINHO_SC_IBGE_CODE
                        && ($parameters['signature']['service_city_code'] ?? NfseConfigService::PINHALZINHO_SC_IBGE_CODE) !== NfseConfigService::PINHALZINHO_SC_IBGE_CODE) {
                        throw ValidationException::withMessages(['service_city_code' => 'O contrato IPM atual não suporta substituir o município da prestação.']);
                    }
                    $sources[] = ['service_order_id' => $order->id, 'service_order_number' => $order->number,
                        'item_id' => $item->id, 'service_id' => $service->id, 'label' => $label.' ('.$service->name.')',
                        'signature' => $parameters['signature'], 'origin' => $parameters['origin']];
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $errors['services.'.$order->id.'.items.'.$item->id.'.'.$field] = array_map(
                            fn ($message) => $label.': '.$message.' Corrija o cadastro/origem antes de confirmar.', $messages);
                    }
                }
            }
        }
        if ($sources !== []) {
            $byOrder = [];
            foreach ($sources as $source) {
                $orderReference = $byOrder[$source['service_order_id']] ?? null;
                $reference = $orderReference && $orderReference['signature'] !== $source['signature'] ? $orderReference : $sources[0];
                $byOrder[$source['service_order_id']] ??= $source;
                $fields = [];
                foreach ($reference['signature'] as $field => $value) {
                    if ($source['signature'][$field] !== $value) {
                        $fields[] = self::LABELS[$field] ?? $field;
                    }
                }
                if ($fields !== []) {
                    $sameOrder = $source['service_order_id'] === $reference['service_order_id'];
                    $instruction = $sameOrder ? 'Corrija os itens na OS de origem antes de faturar.' : 'Separe essas OS em faturas distintas.';
                    $errors['services.'.$source['service_order_id'].'.items.'.$source['item_id'].'.compatibility'][] =
                        $source['label'].' incompatível com '.$reference['label'].': '.implode(', ', $fields).'. '.$instruction;
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['version' => 1, 'date' => $day->toDateString(), 'nfse_model' => $model,
            ...($rtc ? ['service_provided_at' => $provided->toDateString(), 'competence_at' => $competence->toDateString()] : []),
            'signature' => $sources[0]['signature'] ?? [], 'sources' => $sources];
    }

    public function ensureForDocument(FiscalDocument $document): void
    {
        if (! $document->invoice_id || $document->authorized_at || $document->isNfseAuthorized() || $document->isNfeAuthorized()) {
            return;
        }
        $invoice = $document->invoice()->where('company_id', $document->company_id)->first();
        if (! $invoice || (int) $invoice->customer_id !== (int) $document->customer_id) {
            throw ValidationException::withMessages(['services' => 'O documento não corresponde à empresa/cliente da fatura de origem.']);
        }
        $current = $this->ensureCompatible($invoice, $document->issued_at, $document->isNfse() ? $document->nfse_model : null);
        if (! $document->isNfse()) {
            return;
        }
        if ($current === []) {
            throw ValidationException::withMessages(['services' => 'As OS de origem da NFS-e não estão mais vinculadas à fatura. Revise a composição antes de emitir.']);
        }
        $items = $document->items()->get();
        if ($items->count() !== 1) {
            throw ValidationException::withMessages(['services' => 'A NFS-e da fatura deve manter o item único de consolidação das OS.']);
        }
        $saved = data_get($items->first()->fiscal_snapshot, 'service_compatibility');
        if (is_array($saved)) {
            $ids = fn ($memory) => collect($memory['sources'] ?? [])->map(fn ($source) => [$source['service_order_id'], $source['item_id'], $source['service_id']])->all();
            if (($saved['signature'] ?? null) !== $current['signature'] || $ids($saved) !== $ids($current)) {
                throw ValidationException::withMessages(['services' => 'Os parâmetros ou vínculos das OS mudaram após gerar a NFS-e. Corrija a origem e regenere o rascunho pela ação fiscal.']);
            }
        }
        $item = $items->first();
        $actual = [
            'service_code' => $this->code($item->municipal_tax_code, 6, false),
            'nbs' => $this->code($item->nbs_code, 9, true),
            'cnae' => $this->text($item->cnae_code),
            'iss_rate' => $item->iss_rate !== null ? bcadd((string) $item->iss_rate, '0', 4) : null,
            'iss_withheld' => $item->iss_withheld,
            'iss_exigibility' => $item->iss_exigibility,
            'service_city_code' => $this->text($item->fiscal_snapshot['service_city_code']
                ?? $document->company?->fiscalProfile?->default_service_city_code ?? $document->company?->address['city_code'] ?? null),
        ];
        foreach ($actual as $field => $value) {
            if ($current['signature'][$field] !== null && $value !== $current['signature'][$field]) {
                throw ValidationException::withMessages(['services' => 'O item consolidado da NFS-e diverge das OS em '.self::LABELS[$field].'. Corrija a origem e regenere o rascunho pela ação fiscal.']);
            }
        }
    }

    private function parameters(ServiceOrder $order, Service $service, FiscalResolutionData $data, bool $rtc, bool $requireKnown): array
    {
        $profile = $data->profile;
        $company = $data->document->company;
        $city = $this->text($order->service_city_code) ?? $this->text($profile?->default_service_city_code) ?? $this->text($company->address['city_code'] ?? null);
        $rate = $service->tax_rate ?? $profile?->getRawOriginal('iss_rate_default');
        $rtcParameters = null;
        if ($rtc) {
            $fiscalItem = new FiscalDocumentItem(['service_id' => $service->id]);
            $rtcParameters = app(NfseRtcParameters::class)->resolve($fiscalItem, $data);
            $rate = $rtcParameters['signature']['iss_rate'];
        }
        $signature = [
            'service_code' => $this->code($this->text($service->municipal_tax_code), 6, false),
            'nbs' => $this->code($this->text($service->nbs_code) ?? $this->text($profile?->default_nbs_code), 9, true),
            'cnae' => $this->text($service->cnae_code),
            'service_city_code' => $this->text($city),
            'location' => $this->text($city) ? null : $this->text($order->location),
            'iss_rate' => $this->rate($rate, 'iss_rate'),
            'iss_withheld' => $service->iss_withheld ?? $profile?->iss_withheld_default,
            'iss_exigibility' => $service->iss_exigibility?->value ?? ($rtc ? null : '1'),
            // O RTC usa o CST IBS/CBS da regra; o CST nacional legado não
            // deve invalidar a compatibilidade de documentos a partir de 2027.
            ...($rtc ? [] : ['national_cst' => $profile?->nfse_nacional_cst_default]),
            'tax_regime' => $profile?->tax_regime?->value,
            'iss_regime' => $profile?->nfse_nacional_regime_apuracao,
        ];
        if ($requireKnown) {
            foreach (['service_code', 'nbs', 'iss_rate', ...($rtc ? ['iss_exigibility', 'iss_withheld'] : [])] as $field) {
                if ($signature[$field] === null) {
                    throw ValidationException::withMessages([$field => 'Informe '.self::LABELS[$field].' no serviço ou no Perfil Fiscal.']);
                }
            }
        }
        $origin = [];
        if ($rtc) {
            if (! $profile || ! $data->period || $data->period->fiscal_profile_id !== $profile->id) {
                throw ValidationException::withMessages(['regime' => 'Configure o regime IBS/CBS vigente na data da fatura/documento.']);
            }
            if (! preg_match('/^[0-9]{7}$/D', (string) $city)) {
                throw ValidationException::withMessages(['service_city_code' => 'Informe o código IBGE do município fiscal da prestação na OS ou no Perfil Fiscal/empresa.']);
            }
            $signature['tax_regime'] = $data->period->tax_regime->value;
            $signature = array_replace($signature, $rtcParameters['signature']);
            $signature['service_provided_at'] = $order->service_provided_at->toDateString();
            $signature['competence_at'] = $order->competence_at->toDateString();
            $origin = $rtcParameters['origin'];
        }

        return ['signature' => $signature, 'origin' => $origin];
    }

    private function text(?string $value): ?string
    {
        return trim((string) $value) !== '' ? trim($value) : null;
    }

    private function rate(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! preg_match('/^[0-9]+(\.[0-9]{1,4})?$/D', (string) $value) || bccomp((string) $value, '100', 4) > 0) {
            throw ValidationException::withMessages([$field => 'Informe '.(self::LABELS[$field] ?? $field).' de 0 a 100 com até quatro casas.']);
        }

        return bcadd((string) $value, '0', 4);
    }

    private function code(?string $value, int $length, bool $left): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) > $length) {
            throw ValidationException::withMessages(['code' => 'Código fiscal excede o tamanho suportado; confira NBS e código do serviço.']);
        }

        return str_pad($digits, $length, '0', $left ? STR_PAD_LEFT : STR_PAD_RIGHT);
    }
}
