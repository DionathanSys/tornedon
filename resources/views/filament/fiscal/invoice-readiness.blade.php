<div class="space-y-4 text-sm">
    <h3 class="font-semibold">{{ $report['title'] }}</h3>
    <p>Compatibilidade dos serviços: {{ ['compatible' => 'Compatíveis no contexto atual', 'no_services' => 'Sem serviços', 'blocked' => 'Pendente', 'not_evaluated' => 'Não avaliada'][$report['service_compatibility']] ?? $report['service_compatibility'] }}</p>
    <p>Esta verificação não confirma a fatura, não gera notas/recebíveis e não comprova prontidão de emissão ou homologação. Notas autorizadas mantêm seu histórico.</p>
    @foreach($report['issues'] as $issue)
        <div class="rounded-lg border p-3"><strong>{{ $issue['field'] }}</strong><p>{{ $issue['message'] }}</p><p>Correção: {{ $issue['target'] }}</p></div>
    @endforeach
    <h4 class="font-semibold">Documentos gerados — consultar prontidão e memória na ação fiscal da nota</h4>
    @forelse($report['documents'] as $document)
        <p>{{ $document['model'] }} #{{ $document['number'] }} · {{ $document['authorized'] ? 'Autorizado: memória histórica' : 'Consultar diagnóstico no documento' }}</p>
    @empty
        <p>Sem documentos fiscais visíveis/gerados. A disponibilidade de payload será avaliada em cada nota, com seus dados fiscais explícitos.</p>
    @endforelse
</div>
