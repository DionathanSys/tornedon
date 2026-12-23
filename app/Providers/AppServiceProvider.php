<?php

namespace App\Providers;

use App\Events\Quote\QuoteApproved;
use App\Events\Quote\QuoteReopened;
use App\Filament\Operation\Resources\ProductionRequests\Widgets\ProductionRequestOverview;
use App\Filament\RelationManagers\AttachmentsRelationManager;
use App\Forms\Components\Livewire\AutoSubmitTableSelectLivewireComponent;
use App\Http\Responses\LoginResponse;
use App\Listeners\Quote\CreateProductionOrderFromApprovedQuoteListener;
use App\Listeners\Quote\CreateRequisitionFromApprovedQuoteListener;
use App\Listeners\Quote\CreateServiceOrderFromApprovedQuoteListener;
use App\Listeners\Quote\UpdateQuoteItemsStatusListener;
use App\Listeners\Quote\UpdateQuoteItemsStatusOnReopenListener;
use App\Models\Announcement;
use App\Models\AnnouncementTarget;
use App\Models\AuditEntry;
use App\Models\CommitmentBilling;
use App\Models\CommitmentBillingBatch;
use App\Models\CommitmentBillingBatchItem;
use App\Models\CommitmentImport;
use App\Models\CommitmentImportFile;
use App\Models\CommitmentPaymentLine;
use App\Models\CommitmentReceipt;
use App\Models\CommitmentReceiptPayment;
use App\Models\CommitmentSetting;
use App\Models\Company;
use App\Models\CustomerCommitment;
use App\Models\FiscalDocument;
use App\Models\FiscalDocumentItem;
use App\Models\Invoice;
use App\Models\ProductionOrder;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Quote;
use App\Models\Requisition;
use App\Models\RequisitionItem;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Observers\AnnouncementObserver;
use App\Observers\FiscalDocumentObserver;
use App\Observers\InvoiceObserver;
use App\Observers\ProductionOrderObserver;
use App\Observers\RequisitionObserver;
use App\Observers\ServiceOrderObserver;
use App\Policies\AuditEntryPolicy;
use App\Policies\CommitmentRecordPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\ServiceOrderPolicy;
use App\Policies\UserPolicy;
use App\Services\Access\RoleAccessEnforcement;
use App\Services\Announcements\AnnouncementPages;
use App\Services\Email\Contracts\EmailProviderInterface;
use App\Services\Email\Providers\ResendEmailProvider;
use App\Services\Financial\BankStatement\BankReconciliationHistory;
use App\Services\Hr\HrFinancialGuard;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;
use Livewire\Livewire;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AnnouncementPages::class);
        $this->app->scoped(BankReconciliationHistory::class);
        $this->app->bind(\Filament\Auth\Http\Responses\Contracts\LoginResponse::class, LoginResponse::class);

        $this->app->bind(EmailProviderInterface::class, function ($app) {
            $provider = (string) config('email_notifications.provider', 'resend');

            if ($provider === 'resend') {
                return $app->make(ResendEmailProvider::class);
            }

            if (class_exists($provider)) {
                $instance = $app->make($provider);

                if (! $instance instanceof EmailProviderInterface) {
                    throw new RuntimeException("A classe {$provider} não implementa EmailProviderInterface.");
                }

                return $instance;
            }

            throw new RuntimeException("Provedor de e-mail não suportado: {$provider}");
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Announcement::observe(AnnouncementObserver::class);
        AnnouncementTarget::observe(AnnouncementObserver::class);

        FilamentView::registerRenderHook(
            PanelsRenderHook::PAGE_START,
            function (array $scopes) {
                $panel = Filament::getCurrentPanel()?->getId();
                if (! $panel || ! Filament::auth()->check()) {
                    return '';
                }
                $pages = app(AnnouncementPages::class)->pages($panel);
                foreach ($scopes as $page) {
                    if (isset($pages[$page])) {
                        return view('filament.partials.page-announcements', compact('panel', 'page'));
                    }
                }

                return '';
            },
        );

        app(RoleAccessEnforcement::class)->register();
        app(HrFinancialGuard::class)->register();

        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_START,
            fn () => view('partials.translation-meta'),
        );

        Model::unguard();

        Horizon::auth(function ($request) {
            return Auth::check()
                && in_array(Auth::user()->email, [
                    'dev@dev.com',
                ], true);
        });

        Gate::define('viewLogViewer', static function (User $user): bool {
            return $user->isActive() && $user->isSuperAdmin();
        });

        Livewire::component('app.filament.relation-managers.attachments-relation-manager', AttachmentsRelationManager::class);
        Livewire::component('app.forms.components.livewire.auto-submit-table-select-livewire-component', AutoSubmitTableSelectLivewireComponent::class);
        Livewire::component('app.filament.operation.resources.production-requests.widgets.production-request-overview', ProductionRequestOverview::class);

        // Mapa de aliases para relacionamentos polimórficos de StockMovement
        Relation::morphMap([
            'purchase_receipt' => PurchaseReceipt::class,
            'purchase_receipt_item' => PurchaseReceiptItem::class,
            'requisition' => Requisition::class,
            'quote' => Quote::class,
            'service_order' => ServiceOrder::class,
            'production_order' => ProductionOrder::class,
            'requisition_item' => RequisitionItem::class,
            'fiscal_document_item' => FiscalDocumentItem::class,
        ]);

        // Registrar policies
        Gate::policy(AuditEntry::class, AuditEntryPolicy::class);
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(ServiceOrder::class, ServiceOrderPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        foreach ([
            CommitmentSetting::class,
            CommitmentImport::class,
            CommitmentImportFile::class,
            CustomerCommitment::class,
            CommitmentBilling::class,
            CommitmentBillingBatch::class,
            CommitmentBillingBatchItem::class,
            CommitmentPaymentLine::class,
            CommitmentReceipt::class,
            CommitmentReceiptPayment::class,
        ] as $commitmentModel) {
            Gate::policy($commitmentModel, CommitmentRecordPolicy::class);
        }

        ServiceOrder::observe(ServiceOrderObserver::class);
        Requisition::observe(RequisitionObserver::class);
        ProductionOrder::observe(ProductionOrderObserver::class);
        Invoice::observe(InvoiceObserver::class);
        FiscalDocument::observe(FiscalDocumentObserver::class);

        // Os listeners de itens de requisição são registrados pela descoberta automática.
        // Registrá-los também aqui duplica os ajustes de reserva de estoque.

        // Eventos de orçamento aprovado
        Event::listen(QuoteApproved::class, UpdateQuoteItemsStatusListener::class);
        Event::listen(QuoteApproved::class, CreateRequisitionFromApprovedQuoteListener::class);
        Event::listen(QuoteApproved::class, CreateProductionOrderFromApprovedQuoteListener::class);
        Event::listen(QuoteApproved::class, CreateServiceOrderFromApprovedQuoteListener::class);

        // Eventos de orçamento reaberto
        Event::listen(QuoteReopened::class, UpdateQuoteItemsStatusOnReopenListener::class);

        // Replicação de Partners e Equipments
        // ReplicatePartnerOnCreate::register(Event::getFacadeRoot());
        // ReplicateEquipmentOnCreate::register(Event::getFacadeRoot());
    }
}
