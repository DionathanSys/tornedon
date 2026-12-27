@php
    $labels = ['available' => 'Disponível nesta verificação', 'blocked' => 'Pendente', 'not_evaluated' => 'Não avaliado',
        'stored_only' => 'Memória registrada — somente histórico', 'not_recorded' => 'Sem memória RTC registrada'];
    $value = fn ($v) => $v === null || $v === '' ? 'Não informado' : (is_bool($v) ? ($v ? 'Sim' : 'Não') : $v);
    $taxNames = ['ibs' => 'IBS total SN', 'ibs_state' => 'IBS UF', 'ibs_city' => 'IBS município', 'cbs' => 'CBS', 'iss' => 'ISS'];
@endphp
<div class="space-y-6 text-sm">
    <h3 class="text-lg font-semibold">{{ $report['title'] }}</h3>
    <div class="grid gap-3 sm:grid-cols-3">
        <div><strong>Cálculo local</strong><p>{{ $labels[$report['calculation']] ?? $report['calculation'] }}</p></div>
        <div><strong>Payload RTC</strong><p>{{ $labels[$report['payload']] ?? $report['payload'] }}</p></div>
        <div><strong>Homologação</strong><p>Não verificada por este diagnóstico</p></div>
    </div>
    <p>Emissão: {{ $value($report['issued_at']) }} · Prestação: {{ $value($report['provided_at']) }} · Competência: {{ $value($report['competence_at']) }}</p>
    <p>Cálculo local, disponibilidade do payload e autorização/homologação são etapas distintas. Esta tela não consulta o provedor, não importa percentuais e não emite documentos.</p>
    <p>O diagnóstico não prepara estoque, não reserva numeração e não verifica credenciais/regras do autorizador. Esses controles continuam no envio real.</p>
    @if($report['authorized'])
        <p><strong>Documento autorizado:</strong> os dados abaixo são históricos. Alterações atuais no cadastro não refazem esta nota.</p>
    @endif
    @if($report['recalculation_block'])
        <p>{{ $report['recalculation_block'] }}</p>
    @endif
    @if($recalculating && !$report['can_recalculate'])
        <p><strong>Recálculo indisponível para o usuário/estado atual. Nenhuma alteração será aplicada.</strong></p>
    @endif
    <section>
        <h4 class="font-semibold">Pendências e onde corrigir</h4>
        @forelse($report['issues'] as $issue)
            <div class="my-3 rounded-lg border p-3">
                <p><strong>{{ $issue['field'] }}</strong> · {{ $issue['layer'] }}</p>
                <p>{{ $issue['message'] }}</p>
                <p><strong>Correção:</strong> {{ $issue['target'] }}</p>
            </div>
        @empty
            <p>Sem pendências nos controles locais executados. O envio ainda exige os demais controles de emissão; isto não comprova homologação.</p>
        @endforelse
    </section>
    @foreach($report['items'] as $row)
        @php
            $memory = $row['stored_memory'];
            $proposal = $row['proposed_memory'];
            $shown = $recalculating ? ($proposal ?? $memory) : $memory;
            $parameters = $shown['parameters'] ?? [];
            $origin = $shown['origin'] ?? [];
            $regimeLabel = \App\Enum\Tax\IbsCbsRegime::tryFrom($shown['regime'] ?? '')?->description() ?? ($shown['regime'] ?? null);
            $sourceLabel = \App\Enum\Tax\IbsCbsSource::tryFrom($parameters['source'] ?? '')?->label() ?? ($parameters['source'] ?? null);
        @endphp
        <section class="space-y-3 rounded-lg border p-4">
            <h4 class="font-semibold">Item {{ $row['item_number'] }} · {{ $row['description'] }}</h4>
            <p>Memória: {{ ['missing' => 'Ausente', 'current' => 'Coerente com o cálculo atual', 'stale' => 'Diferente do cálculo atual', 'historical' => 'Histórica'] [$row['memory_state']] ?? $row['memory_state'] }}</p>
            <p>Requisição/item de origem: {{ $value($row['requisition_item_id']) }} · Regra: {{ $value($parameters['rule_id'] ?? null) }} · Enquadramento: {{ $value($shown['category_id'] ?? $origin['category_id'] ?? null) }} · Vigência: {{ $value($shown['regime_period_id'] ?? null) }}</p>
            <p>Regime IBS/CBS: {{ $value($regimeLabel) }} · CST: {{ $value($parameters['cst'] ?? null) }} · cClassTrib: {{ $value($parameters['classification'] ?? null) }}</p>
            <p>Origem dos parâmetros: {{ $value($sourceLabel) }} · Categoria: {{ $value($shown['category_source'] ?? $origin['category_source'] ?? null) }}</p>
            <p>Arredondamento: {{ $value($shown['rounding'] ?? null) }}</p>
            @if($shown)
                <div class="overflow-x-auto">
                    <table style="width:100%;border-collapse:collapse;text-align:left">
                        <thead><tr><th>Tributo</th><th>Tratamento</th><th>Base</th><th>Percentual</th><th>Valor</th></tr></thead>
                        <tbody>
                        @foreach($shown['taxes'] ?? [] as $tax => $amount)
                            <tr style="border-top:1px solid #999">
                                <td style="padding:.5rem">{{ $taxNames[$tax] ?? $tax }}</td>
                                <td>{{ ($amount['status'] ?? '') === 'not_applicable' ? 'Inaplicável' : 'Calculado' }}</td>
                                <td>{{ isset($amount['base']) ? 'R$ '.str_replace('.', ',', $amount['base']) : 'Não informado' }}</td>
                                <td>{{ isset($amount['rate']) ? str_replace('.', ',', $amount['rate']).' %' : 'Não informado' }}</td>
                                <td>{{ isset($amount['amount']) ? 'R$ '.str_replace('.', ',', $amount['amount']) : 'Não informado' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p>Zero explícito permanece 0,00; “Inaplicável” não é alíquota zero. Campos ausentes aparecem como “Não informado”.</p>
                @foreach(['base_calculation' => 'Componentes, bases e exclusões', 'iss_base_calculation' => 'Base do ISS', 'composition' => 'Composição das OS / deslocamento'] as $field => $label)
                    @if(isset($shown[$field]))
                        <details><summary>{{ $label }}</summary><pre class="overflow-x-auto whitespace-pre-wrap">{{ json_encode($shown[$field], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></details>
                    @endif
                @endforeach
            @endif
            @if($proposal && $memory)
                <details @if($recalculating) open @endif><summary>Valores registrados → valores propostos (simulação)</summary>
                    <pre class="overflow-x-auto whitespace-pre-wrap">{{ json_encode(['registrado' => $memory['taxes'] ?? [], 'proposto' => $proposal['taxes'] ?? []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                </details>
            @elseif($proposal && !$memory)
                <p>Existe cálculo proposto, ainda não persistido. Aplicar recálculo é uma ação separada.</p>
            @endif
            <details><summary>Memória registrada completa e referências de origem</summary>
                <pre class="overflow-x-auto whitespace-pre-wrap">{{ json_encode($row['snapshot'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
            </details>
        </section>
    @endforeach
    @if($report['comparison'])
        <details open><summary>Conferência do retorno autorizado NFS-e</summary><pre class="overflow-x-auto whitespace-pre-wrap">{{ json_encode($report['comparison'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></details>
    @endif
</div>
