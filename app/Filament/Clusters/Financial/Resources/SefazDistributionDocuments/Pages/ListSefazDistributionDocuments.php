<?php

namespace App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\Pages;

use App\Filament\Clusters\Financial\Resources\SefazDistributionDocuments\SefazDistributionDocumentResource;
use App\Filament\Clusters\Financial\Resources\SefazDistributionNsus\SefazDistributionNsuResource;
use App\Services\Fiscal\Sefaz\SefazUploadedXmlService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class ListSefazDistributionDocuments extends ListRecords
{
    protected static string $resource = SefazDistributionDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('manageNsus')->label('Gestão de NSUs')->icon('heroicon-o-queue-list')
                ->url(SefazDistributionNsuResource::getUrl()),
            Action::make('uploadXml')
                ->label('Upload XML')
                ->icon('heroicon-o-arrow-up-tray')
                ->modalHeading('Registrar XMLs na inbox de DF-e')
                ->form([
                    FileUpload::make('xml_file')
                        ->label('Arquivos XML')
                        ->multiple()
                        ->storeFileNamesIn('xml_file_names')
                        ->acceptedFileTypes(['application/xml', 'text/xml', 'text/plain'])
                        ->disk('local')
                        ->directory('sefaz/distribution/uploads')
                        ->visibility('private')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $company = Filament::getTenant();

                    if (! $company) {
                        throw new \RuntimeException('Não foi possível identificar a empresa ativa para registrar o XML.');
                    }

                    $registered = 0;
                    $errors = [];

                    foreach ($data['xml_file'] ?? [] as $path) {
                        $filename = $data['xml_file_names'][$path] ?? basename($path);

                        try {
                            if (! Storage::disk('local')->exists($path)) {
                                throw new InvalidArgumentException('O arquivo XML enviado não foi encontrado no storage temporário.');
                            }

                            $xml = Storage::disk('local')->get($path);
                            app(SefazUploadedXmlService::class)->register($company, $xml, $filename);
                            $registered++;
                        } catch (InvalidArgumentException $exception) {
                            $errors[] = $filename.': '.$exception->getMessage();
                        } catch (Throwable $exception) {
                            report($exception);
                            $errors[] = $filename.': Não foi possível registrar o XML. Tente novamente.';
                        } finally {
                            Storage::disk('local')->delete($path);
                        }
                    }

                    $notification = Notification::make()
                        ->title('Upload de XMLs concluído')
                        ->body(implode("\n", [
                            "XMLs registrados: {$registered}. Arquivos não registrados: ".count($errors).'.',
                            ...$errors,
                        ]));

                    if ($errors === []) {
                        $notification->success();
                    } elseif ($registered > 0) {
                        $notification->warning()->persistent();
                    } else {
                        $notification->danger()->persistent();
                    }

                    $notification->send();
                }),
        ];
    }
}
