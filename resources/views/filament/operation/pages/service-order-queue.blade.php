<x-operation.page title="Ordens de Serviço">
    <div>{{ $this->findServiceOrderPdfAction }}</div>
    <x-filament-actions::modals />
    <x-operation.panel>
        <x-mary-input wire:model.live.debounce.300ms="search" placeholder="Buscar número, cliente ou equipamento" icon="o-magnifying-glass" clearable aria-label="Buscar ordens" />
        @include('filament.operation.date-filters')
        <x-operation.list-tabs :active="$activeTab" :open="$openCount" :closed="$closedCount" :all="$allCount" />
    </x-operation.panel>
    <div class="rounded-box border border-base-300 bg-base-100 [&_hr]:border-base-300">
        @forelse ($orders as $order)
            <x-operation.record-item :record="$order" :title="'OS #'.$order['number']" :subtitle="$order['customer']" :status="$order['status']" :color="$order['status_color']" :amount="$order['total']" :details="array_filter([$order['equipment'], $order['technician'], $order['order_date'], $order['pix_payment']])">
                <x-mary-dropdown :id="'order-actions-'.$order['id']" right>
                    <x-slot:trigger class="btn btn-ghost btn-sm btn-circle" aria-label="Ações da OS {{ $order['number'] }}">
                        <x-mary-icon name="o-ellipsis-vertical" class="h-4 w-4" />
                    </x-slot:trigger>
                    @if ($order['can_download_pdf'])
                        <x-mary-menu-item :id="'download-order-pdf-'.$order['id']" title="Download PDF" icon="o-arrow-down-tray" :wire:click="'openServiceOrderPdf(\'download\', '.$order['id'].')'" />
                    @endif
                    <x-mary-menu-item :id="'preview-order-pdf-'.$order['id']" title="Preview PDF" icon="o-eye" :wire:click="'openServiceOrderPdf(\'preview\', '.$order['id'].')'" />
                    <x-mary-menu-item :id="'close-order-'.$order['id']" title="Encerrar Ordem" icon="o-check-circle" :wire:click="'requestRowAction(\'close\', '.$order['id'].')'" :disabled="! $order['is_open']" />
                    <x-mary-menu-item :id="'cancel-order-'.$order['id']" title="Cancelar Ordem" icon="o-x-circle" :wire:click="'requestRowAction(\'cancel\', '.$order['id'].')'" :disabled="! $order['is_open']" />
                    <x-mary-menu-item :id="'duplicate-order-'.$order['id']" title="Duplicar" icon="o-document-duplicate" :wire:click="'requestRowAction(\'duplicate\', '.$order['id'].')'" />
                </x-mary-dropdown>
            </x-operation.record-item>
        @empty
            <x-mary-alert title="Nenhuma ordem encontrada." icon="o-inbox" class="bg-base-200" />
        @endforelse
    </div>
    <x-operation.pagination :paginator="$pagination" />
    <x-operation.fab label="Nova OS" kind="service-order" />

    <x-mary-modal wire:model="showRowActionModal" :title="match ($rowAction) { 'close' => 'Encerrar Ordem', 'cancel' => 'Cancelar Ordem', default => 'Duplicar Ordem' }" :subtitle="'OS #'.$selectedOrderNumber" class="backdrop-blur-sm">
        <p class="text-sm text-base-content/70">{{ $rowAction === 'duplicate' ? 'Será criada uma nova OS com os dados e serviços desta ordem.' : 'Confirme para continuar com esta ação.' }}</p>
        <x-slot:actions>
            <x-mary-button label="Voltar" @click="$wire.showRowActionModal = false" />
            <x-mary-button :label="$rowAction === 'duplicate' ? 'Duplicar' : 'Confirmar'" :class="$rowAction === 'cancel' ? 'btn-error' : 'btn-primary'" wire:click="confirmRowAction" spinner="confirmRowAction" />
        </x-slot:actions>
    </x-mary-modal>

    <x-mary-modal wire:model="showPdfModal" :title="$pdfAction === 'download' ? 'Baixar PDF da ordem de serviço' : 'Preview da ordem de serviço'" :box-class="$pdfAction === 'preview' ? 'max-w-5xl' : ''" class="backdrop-blur-sm">
        <x-mary-checkbox label="Incluir fotos do serviço no PDF" wire:model.live="includeServicePhotos" />
        <p class="mt-1 mb-4 text-sm text-base-content/60">Inclui somente imagens dos anexos do tipo Foto do Serviço ao final do documento.</p>
        <p wire:loading wire:target="openServiceOrderPdf,includeServicePhotos" class="text-sm text-base-content/60">Gerando PDF...</p>
        @if ($showPdfModal && $pdfAction === 'preview' && $pdfPreviewUrl)
            <iframe src="{{ $pdfPreviewUrl }}" title="PDF da ordem de serviço" class="h-[65dvh] w-full rounded-box border border-base-300" wire:key="{{ $pdfPreviewUrl }}"></iframe>
        @endif
        <x-slot:actions>
            <x-mary-button label="Fechar" @click="$wire.showPdfModal = false" />
            @if ($pdfAction === 'download')
                <x-mary-button label="Baixar PDF" icon="o-arrow-down-tray" class="btn-primary" wire:click="downloadServiceOrderPdf" spinner="downloadServiceOrderPdf" wire:loading.attr="disabled" wire:target="includeServicePhotos,downloadServiceOrderPdf" />
            @endif
        </x-slot:actions>
    </x-mary-modal>
</x-operation.page>
