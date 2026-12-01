<div class="space-y-2">
    <div class="text-sm text-gray-500 dark:text-gray-400" style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem;">
        <span>{{ $summary->cancelled ? 'Obrigação cancelada · valores preservados para consulta' : ($summary->outstandingAmount === 0 ? 'Sem saldo em aberto' : 'Progresso de liquidação') }}</span>
        <span>{{ number_format($summary->settlementPercentage, 1, ',', '.') }}%</span>
    </div>
    <progress max="100" value="{{ $summary->visualPercentage() }}" aria-label="Progresso de liquidação" style="width: 100%; height: 6px; accent-color: #16a34a;"></progress>
</div>
