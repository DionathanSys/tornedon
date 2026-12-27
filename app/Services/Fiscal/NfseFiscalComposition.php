<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocumentItem;
use App\Models\Invoice;
use Illuminate\Validation\ValidationException;

/** Commercial composition only. Travel is already in reais; monetary item attributes are integer cents. */
final class NfseFiscalComposition
{
    public function invoice(Invoice $invoice): array
    {
        $orders = $invoice->serviceOrders()->with(['items' => fn ($query) => $query->orderBy('id')])->orderBy('id')->get();
        $gross = $discount = $travel = '0.00';
        $sources = [];
        foreach ($orders as $order) {
            if ((int) $order->company_id !== (int) $invoice->company_id || (int) $order->customer_id !== (int) $invoice->customer_id) {
                $this->fail('OS de outra empresa/cliente na composição NFS-e.');
            }
            $amount = FiscalDecimal::money((string) ($order->travel_value ?? '0'));
            $travel = bcadd($travel, $amount, 2);
            $lines = [];
            foreach ($order->items as $item) {
                $quantity = bcadd((string) $item->quantity, '0', 4);
                if (bccomp($quantity, '0', 4) <= 0) {
                    $this->fail('OS '.$order->number.', item '.$item->id.': quantidade deve ser positiva.');
                }
                $unit = FiscalDecimal::cents($item->getAttributes()['unit_price']);
                $lineGross = FiscalDecimal::money(bcmul($quantity, $unit, 8));
                $saleDiscount = FiscalDecimal::cents($item->getAttributes()['discount_amount'] ?? null);
                $invoiceDiscount = FiscalDecimal::cents($item->getAttributes()['invoice_discount_amount'] ?? null);
                $lineDiscount = bcadd($saleDiscount, $invoiceDiscount, 2);
                if (bccomp($lineDiscount, $lineGross, 2) > 0) {
                    $this->fail('Desconto excede o item da OS '.$order->number.'.');
                }
                $gross = bcadd($gross, $lineGross, 2);
                $discount = bcadd($discount, $lineDiscount, 2);
                $lines[] = ['item_id' => $item->id, 'service_id' => $item->service_id, 'quantity' => $quantity,
                    'unit_price' => $unit, 'gross' => $lineGross, 'sale_discount' => $saleDiscount, 'invoice_discount' => $invoiceDiscount];
            }
            $sources[] = ['service_order_id' => $order->id, 'number' => $order->number, 'travel' => $amount,
                'service_city_code' => $order->service_city_code, 'provided_at' => $order->service_provided_at?->toDateString(),
                'competence_at' => $order->competence_at?->toDateString(), 'items' => $lines];
        }
        $gross = bcadd($gross, $travel, 2);

        return ['gross' => $gross, 'discount' => $discount, 'travel' => $travel, 'net' => bcsub($gross, $discount, 2), 'sources' => $sources];
    }

    public function fiscalItem(FiscalDocumentItem $item): array
    {
        foreach (['freight_amount', 'insurance_amount', 'other_expenses_amount'] as $field) {
            if (FiscalDecimal::cents($item->getAttributes()[$field] ?? null) !== '0.00') {
                $this->fail('Frete/seguro/despesas avulsas na NFS-e exigem composição explícita de serviço, sem soma automática.');
            }
        }
        $gross = FiscalDecimal::cents($item->getAttributes()['total_price']);
        $discount = FiscalDecimal::cents($item->getAttributes()['discount_amount'] ?? null);
        $unit = FiscalDecimal::cents($item->getAttributes()['unit_price']);
        if (bccomp((string) $item->quantity, '0', 4) <= 0
            || FiscalDecimal::money(bcmul($unit, (string) $item->quantity, 8)) !== $gross || bccomp($discount, $gross, 2) > 0) {
            $this->fail('Quantidade, preço e desconto da NFS-e não conciliam.');
        }

        return ['gross' => $gross, 'discount' => $discount, 'net' => bcsub($gross, $discount, 2), 'travel' => '0.00', 'sources' => []];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['rtc' => $message]);
    }
}
