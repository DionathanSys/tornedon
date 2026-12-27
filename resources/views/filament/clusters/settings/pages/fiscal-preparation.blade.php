<x-filament-panels::page>
    <x-filament::section heading="Preparar os cadastros existentes">
        <p>Informe os parâmetros com o responsável e o contador. O diagnóstico consulta os cadastros atuais na data escolhida e não aplica mudanças.</p>
        <form wire:submit="inspect" class="mt-4 space-y-4">
            {{ $this->form }}
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="inspect">Consultar preparação</x-filament::button>
        </form>
    </x-filament::section>

    @if ($report)
        <x-filament::section heading="Diagnóstico em {{ $report['date'] }}">
            <p>Perfil ativo: {{ $report['profile'] ? 'Sim' : 'Não' }}. Regime vigente: {{ $report['regime'] ?? 'Ausente ou ambíguo' }}.</p>
            @foreach ($report['configuration_issues'] as $issue)
                <p class="mt-2">{{ $issue }}</p>
            @endforeach
            <h3 class="mt-4 font-semibold">Padrões por atividade</h3>
            <ul class="list-inside list-disc">
                @foreach ($report['defaults'] as $default)
                    <li>{{ $default['activity'] }}: {{ $default['category'] }}</li>
                @endforeach
            </ul>
            @foreach ($report['catalogs'] as $type => $summary)
                <h3 class="mt-4 font-semibold">{{ $type === 'product' ? 'Produtos ativos faturáveis' : 'Serviços ativos' }}</h3>
                <p>{{ $summary['total'] }} cadastros; {{ $summary['resolved'] }} com enquadramento resolvido
                    ({{ $summary['profile'] }} por padrão e {{ $summary['item'] }} por exceção).</p>
                @foreach ($summary['issues'] as $message => $count)
                    <p>{{ $count }} ocorrência(s): {{ $message }}</p>
                @endforeach
                @if ($summary['rate_reviews'])
                    <p class="mt-2">Revisar percentuais por vigência nos enquadramentos abaixo. Ausência não é zero; regras sem cálculo podem dispensar percentuais.</p>
                    <ul class="list-inside list-disc">
                        @foreach ($summary['rate_reviews'] as $category)
                            <li>{{ $category }}</li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
            <p class="mt-4">Regras RTC ativas na data e no perfil: NF-e {{ $report['rules']['nfe'] }}; NFS-e {{ $report['rules']['nfse'] }}.
                A contagem não comprova cobertura: escolha, conflitos, bases e políticas dependem da operação.</p>
        </x-filament::section>
    @endif

    <x-filament::section heading="Roteiro de preparação manual">
        <ol class="list-inside list-decimal space-y-2">
            <li><a class="underline" href="{{ \App\Filament\Clusters\Settings\Pages\FiscalProfileSettingsPage::getUrl() }}">Perfil Fiscal</a>: revisar o perfil e informar o histórico de regimes com vigências reais.</li>
            <li><a class="underline" href="{{ \App\Filament\Clusters\Settings\Pages\FiscalRevenueSettingsPage::getUrl() }}">Enquadramentos tributários</a>: cadastrar categorias, atividades e percentuais confirmados pelo contador, inclusive zero quando aplicável.</li>
            <li>No Perfil Fiscal, selecionar os padrões por atividade. Padrões são herdados na resolução, sem copiar valores para todos os produtos e serviços.</li>
            <li>Nos cadastros de produtos e serviços, revisar exceções, classificação e atividade. A atribuição em lote existente exige seleção explícita; uma exceção inválida não é substituída pelo padrão.</li>
            <li>Nas regras fiscais, configurar separadamente NF-e e NFS-e, classificação, vigência, prioridade e fundamento das bases/políticas. Regras legadas não são convertidas automaticamente.</li>
            <li>Consultar novamente a preparação e usar a prontidão/memória de cada rascunho ou fatura. Revisar e recalcular rascunhos explicitamente quando necessário.</li>
        </ol>
        <p class="mt-4">Este inventário não calcula impostos nem certifica emissão. Origens produtivas, clientes, município, compatibilidade das OS e datas de prestação/competência são validados na operação.
            Notas autorizadas conservam seu histórico. Cálculo local, payload disponível e homologação são etapas distintas; contratos SN/misto/especiais pendentes continuam bloqueados.</p>
    </x-filament::section>
</x-filament-panels::page>
