<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Services\Fiscal\Actions\PersistFiscalSnapshotAction;
use App\Services\Fiscal\Actions\ResolveFiscalContextAction;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class NfeRtcDocumentService
{
    public static function applies(FiscalDocument $document): bool
    {
        return $document->isNfe() && ($document->issued_at?->toDateString() >= '2027-01-01' || today()->toDateString() >= '2027-01-01');
    }

    /** Initial determination for manual drafts. Existing memories are never silently replaced on retry. */
    public function prepareMissingMemory(FiscalDocument $document): void
    {
        if (! self::applies($document)) {
            return;
        }
        DB::transaction(function () use ($document): void {
            $record = FiscalDocument::where('company_id', $document->company_id)->lockForUpdate()->findOrFail($document->id);
            if ($record->authorized_at || $record->confirmed || $record->canceled || $record->isNfeInProcessing() || $record->isNfeAuthorized()) {
                $this->fail('Documento fiscal finalizado/em processamento não pode ser recalculado.');
            }
            $this->validateDate($record);
            $items = $record->items()->lockForUpdate()->get();
            if ($items->contains(fn ($item) => data_get($item->fiscal_snapshot, 'metadata.rtc') !== null)) {
                return;
            }
            $resolver = app(ResolveFiscalContextAction::class);
            $decisions = $resolver->execute($record, $items->all());
            if ($resolver->hasError() || $decisions === []) {
                throw ValidationException::withMessages($resolver->getErrors() ?: ['rtc' => $resolver->getMessage()]);
            }
            $persist = app(PersistFiscalSnapshotAction::class);
            if (! $persist->execute($record, $decisions)) {
                $this->fail($persist->getMessage());
            }
        });
        $document->unsetRelation('items');
    }

    /** Read-only revalidation used by preflight, preview/builder and direct sends. */
    public function ensureReady(FiscalDocument $document): void
    {
        if (! self::applies($document)) {
            return;
        }
        $document->refresh();
        if ($document->authorized_at || $document->isNfeAuthorized()) {
            $this->fail('NF-e autorizada deve usar XML/payload armazenados, sem remontagem ou recálculo.');
        }
        $this->validateDate($document);
        $document->load(['company', 'customer.address', 'items.product', 'items.originItems.fiscalDocument', 'items.originItems.destinationLinks.returnDocument']);
        if ($document->items->isEmpty()) {
            $this->fail('Informe os itens da NF-e antes de validar a memória RTC.');
        }
        $data = new FiscalResolutionData($document, $document->items);
        foreach ($document->items as $item) {
            $memory = data_get($item->fiscal_snapshot, 'metadata.rtc');
            $prefix = 'Item '.$item->item_number.': ';
            if (! is_array($memory) || ($memory['version'] ?? 0) < 2 || ! isset($memory['inputs'], $memory['document_identity'])) {
                $this->fail($prefix.'memória fiscal ausente/antiga. Configure os parâmetros e regenere ou recalcule explicitamente o rascunho.');
            }
            if ($memory['company_id'] !== (int) $document->company_id || $memory['document_id'] !== $document->id || $memory['item_id'] !== $item->id
                || $memory['inputs'] !== self::itemInputs($item) || $memory['document_identity'] !== self::documentIdentity($document)
                || $item->cfop_code !== ($item->fiscal_snapshot['cfop'] ?? null)) {
                $this->fail($prefix.'dados/origens do documento alterados após o cálculo. Revise e regenere o rascunho, sem alterar os valores comerciais automaticamente.');
            }
            $expected = app(NfeRtcTaxAdapter::class)->taxData($memory);
            app(NfeRtcTaxAdapter::class)->validateGroup($expected['imposto']['ibs_cbs']);
            if ($this->canonical($item->tax_data) !== $this->canonical($expected)) {
                $this->fail($prefix.'tax_data diverge da memória calculada; não sobrepor impostos manualmente após determinar a operação.');
            }
            $calculationItem = clone $item;
            $calculationItem->tax_data = $memory['transition']['input_tax_data'];
            try {
                $fresh = app(FiscalDecisionService::class)->resolveRtcItem($calculationItem, $data)->metadata['rtc'];
            } catch (ValidationException $exception) {
                $this->fail($prefix.implode(' ', $exception->validator->errors()->all()));
            }
            if ($this->canonical($fresh) !== $this->canonical($memory)) {
                $changed = array_keys(array_filter($fresh, fn ($value, $key) => $this->canonical($value) !== $this->canonical($memory[$key] ?? null), ARRAY_FILTER_USE_BOTH));
                $this->fail($prefix.'regime, regra, enquadramento, alíquotas ou base mudaram após o cálculo ('.implode(', ', $changed).'). Revise e regenere o rascunho.');
            }
            if ((string) $document->tax_regime_used !== $memory['tax_regime']) {
                $this->fail($prefix.'regime gravado no cabeçalho não corresponde à vigência calculada.');
            }
            $this->validateCommercialSource($item, $data);
        }
        // Validate fiscal totalization before numbering, even when the caller bypasses the builder.
        $totals = $this->totals($document);
        $this->validatePayments($document, $totals['valor_total_rtc']);
    }

    public static function itemInputs(FiscalDocumentItem $item): array
    {
        $result = $item->only(['product_id', 'requisition_item_id', 'product_code', 'ncm_code', 'cest_code', 'product_origin', 'unit_of_measure', 'taxable_unit', 'included_in_total']);
        foreach (['quantity', 'taxable_quantity'] as $field) {
            $result[$field] = $item->{$field} !== null ? bcadd((string) $item->{$field}, '0', 4) : null;
        }
        foreach (['unit_price', 'taxable_unit_price', 'total_price', 'discount_amount', 'freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
            $result[$field] = FiscalDecimal::cents($item->getAttributes()[$field] ?? null);
        }

        return $result;
    }

    public static function documentIdentity(FiscalDocument $document): array
    {
        return ['company_id' => (int) $document->company_id, 'customer_id' => $document->customer_id,
            'issued_at' => $document->issued_at?->toDateString(), 'operation_type' => $document->operation_type?->value,
            'movement_at' => $document->movement_at?->toDateString(),
            'operation_nature' => $document->operation_nature?->value, 'issue_purpose' => $document->issue_purpose?->value];
    }

    /** Provider totals are nested under totais.icms / totais.ibs_cbs; highlights never change stored prices. */
    public function totals(FiscalDocument $document): array
    {
        $commercial = ['valor_produtos_total' => '0.00', 'valor_desconto_total' => '0.00', 'valor_frete_total' => '0.00',
            'valor_seguro_total' => '0.00', 'outras_despesas_valor_total' => '0.00', 'icms_base_calculo' => '0.00', 'icms_valor_total' => '0.00'];
        $rtc = [];
        $fiscalTotal = '0.00';
        foreach ($document->items as $item) {
            $memory = data_get($item->fiscal_snapshot, 'metadata.rtc');
            if (! is_array($memory)) {
                $this->fail('Item sem memória RTC para totalização.');
            }
            $values = self::itemInputs($item);
            if ($item->included_in_total === false) {
                $this->fail('Item RTC fora do total exige tratamento específico de totalização ainda não suportado.');
            }
            $quantity = (string) $item->quantity;
            if (bccomp($quantity, '0', 4) <= 0 || FiscalDecimal::money(bcmul($values['unit_price'], $quantity, 8)) !== $values['total_price']) {
                $this->fail('Quantidade/preço unitário e total comercial do item '.$item->item_number.' não conciliam. Corrija na origem.');
            }
            $operation = bcsub($values['total_price'], $values['discount_amount'], 2);
            foreach (['freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
                $operation = bcadd($operation, $values[$field], 2);
            }
            if (bccomp($operation, '0', 2) < 0) {
                $this->fail('Desconto excede o valor comercial do item.');
            }
            $policy = ($memory['parameters']['source'] ?? '') === 'original' ? $memory['original_parameters']['base_policy'] ?? [] : $memory['parameters']['base_policy'] ?? [];
            $mode = $policy['totalization'] ?? null;
            if (! in_array($mode, ['commercial', 'add_regular'], true)) {
                $this->fail('Confirme a política de totalização da NF-e na regra com o contador e recalcule o rascunho.');
            }
            $group = app(NfeRtcTaxAdapter::class)->group($memory);
            $add = '0.00';
            $fields = [];
            if (isset($group['simples_nacional'])) {
                if ($mode !== 'commercial') {
                    $this->fail('Destaques IBS/CBS no DAS não podem ser somados ao preço comercial.');
                }
                $fields = ['ibs_simples_nacional_total' => $group['simples_nacional']['valor_ibs'], 'cbs_simples_nacional_total' => $group['simples_nacional']['valor_cbs']];
            } elseif (isset($group['grupo_ibs_cbs'])) {
                $regular = $group['grupo_ibs_cbs'];
                $add = bcadd($regular['valor_total_ibs'], $regular['cbs']['valor'], 2);
                if ($mode !== 'add_regular' && bccomp($add, '0', 2) > 0) {
                    $this->fail('Tributação regular por fora exige política de totalização explícita; não somar ao preço automaticamente.');
                }
                if ($document->invoice_id && bccomp($add, '0', 2) > 0) {
                    $this->fail('O total RTC regular por fora excede a parcela comercial faturada. A conciliação do faturamento exige adequação própria; o financeiro não será aumentado automaticamente.');
                }
                $fields = ['estadual_ibs_valor_total' => $regular['ibs_estadual']['valor'], 'municipal_ibs_valor_total' => $regular['ibs_municipal']['valor'],
                    'ibs_valor_total' => $regular['valor_total_ibs'], 'cbs_valor_total' => $regular['cbs']['valor']];
            }
            foreach ($fields as $field => $amount) {
                $rtc[$field] = bcadd($rtc[$field] ?? '0.00', $amount, 2);
            }
            $fiscalTotal = bcadd($fiscalTotal, bcadd($operation, $add, 2), 2);
            foreach (['valor_produtos_total' => 'total_price', 'valor_desconto_total' => 'discount_amount', 'valor_frete_total' => 'freight_amount',
                'valor_seguro_total' => 'insurance_amount', 'outras_despesas_valor_total' => 'other_expenses_amount'] as $key => $field) {
                $commercial[$key] = bcadd($commercial[$key], $values[$field], 2);
            }
            foreach (['icms_base_calculo' => 'valor_base_calculo', 'icms_valor_total' => 'valor'] as $key => $field) {
                $amount = data_get($memory, 'transition.tax_data.imposto.icms.'.$field, '0.00');
                $commercial[$key] = bcadd($commercial[$key], (string) $amount, 2);
            }
        }
        $commercial['valor_total'] = bcadd(bcsub($commercial['valor_produtos_total'], $commercial['valor_desconto_total'], 2),
            bcadd(bcadd($commercial['valor_frete_total'], $commercial['valor_seguro_total'], 2), $commercial['outras_despesas_valor_total'], 2), 2);
        $result = ['icms' => $commercial, 'valor_total_rtc' => $fiscalTotal];
        if ($rtc !== []) {
            $result['ibs_cbs'] = $rtc;
        }
        foreach (Arr::dot($result) as $field => $amount) {
            if (! preg_match('/^[0-9]{1,13}\.[0-9]{2}$/D', $amount)) {
                $this->fail('Total fora do formato/limite monetário do contrato NF-e: '.$field.'.');
            }
        }

        return $result;
    }

    public function itemFiscalTotal(FiscalDocumentItem $item): string
    {
        $v = self::itemInputs($item);
        $total = bcadd(bcsub($v['total_price'], $v['discount_amount'], 2), bcadd(bcadd($v['freight_amount'], $v['insurance_amount'], 2), $v['other_expenses_amount'], 2), 2);
        $group = app(NfeRtcTaxAdapter::class)->group(data_get($item->fiscal_snapshot, 'metadata.rtc'));

        return isset($group['grupo_ibs_cbs']) ? bcadd($total, bcadd($group['grupo_ibs_cbs']['valor_total_ibs'], $group['grupo_ibs_cbs']['cbs']['valor'], 2), 2) : $total;
    }

    private function validateCommercialSource(FiscalDocumentItem $item, FiscalResolutionData $data): void
    {
        if (! $data->document->invoice_id) {
            return;
        }
        $origin = $data->origins->get($item->requisition_item_id);
        if (! $origin || $origin->requisition->invoice_id !== $data->document->invoice_id || $origin->product_id !== $item->product_id
            || bccomp((string) $origin->quantity, (string) $item->quantity, 4) !== 0 || $origin->unit_of_measure !== $item->unit_of_measure) {
            $this->fail('A NF-e da fatura deve preservar produto, quantidade, unidade e requisição de origem.');
        }
        $unit = FiscalDecimal::cents($origin->getAttributes()['unit_price']);
        $discount = bcadd(FiscalDecimal::cents($origin->getAttributes()['discount_amount'] ?? null), FiscalDecimal::cents($origin->getAttributes()['invoice_discount_amount'] ?? null), 2);
        if (FiscalDecimal::money(bcmul($unit, (string) $origin->quantity, 8)) !== FiscalDecimal::cents($item->getAttributes()['total_price'])
            || $discount !== FiscalDecimal::cents($item->getAttributes()['discount_amount'] ?? null)) {
            $this->fail('O total/desconto da linha fiscal diverge da requisição e do rateio da fatura.');
        }
    }

    private function validateDate(FiscalDocument $document): void
    {
        if (! $document->issued_at || $document->issued_at->toDateString() < '2027-01-01') {
            $this->fail('Rascunho anterior a 2027 não pode atravessar a transição usando a data atual silenciosamente. Revise a data de emissão e determine os tributos explicitamente.');
        }
        if ($document->movement_at && $document->movement_at->toDateString() < $document->issued_at->toDateString()) {
            $this->fail('A data de entrada/saída informada antecede a emissão. Revise as datas sem substituição silenciosa pelo relógio atual.');
        }
    }

    private function validatePayments(FiscalDocument $document, string $total): void
    {
        $forms = $document->payment_data['formas_pagamento'] ?? [];
        if (! is_array($forms) || $forms === []) {
            $this->fail('Informe as formas de pagamento da NF-e. Não presumir Outros/0,00 para uma nota RTC.');
        }
        $paid = '0.00';
        $withoutPayment = false;
        foreach ($forms as $form) {
            if (! preg_match('/^[0-9]{2}$/D', (string) ($form['meio_pagamento'] ?? ''))
                || ! isset($form['valor']) || ! preg_match('/^[0-9]{1,13}(\.[0-9]{1,2})?$/D', (string) $form['valor'])) {
                $this->fail('Informe meio e valor de cada forma de pagamento da NF-e em formato válido.');
            }
            $value = FiscalDecimal::money((string) $form['valor']);
            if ($form['meio_pagamento'] === '90') {
                $withoutPayment = true;
                if ($value !== '0.00' || count($forms) !== 1) {
                    $this->fail('Sem pagamento (90) exige valor zero e não pode ser combinado com outras formas.');
                }
            } else {
                $paid = bcadd($paid, $value, 2);
            }
        }
        if (! $withoutPayment && $paid !== $total) {
            $this->fail('As formas de pagamento não conciliam com o total fiscal RTC. Revise a nota sem alterar o financeiro automaticamente.');
        }
    }

    private function canonical(mixed $value): string
    {
        $sort = function ($data) use (&$sort) {
            if (! is_array($data)) {
                return $data;
            }
            if (! array_is_list($data)) {
                ksort($data);
            }

            return array_map($sort, $data);
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['rtc' => $message]);
    }
}
