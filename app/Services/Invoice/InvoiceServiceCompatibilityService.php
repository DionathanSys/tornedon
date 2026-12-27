<?php

namespace App\Services\Invoice;

use App\Enum\Tax\IbsCbsRegime;
use App\Enum\Tax\TaxRegime;
use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Models\Service;
use App\Models\ServiceOrder;
use App\Services\Fiscal\FiscalResolutionData;
use App\Services\Fiscal\FiscalRevenueCategoryResolver;
use App\Services\Fiscal\IbsCbsCatalog;
use App\Services\Fiscal\NfseConfigService;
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
        $day = CarbonImmutable::parse($date ?? $invoice->invoice_date ?? today());
        $rtc = $day->toDateString() >= '2027-01-01';
        $model = $nfseModel ?? app(NfseConfigService::class)->resolveNfseModeloPadrao((int) $invoice->company_id)->value;
        $probe = new FiscalDocument(['company_id' => $invoice->company_id, 'document_type' => 'nfse', 'issued_at' => $day]);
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
        $signature = [
            'service_code' => $this->code($this->text($service->municipal_tax_code) ?? $this->text($profile?->default_municipal_tax_code) ?? $this->text($profile?->default_service_code), 6, false),
            'nbs' => $this->code($this->text($service->nbs_code) ?? $this->text($profile?->default_nbs_code), 9, true),
            'cnae' => $this->text($service->cnae_code) ?? $this->text($profile?->service_cnae_code),
            'service_city_code' => $this->text($city),
            'location' => $this->text($city) ? null : $this->text($order->location),
            'iss_rate' => $this->rate($rate, 'iss_rate'),
            'iss_withheld' => $service->iss_withheld ?? $profile?->iss_withheld_default,
            'iss_exigibility' => $service->iss_exigibility?->value ?? ($rtc ? null : '1'),
            'national_cst' => $profile?->nfse_nacional_cst_default,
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
            $assignment = app(FiscalRevenueCategoryResolver::class)->resolve($company, $service, null, $data->document->issued_at, $data);
            $classification = $assignment['classification'];
            if ($classification === null || ! preg_match('/^[0-9]{6}$/D', (string) $service->ibs_cbs_operation_code) || $service->ibs_cbs_personal_use === null) {
                throw ValidationException::withMessages(['rtc' => 'Informe cClassTrib, cIndOp e indicador de uso pessoal do serviço. A regra de serviço ainda não fornece padrões verificados.']);
            }
            $entry = app(IbsCbsCatalog::class)->entries()[$classification];
            $period = $data->period;
            if ($period->tax_regime === TaxRegime::SIMPLES_NACIONAL && $entry['tpRBSN'] === 9) {
                throw ValidationException::withMessages(['classification' => 'Classificação incompatível com o Simples Nacional.']);
            }
            $none = in_array($entry['cst'], ['400', '410'], true);
            if (! $none && $classification !== '000001') {
                throw ValidationException::withMessages(['treatment' => 'Tratamento especial sem parâmetros verificáveis para comparar IBS/CBS dos serviços.']);
            }
            $category = $assignment['category'];
            $activity = $this->text($category->simples_activity_code);
            if ($period->tax_regime === TaxRegime::SIMPLES_NACIONAL && ! $none && ! preg_match('/^[0-9]{1,4}$/D', (string) $activity)) {
                throw ValidationException::withMessages(['activity_code' => 'Informe o código de atividade SN no enquadramento do serviço.']);
            }
            $signature['tax_regime'] = $period->tax_regime->value;
            $signature += ['rtc_regime' => $period->ibs_cbs_regime->value, 'activity_code' => $activity,
                'cst' => $entry['cst'], 'classification' => $classification, 'operation_code' => $service->ibs_cbs_operation_code,
                'personal_use' => $service->ibs_cbs_personal_use, 'treatment' => $none ? 'not_applicable' : 'integral'];
            $effective = $none ? null : $data->rates->first(fn ($row) => $row->fiscal_revenue_category_id === $category->id
                && $row->valid_from->toDateString() <= $data->document->issued_at->toDateString()
                && (! $row->valid_until || $row->valid_until->toDateString() >= $data->document->issued_at->toDateString()));
            $required = $period->ibs_cbs_regime === IbsCbsRegime::SIMPLES_DAS ? ['ibs_rate', 'cbs_rate'] : ['ibs_state_rate', 'ibs_city_rate', 'cbs_rate'];
            foreach (['ibs_rate', 'ibs_state_rate', 'ibs_city_rate', 'cbs_rate'] as $field) {
                $value = ! $none && in_array($field, $required, true) ? $effective?->{$field} : null;
                if (! $none && in_array($field, $required, true) && $value === null) {
                    throw ValidationException::withMessages(['rates' => 'Informe '.self::LABELS[$field].' vigente no enquadramento. Ausência não equivale a zero.']);
                }
                $signature[$field] = $this->rate($value, $field);
            }
            $signature['category_iss_rate'] = $this->rate($effective?->iss_rate, 'category_iss_rate');
            $origin = ['category_id' => $category->id, 'category_source' => $assignment['source'], 'rate_id' => $effective?->id, 'regime_period_id' => $period->id];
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
