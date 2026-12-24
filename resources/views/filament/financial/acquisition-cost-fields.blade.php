@if ($get('cost_fields_loaded'))
    {{ $getChildSchema() }}
@else
    <div role="status" x-effect="if (!isCollapsed) $wire.$set(@js($getStatePath() . '.cost_fields_loaded'), true)">
        Carregando custos dos itens…
    </div>
@endif
