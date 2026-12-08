<?php

namespace App\Support\Audit;

use App\Models\AuditEntry;
use Carbon\Carbon;
use Illuminate\Support\Str;

final class FinancialHistoryPresentation
{
    public static function changes(AuditEntry $entry): array
    {
        $diff = $entry->diff ?? AuditLog::diff($entry->before ?? [], $entry->after ?? []);

        return collect($diff)->map(fn (array $change, string $field): array => [
            'field' => $field,
            'label' => self::label($field),
            'before' => self::value($field, $change['before'] ?? null),
            'after' => self::value($field, $change['after'] ?? null),
        ])->values()->all();
    }

    private static function label(string $field): string
    {
        return [
            'amount' => 'Valor', 'paid_amount' => 'Valor pago', 'due_amount' => 'Valor devido',
            'received_amount' => 'Valor recebido', 'returned_amount' => 'Valor estornado',
            'balance_amount' => 'Saldo', 'description' => 'Descrição', 'notes' => 'Observações',
            'direction' => 'Tipo de movimentação', 'status' => 'Situação', 'paid' => 'Quitado',
            'transaction_date' => 'Data da movimentação', 'competence_date' => 'Data de competência',
            'payment_date' => 'Data do pagamento / recebimento', 'due_date' => 'Vencimento',
            'paid_date' => 'Data da quitação', 'created_at' => 'Criado em', 'updated_at' => 'Atualizado em',
            'deleted_at' => 'Excluído em', 'reversed_at' => 'Estornado em',
            'created_by' => 'ID do criador', 'updated_by' => 'ID do responsável pela alteração',
            'created_by_name' => 'Criado por', 'updated_by_name' => 'Alterado por',
            'company_id' => 'ID da empresa', 'financial_account_id' => 'ID da conta financeira',
            'financial_category_id' => 'ID da categoria financeira', 'chart_account_id' => 'ID da conta contábil',
            'cost_center_id' => 'ID do centro de custo', 'result_center_id' => 'ID do centro de resultado',
            'counterparty_partner_id' => 'ID do parceiro', 'counterparty_label' => 'Parceiro',
            'manual_counterparty_name' => 'Nome do parceiro (manual)',
            'counterparty_financial_account_id' => 'ID da conta de contrapartida',
            'account_from_label' => 'Conta de origem', 'account_to_label' => 'Conta de destino',
            'party_from_label' => 'Pagador / Remetente', 'party_to_label' => 'Recebedor / Destinatário',
            'origin_type' => 'Tipo de origem', 'origin_id' => 'ID de origem', 'origin_label' => 'Origem',
            'reversal_of_id' => 'ID do movimento estornado', 'transfer_group_id' => 'Grupo de transferência',
            'participants_snapshot' => 'Participantes registrados', 'document_number' => 'Número do documento',
            'sequence_number' => 'Número da parcela', 'payment_method' => 'Forma de pagamento',
            'invoice_id' => 'ID da fatura', 'customer_id' => 'ID do cliente', 'supplier_id' => 'ID do fornecedor',
        ][$field] ?? Str::headline($field);
    }

    private static function value(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Não informado';
        }

        if (is_bool($value)) {
            return $value ? 'Sim' : 'Não';
        }

        if (is_array($value)) {
            return collect($value)->map(fn ($item, $key): string => (is_string($key) ? self::label($key).': ' : '').self::value((string) $key, $item)
            )->implode("\n");
        }

        if (is_numeric($value) && ($field === 'amount' || str_ends_with($field, '_amount'))) {
            return 'R$ '.number_format((float) $value, 2, ',', '.');
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?:$|T| )/', $value)
            && (str_ends_with($field, '_date') || str_ends_with($field, '_at'))) {
            try {
                $date = Carbon::parse($value)->setTimezone(config('app.timezone'));

                return $date->format(str_ends_with($field, '_date') ? 'd/m/Y' : 'd/m/Y H:i:s');
            } catch (\Exception) {
                return $value;
            }
        }

        if ($field === 'direction') {
            return ['inflow' => 'Entrada', 'outflow' => 'Saída'][$value] ?? (string) $value;
        }

        return (string) $value;
    }
}
