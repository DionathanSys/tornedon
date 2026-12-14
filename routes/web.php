<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\BankSlipWebhookController;
use App\Http\Controllers\CompanyAccessInvitationController;
use App\Http\Controllers\CompanyLogoController;
use App\Http\Controllers\EmailDispatchAttachmentController;
use App\Http\Controllers\ErrorTicketController;
use App\Http\Controllers\FiscalDocumentCorrectionLetterController;
use App\Http\Controllers\FiscalDocumentXmlExportDownloadController;
use App\Http\Controllers\HrDocumentController;
use App\Http\Controllers\IntegraBancosIssuerWebhookController;
use App\Http\Controllers\NfeWebhookController;
use App\Http\Controllers\PdfPreviewController;
use App\Http\Controllers\PublicHrReceiptSignatureController;
use App\Http\Controllers\PublicPixChargeController;
use App\Http\Controllers\PublicServiceOrderSignatureController;
use App\Http\Controllers\PwaServiceWorkerController;
use App\Http\Controllers\ServiceOrderPdfExportDownloadController;
use App\Services\Bpo\BpoAccessService;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::get('/sw.js', PwaServiceWorkerController::class)->name('pwa.service-worker');

Route::get('/', function () {
    $user = auth()->user();
    if ($user && app(BpoAccessService::class)->canAccessPanel($user)) {
        return redirect()->route('filament.bpo.portfolio');
    }

    return redirect()->to('/mobile');
});

Route::get('/convites-equipe/{token}', [CompanyAccessInvitationController::class, 'show'])
    ->middleware('throttle:30,1')->name('company-access.invitation.show');
Route::post('/convites-equipe/{token}', [CompanyAccessInvitationController::class, 'accept'])
    ->middleware('throttle:10,1')->name('company-access.invitation.accept');

/*
|--------------------------------------------------------------------------
| Webhook IntegraNotas — NF-e / NFS-e
|--------------------------------------------------------------------------
| Sem autenticação de header (exigência da IntegraNotas).
| Deve retornar HTTP 200 sempre.
| A validação é feita via campo 'signature' do payload.
| O controller detecta automaticamente NF-e vs NFS-e pelo document_type.
*/
Route::post('/webhook/nfe', [NfeWebhookController::class, 'handle'])
    ->name('webhook.nfe')
    ->withoutMiddleware([VerifyCsrfToken::class, 'auth', 'verified']);

Route::post('/webhook/bank-slips/{connection}', [BankSlipWebhookController::class, 'handle'])
    ->name('webhook.bank-slips')
    ->withoutMiddleware([VerifyCsrfToken::class, 'auth', 'verified']);

Route::post('/webhook/integrabancos/emitentes/{issuer}', IntegraBancosIssuerWebhookController::class)
    ->name('webhook.integrabancos-issuer')
    ->withoutMiddleware([VerifyCsrfToken::class, 'auth', 'verified']);

Route::post('/error-tickets/create', [ErrorTicketController::class, 'create'])
    ->name('error-tickets.create')
    ->middleware(['web', 'auth']);

Route::get('/assinar-os/{token}', [PublicServiceOrderSignatureController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')
    ->name('service-orders.signature.show');

Route::post('/assinar-os/{token}', [PublicServiceOrderSignatureController::class, 'store'])
    ->where('token', '[a-f0-9]{64}')
    ->name('service-orders.signature.store')
    ->middleware('throttle:20,1');

Route::get('/assinar-recibo/{token}', [PublicHrReceiptSignatureController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1')->name('hr.signature.show');
Route::post('/assinar-recibo/{token}', [PublicHrReceiptSignatureController::class, 'store'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:20,1')->name('hr.signature.store');
Route::get('/assinar-recibo/{token}/pdf', [PublicHrReceiptSignatureController::class, 'pdf'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1')->name('hr.signature.pdf');

Route::get('/email-dispatches/{emailDispatch}/attachments/{token}', [EmailDispatchAttachmentController::class, 'show'])
    ->name('email-dispatch.attachment')
    ->middleware('signed');

Route::get('/attachments/{attachment:public_id}/download', [AttachmentController::class, 'download'])
    ->name('attachments.download')
    ->middleware(['web', 'auth']);

Route::get('/attachments/{attachment:public_id}/preview', [AttachmentController::class, 'preview'])
    ->name('attachments.preview')
    ->middleware(['web', 'auth']);

Route::get('/companies/{company}/logo', [CompanyLogoController::class, 'show'])
    ->name('companies.logo')
    ->middleware(['auth', 'signed:relative']);

Route::get('/pdf-preview/{token}', [PdfPreviewController::class, 'show'])
    ->name('pdf-preview.show')
    ->middleware(['web', 'auth', 'signed']);

Route::get('/rh/{company}/demonstrativos/{entry}', [HrDocumentController::class, 'statement'])
    ->whereNumber('entry')->middleware(['auth', 'signed'])->name('hr.statement');
Route::get('/rh/{company}/exportar/{module}', [HrDocumentController::class, 'export'])
    ->whereIn('module', ['people', 'entries'])->middleware(['auth', 'signed'])->name('hr.export');
Route::get('/rh/{company}/recibos/{receipt}', [HrDocumentController::class, 'receipt'])
    ->whereNumber('receipt')->middleware(['auth', 'signed'])->name('hr.receipt');

Route::get('/pix/cobrancas/{pixCharge}/pagamento', [PublicPixChargeController::class, 'show'])
    ->whereNumber('pixCharge')
    ->name('pix-charges.public.show')
    ->middleware(['signed', 'throttle:60,1']);

Route::get('/fiscal-documents/{fiscalDocument}/correction-letters/{sequencial}/{type}', [FiscalDocumentCorrectionLetterController::class, 'download'])
    ->name('fiscal-documents.correction-letters.download')
    ->middleware(['web', 'auth']);

Route::get('/fiscal-document-xml-exports/{export}/download/{token}', FiscalDocumentXmlExportDownloadController::class)
    ->name('fiscal-document-xml-exports.download')
    ->middleware(['web', 'auth', 'signed']);

Route::get('/service-order-pdf-exports/{export}/download', ServiceOrderPdfExportDownloadController::class)
    ->name('service-order-pdf-exports.download')
    ->middleware(['auth', 'signed']);
