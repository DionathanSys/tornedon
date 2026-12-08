<?php

namespace App\Filament\Clusters\Financial\Resources\CashMovements\Support;

use App\Models\CashMovement;
use App\Services\Audit\FinancialRecordHistory;
use App\Support\Audit\FinancialHistoryPresentation;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

final class MovementHistoryExport
{
    public function data(CashMovement $movement): array
    {
        abort_unless(Filament::getTenant() && (int) $movement->company_id === (int) Filament::getTenant()->id, 403);
        Gate::authorize('view', $movement);

        $events = [];
        if (Auth::user()?->canViewAuditLogs()) {
            $events = app(FinancialRecordHistory::class)->query($movement)
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(100)->get()
                ->map(fn ($entry): array => [
                    'evento' => $entry->summary,
                    'ocorrido_em' => $entry->occurred_at?->toIso8601String(),
                    'responsavel' => $entry->actor_name ?? 'Sistema',
                    'origem' => $entry->source_label,
                    'registro' => $entry->entity_label.' #'.$entry->auditable_id,
                    'alteracoes' => FinancialHistoryPresentation::changes($entry),
                ])->all();
        }

        return [
            'gerado_em' => now()->toIso8601String(),
            'fuso_horario' => config('app.timezone'),
            'movimento' => [
                'id' => $movement->id,
                'descricao' => $movement->description,
                'tipo' => $movement->direction?->description(),
                'valor' => $movement->amount,
                'conta' => $movement->financialAccount?->name,
                'parceiro' => $movement->counterparty_label,
                'origem' => $movement->origin_label,
                'origem_tipo' => $movement->origin_type,
                'origem_id' => $movement->origin_id,
                'data_financeira' => $movement->transaction_date?->toDateString(),
                'registrado_em' => $movement->created_at?->toIso8601String(),
                'atualizado_em' => $movement->updated_at?->toIso8601String(),
                'estornado_em' => $movement->reversed_at?->toIso8601String(),
                'estorno_de_id' => $movement->reversal_of_id,
                'criado_por' => $movement->created_by_name,
                'observacoes' => $movement->notes,
            ],
            'registros_relacionados' => app(MovementHistory::class)->entries($movement),
            'eventos_auditoria' => $events,
        ];
    }

    public function content(CashMovement $movement, string $format): string
    {
        $data = $this->data($movement);

        if ($format === 'json') {
            return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        $lines = ['# Origem e histórico — Movimento #'.$movement->id, '', 'Fuso horário: '.$data['fuso_horario'], '', '## Movimento', ''];
        foreach ($data['movimento'] as $field => $value) {
            $lines[] = '- **'.$field.'**: '.($value ?? 'Não informado');
        }
        $lines[] = "\n## Registros relacionados\n";
        foreach ($data['registros_relacionados'] as $entry) {
            $lines[] = '### '.$entry['label'];
            $lines[] = $entry['description'];
            $lines[] = '- Data financeira: '.($entry['date'] ?? 'Não informada');
            $lines[] = '- Registrado em: '.($entry['registered_at'] ?? 'Não informado');
            $lines[] = '- Atualizado em: '.($entry['updated_at'] ?? 'Não informado');
            $lines[] = '- Estornado em: '.($entry['reversed_at'] ?? 'Não informado');
            $lines[] = '- Responsável: '.($entry['registered_by'] ?? 'Não informado');
            $lines[] = '- Valor: '.($entry['amount'] ?? 'Não informado');
            $lines[] = '- Link: '.($entry['url'] ?? 'Indisponível');
            $lines[] = '';
        }
        $lines[] = '## Eventos de auditoria';
        foreach ($data['eventos_auditoria'] as $event) {
            $lines[] = "\n### ".$event['evento'];
            $lines[] = $event['ocorrido_em'].' · '.$event['responsavel'].' · '.$event['registro'];
            foreach ($event['alteracoes'] as $change) {
                $lines[] = '- **'.$change['label'].'**: '.$change['before'].' → '.$change['after'];
            }
        }

        return implode("\n", $lines);
    }
}
