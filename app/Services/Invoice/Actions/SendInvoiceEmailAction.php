<?php

namespace App\Services\Invoice\Actions;

use App\Enum\Email\DocumentNotificationEvent;
use App\Enum\Email\DocumentNotificationType;
use App\Enum\Email\EmailDispatchStatus;
use App\Enums\AttachmentType;
use App\Jobs\SendInvoiceEmailJob;
use App\Models\CompanyPartner;
use App\Models\CompanyPreference;
use App\Models\EmailDispatch;
use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Models\Requisition;
use App\Models\ServiceOrder;
use App\Services\Email\Contracts\EmailProviderInterface;
use App\Services\Email\DTO\EmailAttachment;
use App\Services\Email\DTO\EmailMessage;
use App\Services\FiscalDocument\Actions\ConsultNfeAction;
use App\Services\FiscalDocument\Actions\ConsultNfseAction;
use App\Services\FiscalDocument\NfeDocumentService;
use App\Services\FiscalDocument\NfseDocumentService;
use App\Services\Requisition\Actions\PrintRequisitionPdfAction;
use App\Services\ServiceOrder\Actions\PrintServiceOrderPdfAction;
use App\Traits\HandlesActionResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SendInvoiceEmailAction
{
    use HandlesActionResponse;

    public function __construct(
        private readonly EmailProviderInterface $emailProvider,
    ) {}

    public function queue(Invoice $invoice, string $subject, string $body, int $userId, array $additionalCc = []): EmailDispatch
    {
        $dispatch = $this->createDispatch($invoice, $subject, $body, $additionalCc);

        SendInvoiceEmailJob::dispatch(
            invoiceId: (int) $invoice->id,
            subject: $subject,
            body: $body,
            userId: $userId,
            additionalCc: $additionalCc,
            dispatchId: $dispatch->id,
        )->afterCommit();

        return $dispatch;
    }

    private function createDispatch(Invoice $invoice, string $subject, string $body, array $additionalCc): EmailDispatch
    {
        return EmailDispatch::query()->create([
            'company_id' => $invoice->company_id,
            'document_type' => DocumentNotificationType::INVOICE,
            'document_id' => $invoice->id,
            'event' => DocumentNotificationEvent::MANUAL,
            'status' => EmailDispatchStatus::PENDING,
            'subject' => trim($subject),
            'rendered_subject' => trim($subject),
            'rendered_body' => nl2br(e(trim($body))),
            'cc' => $this->mergeEmails($additionalCc),
            'idempotency_key' => (string) Str::uuid(),
            'max_attempts' => 3,
            'provider' => (string) config('email_notifications.provider', 'resend'),
        ]);
    }

    public function execute(Invoice $invoice, string $subject, string $body, int $userId, array $additionalCc = [], ?int $dispatchId = null): bool
    {
        $this->resetResponse();
        $dispatch = null;

        try {
            $dispatch = $dispatchId === null
                ? $this->createDispatch($invoice, $subject, $body, $additionalCc)
                : EmailDispatch::query()
                    ->where('company_id', $invoice->company_id)
                    ->where('document_type', DocumentNotificationType::INVOICE->value)
                    ->where('document_id', $invoice->id)
                    ->where('event', DocumentNotificationEvent::MANUAL->value)
                    ->findOrFail($dispatchId);

            if ($dispatch->status === EmailDispatchStatus::SENT) {
                $this->setSuccess();

                return true;
            }

            $dispatch->update([
                'status' => EmailDispatchStatus::PROCESSING,
                'attempts' => $dispatch->attempts + 1,
            ]);

            $invoice->loadMissing([
                'customer',
                'company',
                'fiscalDocuments',
                'serviceOrders',
                'requisitions',
            ]);

            if ($invoice->fiscalDocuments->isEmpty()) {
                $this->setError('A fatura não possui documento fiscal vinculado para envio.');

                return false;
            }

            $invoice->fiscalDocuments->each(function (FiscalDocument $fiscalDocument): void {
                $this->refreshFiscalDocumentFromConsultation($fiscalDocument);
            });

            $invoice->refresh()->loadMissing([
                'customer',
                'company',
                'fiscalDocuments',
                'serviceOrders',
                'requisitions',
            ]);

            $fiscalDocuments = $invoice->fiscalDocuments
                ->filter(fn (FiscalDocument $fiscalDocument): bool => $this->canEmailFiscalDocument($fiscalDocument))
                ->values();

            if ($fiscalDocuments->isEmpty()) {
                $this->setError('A fatura não possui documento fiscal autorizado apto para envio por e-mail.');

                return false;
            }

            $companyPartner = $this->resolveCompanyPartner($invoice);
            if (! $companyPartner instanceof CompanyPartner) {
                $this->setError('Nenhum vínculo ativo entre empresa e cliente foi encontrado para o envio.');

                return false;
            }

            [$to, $cc, $bcc] = $this->resolveRecipients($companyPartner);
            $cc = $this->mergeEmails($cc, $additionalCc);
            $dispatch->update([
                'company_partner_id' => $companyPartner->id,
                'to' => $to,
                'cc' => $cc,
                'bcc' => $bcc,
            ]);
            if ($to === []) {
                $this->setError('Nenhum destinatário válido foi encontrado para o cliente desta fatura.');

                return false;
            }

            $attachments = $this->buildAttachments($invoice, $fiscalDocuments->all());
            $manifest = array_map(static function (EmailAttachment $attachment): array {
                $binary = base64_decode($attachment->contentBase64, true);

                return [
                    'kind' => $attachment->kind,
                    'filename' => $attachment->filename,
                    'mime' => $attachment->mimeType,
                    'size' => strlen($binary ?: ''),
                    'sha256' => hash('sha256', $binary ?: ''),
                    'mode' => 'attachment',
                ];
            }, $attachments);
            $dispatch->update([
                'attachments_manifest' => $manifest,
                'attachments_hash' => hash('sha256', json_encode($manifest) ?: ''),
            ]);

            $htmlBody = nl2br(e(trim($body)));

            $message = new EmailMessage(
                to: $to,
                cc: $cc,
                subject: trim($subject),
                html: $htmlBody,
                text: trim($body),
                fromEmail: (string) config('mail.from.address'),
                fromName: (string) config('mail.from.name'),
                attachments: $attachments,
                bcc: $bcc,
            );

            $providerResult = $this->emailProvider->send($message);

            $dispatch->update([
                'status' => EmailDispatchStatus::SENT,
                'provider_message_id' => $providerResult['provider_message_id'] ?? null,
                'provider_payload' => $providerResult['provider_payload'] ?? null,
                'sent_at' => now(),
                'error_message' => null,
                'last_error_at' => null,
            ]);

            Log::info('SendInvoiceEmailAction: e-mail da fatura aceito pelo provedor', [
                'email_dispatch_id' => $dispatch->id,
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'company_partner_id' => $companyPartner->id,
                'to' => $to,
                'cc' => $cc,
                'bcc' => $bcc,
                'attachments_count' => count($attachments),
                'provider_message_id' => $providerResult['provider_message_id'] ?? null,
                'user_id' => $userId,
            ]);

            $this->setSuccess();

            return true;
        } catch (\Throwable $e) {
            Log::error('SendInvoiceEmailAction: falha ao enviar e-mail da fatura', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'message' => $e->getMessage(),
                'user_id' => $userId,
            ]);

            $this->setError('Erro ao enviar e-mail da fatura: '.$e->getMessage());

            return false;
        } finally {
            if ($dispatch && $this->hasError()) {
                $dispatch->update([
                    'status' => EmailDispatchStatus::FAILED,
                    'error_message' => $this->getMessage(),
                    'last_error_at' => now(),
                ]);
            }
        }
    }

    private function resolveCompanyPartner(Invoice $invoice): ?CompanyPartner
    {
        return CompanyPartner::query()
            ->where('company_id', $invoice->company_id)
            ->where('partner_id', $invoice->customer_id)
            ->where('is_active', true)
            ->with([
                'contacts' => fn ($query) => $query
                    ->where('is_active', true)
                    ->whereNotNull('email'),
            ])
            ->first();
    }

    /**
     * @return array{string[],string[],string[]}
     */
    private function resolveRecipients(CompanyPartner $companyPartner): array
    {
        $to = $this->parseEmails((string) ($companyPartner->email_to_override ?? ''));
        if ($to === []) {
            $to = $companyPartner->contacts
                ->pluck('email')
                ->map(fn ($email): string => trim((string) $email))
                ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
                ->unique()
                ->values()
                ->all();
        }

        $cc = $this->mergeEmails(
            $this->parseEmails((string) ($companyPartner->email_cc_override ?? '')),
            $this->parseEmails((string) CompanyPreference::get('email_cc', (int) $companyPartner->company_id, '')),
        );

        $bcc = $this->mergeEmails(
            $this->parseEmails((string) ($companyPartner->email_bcc_override ?? '')),
        );

        return [$to, $cc, $bcc];
    }

    /**
     * @param  array<int,FiscalDocument>  $fiscalDocuments
     * @return EmailAttachment[]
     */
    private function buildAttachments(Invoice $invoice, array $fiscalDocuments): array
    {
        $attachments = [];
        $attachments[] = $this->buildInvoicePdfAttachment($invoice);

        foreach ($fiscalDocuments as $fiscalDocument) {
            $attachments[] = $this->buildFiscalPdfAttachment($fiscalDocument);
            $attachments[] = $this->buildFiscalXmlAttachment($fiscalDocument);
        }

        foreach ($invoice->serviceOrders as $serviceOrder) {
            $attachments[] = $this->buildServiceOrderPdfAttachment($serviceOrder);
        }

        foreach ($invoice->requisitions as $requisition) {
            $attachments[] = $this->buildRequisitionPdfAttachment($requisition);
        }

        return $attachments;
    }

    private function canEmailFiscalDocument(FiscalDocument $fiscalDocument): bool
    {
        if ($fiscalDocument->isNfe() && $fiscalDocument->isNfeAuthorized()) {
            return true;
        }

        if ($fiscalDocument->isNfse() && $fiscalDocument->isNfseAuthorized()) {
            return true;
        }

        return $this->buildPersistedFiscalAttachment($fiscalDocument, 'danfe', 'fiscal.pdf') instanceof EmailAttachment
            && $this->buildPersistedFiscalAttachment($fiscalDocument, 'xml', 'fiscal.xml') instanceof EmailAttachment;
    }

    private function refreshFiscalDocumentFromConsultation(FiscalDocument $fiscalDocument): void
    {
        if (empty($fiscalDocument->document_key)) {
            return;
        }

        if ($fiscalDocument->isNfse()) {
            app(ConsultNfseAction::class)->execute($fiscalDocument);

            return;
        }

        $action = app(ConsultNfeAction::class);
        $action->execute($fiscalDocument);
    }

    private function buildInvoicePdfAttachment(Invoice $invoice): EmailAttachment
    {
        $pdfAction = app(PrintInvoicePdfAction::class);
        $pdf = $pdfAction->execute($invoice);

        if (! is_string($pdf) || trim($pdf) === '' || $pdfAction->hasError()) {
            throw new \RuntimeException('Não foi possível gerar o PDF da fatura.');
        }

        $number = (string) ($invoice->invoice_number ?: $invoice->id);

        return new EmailAttachment(
            filename: "fatura-{$number}.pdf",
            contentBase64: $pdf,
            mimeType: 'application/pdf',
            kind: 'invoice_pdf',
        );
    }

    private function buildFiscalPdfAttachment(FiscalDocument $fiscalDocument): EmailAttachment
    {
        $number = (string) ($fiscalDocument->document_number ?: $fiscalDocument->id);
        $payloadPdf = $this->extractFiscalPdfBase64($fiscalDocument);

        if ($payloadPdf !== null) {
            return new EmailAttachment(
                filename: $fiscalDocument->isNfse() ? "nfse-{$number}.pdf" : "danfe-{$number}.pdf",
                contentBase64: $payloadPdf,
                mimeType: 'application/pdf',
                kind: 'fiscal_pdf',
            );
        }

        $persisted = $this->buildPersistedFiscalAttachment($fiscalDocument, 'danfe', "danfe-{$number}.pdf");

        if ($persisted instanceof EmailAttachment) {
            return $persisted;
        }

        if ($fiscalDocument->isNfse()) {
            $service = app(NfseDocumentService::class);
            $pdf = $service->pdf($fiscalDocument, 0);

            if (! is_string($pdf) || trim($pdf) === '') {
                throw new \RuntimeException("Não foi possível gerar o PDF fiscal do documento #{$number}.");
            }

            return new EmailAttachment(
                filename: "nfse-{$number}.pdf",
                contentBase64: $pdf,
                mimeType: 'application/pdf',
                kind: 'fiscal_pdf',
            );
        }

        $service = app(NfeDocumentService::class);
        $pdf = $service->danfe($fiscalDocument, 0);

        if (! is_string($pdf) || trim($pdf) === '') {
            throw new \RuntimeException("Não foi possível gerar a DANFE do documento #{$number}.");
        }

        return new EmailAttachment(
            filename: "danfe-{$number}.pdf",
            contentBase64: $pdf,
            mimeType: 'application/pdf',
            kind: 'fiscal_pdf',
        );
    }

    private function buildFiscalXmlAttachment(FiscalDocument $fiscalDocument): EmailAttachment
    {
        $number = (string) ($fiscalDocument->document_number ?: $fiscalDocument->id);
        $persisted = $this->buildPersistedFiscalAttachment($fiscalDocument, 'xml', "nf-{$number}.xml");

        if ($persisted instanceof EmailAttachment) {
            return $persisted;
        }

        $xmlBase64 = $this->extractFiscalXmlBase64($fiscalDocument);

        if ($xmlBase64 === null) {
            throw new \RuntimeException("Não foi possível localizar o XML do documento fiscal #{$number}.");
        }

        return new EmailAttachment(
            filename: "nf-{$number}.xml",
            contentBase64: $xmlBase64,
            mimeType: 'application/xml',
            kind: 'fiscal_xml',
        );
    }

    private function extractFiscalPdfBase64(FiscalDocument $fiscalDocument): ?string
    {
        $candidates = [
            Arr::get($fiscalDocument->nfe_payload, 'pdf'),
            Arr::get($fiscalDocument->nfe_payload, 'pdf_base64'),
            Arr::get($fiscalDocument->nfe_payload, 'danfe'),
            Arr::get($fiscalDocument->nfe_payload, 'danfe_base64'),
            Arr::get($fiscalDocument->nfse_payload, 'pdf'),
            Arr::get($fiscalDocument->nfse_payload, 'pdf_base64'),
            Arr::get($fiscalDocument->logs, 'pdf'),
            Arr::get($fiscalDocument->logs, 'pdf_base64'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $value = trim($candidate);

            if (base64_decode($value, true) !== false) {
                return $value;
            }
        }

        return null;
    }

    private function buildServiceOrderPdfAttachment(ServiceOrder $serviceOrder): EmailAttachment
    {
        $pdfAction = app(PrintServiceOrderPdfAction::class);
        $pdf = $pdfAction->execute($serviceOrder);

        if (! is_string($pdf) || trim($pdf) === '' || $pdfAction->hasError()) {
            $number = (string) ($serviceOrder->number ?: $serviceOrder->id);
            throw new \RuntimeException("Não foi possível gerar o PDF da ordem de serviço #{$number}.");
        }

        $number = (string) ($serviceOrder->number ?: $serviceOrder->id);

        return new EmailAttachment(
            filename: "ordem-servico-{$number}.pdf",
            contentBase64: $pdf,
            mimeType: 'application/pdf',
            kind: 'service_order_pdf',
        );
    }

    private function buildRequisitionPdfAttachment(Requisition $requisition): EmailAttachment
    {
        $pdfAction = app(PrintRequisitionPdfAction::class);
        $pdf = $pdfAction->execute($requisition);

        if (! is_string($pdf) || trim($pdf) === '' || $pdfAction->hasError()) {
            $number = (string) ($requisition->number ?: $requisition->id);
            throw new \RuntimeException("Não foi possível gerar o PDF da requisição #{$number}.");
        }

        $number = (string) ($requisition->number ?: $requisition->id);

        return new EmailAttachment(
            filename: "requisicao-{$number}.pdf",
            contentBase64: $pdf,
            mimeType: 'application/pdf',
            kind: 'requisition_pdf',
        );
    }

    private function buildPersistedFiscalAttachment(
        FiscalDocument $fiscalDocument,
        string $kind,
        string $fallbackFilename,
    ): ?EmailAttachment {
        if (! method_exists($fiscalDocument, 'attachmentsOfType')) {
            return null;
        }

        $record = $fiscalDocument->attachmentsOfType(AttachmentType::FISCAL_DOCUMENT)
            ->where('is_current', true)
            ->orderByDesc('version')
            ->get()
            ->first(function ($attachment) use ($kind): bool {
                return Str::lower((string) Arr::get($attachment->metadata, 'kind')) === $kind;
            });

        if (! $record) {
            return null;
        }

        if (! Storage::disk((string) $record->disk)->exists((string) $record->path)) {
            return null;
        }

        $binary = Storage::disk((string) $record->disk)->get((string) $record->path);

        return new EmailAttachment(
            filename: (string) ($record->original_name ?: $fallbackFilename),
            contentBase64: base64_encode($binary),
            mimeType: (string) ($record->mime_type ?: 'application/octet-stream'),
            kind: $kind,
        );
    }

    private function extractFiscalXmlBase64(FiscalDocument $fiscalDocument): ?string
    {
        $candidates = [
            Arr::get($fiscalDocument->nfe_payload, 'xml'),
            Arr::get($fiscalDocument->nfe_payload, 'xml_base64'),
            Arr::get($fiscalDocument->nfse_payload, 'xml'),
            Arr::get($fiscalDocument->nfse_payload, 'xml_base64'),
            Arr::get($fiscalDocument->logs, 'xml'),
            Arr::get($fiscalDocument->logs, 'xml_base64'),
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $value = trim($candidate);

            if (Str::startsWith($value, '<')) {
                return base64_encode($value);
            }

            if (base64_decode($value, true) !== false) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function parseEmails(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        return collect(preg_split('/[;,\r\n]+/', $raw) ?: [])
            ->map(fn ($item): string => trim((string) $item))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  string[]  ...$lists
     * @return string[]
     */
    private function mergeEmails(array ...$lists): array
    {
        return collect($lists)
            ->flatten()
            ->map(fn ($email): string => trim((string) $email))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }
}
