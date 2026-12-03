<div class="space-y-4">
    @forelse ($receipts as $receipt)
        <div class="rounded-lg border p-4 space-y-2">
            <p><strong>NSU:</strong> {{ $receipt->nsu ?: 'Upload sem NSU' }} — {{ $receipt->schema }}</p>
            <p><strong>Chave:</strong> {{ $receipt->document_key ?: 'Não identificada' }}</p>
            <p><strong>Resultado:</strong> {{ $receipt->status === 'processed' ? 'Processado' : 'Rejeitado' }}</p>
            @if ($receipt->error)
                <p>{{ $receipt->error }}</p>
            @endif
            <p class="break-all"><strong>SHA-256:</strong> {{ $receipt->xml_hash }}</p>
            <p>{{ $receipt->created_at->format('d/m/Y H:i:s') }}</p>
        </div>
    @empty
        <p>Nenhum recebimento registrado para este NSU.</p>
    @endforelse
</div>
