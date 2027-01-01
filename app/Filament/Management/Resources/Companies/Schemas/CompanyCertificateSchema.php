<?php

namespace App\Filament\Management\Resources\Companies\Schemas;

use App\Filament\Management\Resources\Companies\Support\CompanyCertificateOverview;
use App\Models\Company;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;

class CompanyCertificateSchema
{
    public static function make(): Section
    {
        return Section::make('Certificado digital A1')
            ->description('Acompanhamento do certificado usado no DF-e e dos registros de envio à IntegraNotas. Informações locais, sem consulta automática ao R2 ou aos serviços fiscais.')
            ->icon('heroicon-o-shield-check')
            ->visible(fn (?Company $record): bool => $record?->exists ?? false)
            ->columnSpanFull()
            ->columns(3)
            ->schema([
                TextEntry::make('certificate_overview.status')
                    ->label('Situação do certificado ativo')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::status($record))
                    ->formatStateUsing(fn (string $state): string => CompanyCertificateOverview::labels()[$state])
                    ->badge()->color(fn (string $state): string => CompanyCertificateOverview::color($state)),
                TextEntry::make('certificate_overview.valid_until')
                    ->label('Válido até')
                    ->state(fn (Company $record) => $record->activeDigitalCertificate?->valid_until)
                    ->dateTime('d/m/Y H:i')->placeholder('Sem certificado ativo'),
                TextEntry::make('certificate_overview.remaining')
                    ->label('Prazo de validade')
                    ->state(function (Company $record): string {
                        $certificate = $record->activeDigitalCertificate;
                        if (! $certificate) {
                            return '—';
                        }
                        if ($certificate->valid_until->lte(now())) {
                            return 'Certificado vencido';
                        }

                        return (int) ceil(now()->diffInDays($certificate->valid_until, false)).' dia(s) até o vencimento';
                    }),
                TextEntry::make('certificate_overview.holder')
                    ->label('Titular')->state(fn (Company $record) => $record->activeDigitalCertificate?->holder_name)->placeholder('—'),
                TextEntry::make('certificate_overview.document')
                    ->label('CNPJ do certificado')->state(fn (Company $record) => $record->activeDigitalCertificate?->holder_document)->placeholder('—'),
                TextEntry::make('certificate_overview.issuer')
                    ->label('Autoridade certificadora')->state(fn (Company $record) => $record->activeDigitalCertificate?->issuer)->placeholder('—'),
                TextEntry::make('certificate_overview.valid_from')
                    ->label('Válido desde')->state(fn (Company $record) => $record->activeDigitalCertificate?->valid_from)
                    ->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('certificate_overview.activated_at')
                    ->label('Ativado no sistema em')->state(fn (Company $record) => $record->activeDigitalCertificate?->activated_at)
                    ->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('certificate_overview.pending')
                    ->label('Atualização em andamento')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::pendingLabel($record))
                    ->badge()->color(fn (Company $record): string => $record->pendingDigitalCertificate ? 'warning' : 'gray')
                    ->helperText('Uma atualização pendente não substitui a versão ativa até a confirmação.'),
                TextEntry::make('certificate_overview.synchronization')
                    ->label('Último envio confirmado à IntegraNotas')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::synchronization($record))
                    ->columnSpanFull(),
                TextEntry::make('certificate_overview.last_attempt')
                    ->label('Última versão / tentativa')
                    ->state(fn (Company $record): string => CompanyCertificateOverview::lifecycleLabel($record->latestDigitalCertificate)),
                TextEntry::make('certificate_overview.last_attempt_at')
                    ->label('Registrada em')->state(fn (Company $record) => $record->latestDigitalCertificate?->created_at)
                    ->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('certificate_overview.legacy')
                    ->label('Referência anterior')
                    ->state(fn (Company $record): string => filled($record->certificate)
                        ? 'Cadastro antigo ainda presente; sua existência não confirma um certificado válido.'
                        : 'Sem referência antiga.'),
            ]);
    }
}
