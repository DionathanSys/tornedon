<?php

namespace Tests\Feature\Services\ServiceOrder;

use App\Jobs\FinalizeServiceOrderPdfExportJob;
use App\Jobs\RenderServiceOrderPdfExportPartJob;
use App\Models\CompanyRole;
use App\Models\CompanyRoleAssignment;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderPdfExport;
use App\Models\User;
use App\Services\ServiceOrder\ServiceOrderPdfExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use ZipArchive;

class ServiceOrderPdfExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Bus::fake([RenderServiceOrderPdfExportPartJob::class, FinalizeServiceOrderPdfExportJob::class]);
    }

    public function test_100_orders_are_generated_as_four_pdfs_and_downloaded_without_base64(): void
    {
        $first = $this->order();
        config(['uploads.logo_disk' => 'local']);
        Storage::disk('local')->put('logos/company.png', $this->transparentPng(2000, 2000, 'Empresa'));
        $first->company->update(['logo_path' => 'logos/company.png']);
        $orders = ServiceOrder::factory()->count(99)->create([
            'company_id' => $first->company_id,
            'customer_id' => $first->customer_id,
            'created_by' => $first->created_by,
        ])->prepend($first);
        foreach ($orders as $index => $order) {
            $order->update(['customer_signature' => 'data:image/png;base64,'.base64_encode($this->transparentPng(1600, 600, (string) $index))]);
        }
        $service = app(ServiceOrderPdfExportService::class);
        $memoryLimit = ini_get('memory_limit');
        $export = $service->create($first->company_id, $first->created_by, $orders->modelKeys());

        $this->assertSame('pending', $export->status);
        $this->assertSame(4, $export->total_parts);
        $this->assertFalse(Storage::disk('local')->exists($export->directory()));
        Bus::assertChained([
            RenderServiceOrderPdfExportPartJob::class,
            RenderServiceOrderPdfExportPartJob::class,
            RenderServiceOrderPdfExportPartJob::class,
            RenderServiceOrderPdfExportPartJob::class,
            FinalizeServiceOrderPdfExportJob::class,
        ]);

        for ($part = 0; $part < 4; $part++) {
            (new RenderServiceOrderPdfExportPartJob($export->id, $part))->handle($service);
            Storage::disk('local')->assertExists($export->partPath($part));
        }
        (new FinalizeServiceOrderPdfExportJob($export->id))->handle($service);
        $export->refresh();

        $this->assertSame('completed', $export->status);
        $this->assertTrue($export->isDownloadAvailable());
        $this->assertEqualsWithDelta(now()->addDay()->timestamp, $export->download_expires_at->timestamp, 2);
        $this->assertFalse(Storage::disk('local')->directoryExists($export->directory().'/parts'));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->zip_path)));
        $this->assertSame(4, $zip->numFiles);
        for ($part = 0; $part < 4; $part++) {
            $this->assertSame(sprintf('ordens-servico-%03d.pdf', $part + 1), $zip->getNameIndex($part));
            $binary = $zip->getFromIndex($part);
            $this->assertStringStartsWith('%PDF-', $binary);
            $this->assertSame(25, preg_match_all('/\/Type\s*\/Page\b/', $binary));
        }
        $zip->close();

        $notification = $first->createdBy->notifications()->sole()->data;
        $this->assertSame('PDFs das ordens de serviço disponíveis', $notification['title']);
        $url = $notification['actions'][0]['url'];
        $response = $this->actingAs($first->createdBy)->get($url)->assertOk()->assertDownload('ordens-servico-detalhadas-'.$export->id.'.zip');
        $this->assertSame(Storage::disk('local')->get($export->zip_path), $response->streamedContent());
        $this->assertSame($memoryLimit, ini_get('memory_limit'));
    }

    public function test_custom_group_size_and_short_last_part_preserve_selection_order(): void
    {
        $first = $this->order();
        $orders = ServiceOrder::factory()->count(2)->create([
            'company_id' => $first->company_id, 'created_by' => $first->created_by,
        ])->prepend($first);
        $ids = array_reverse($orders->modelKeys());
        $service = app(ServiceOrderPdfExportService::class);
        $export = $service->create($first->company_id, $first->created_by, $ids, 2);
        $this->assertSame($ids, $export->order_ids);
        $this->assertSame(2, $export->total_parts);

        $service->renderPart($export->id, 0);
        $service->renderPart($export->id, 1);
        $this->assertSame(2, preg_match_all('/\/Type\s*\/Page\b/', Storage::disk('local')->get($export->partPath(0))));
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b/', Storage::disk('local')->get($export->partPath(1))));
    }

    public function test_group_size_must_be_between_one_and_25(): void
    {
        $order = $this->order();
        $service = app(ServiceOrderPdfExportService::class);
        foreach ([0, 26] as $size) {
            try {
                $service->create($order->company_id, $order->created_by, [$order->id], $size);
                $this->fail('A quantidade inválida deveria ser rejeitada.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('orders_per_pdf', $exception->errors());
            }
        }
        $this->assertDatabaseCount('service_order_pdf_exports', 0);
        $this->assertSame(1, $service->create($order->company_id, $order->created_by, [$order->id], 1)->orders_per_pdf);
    }

    public function test_orders_from_another_tenant_cannot_be_exported(): void
    {
        $order = $this->order();
        $other = ServiceOrder::factory()->create();
        $this->expectException(HttpException::class);
        app(ServiceOrderPdfExportService::class)->create($order->company_id, $order->created_by, [$order->id, $other->id]);
    }

    public function test_download_requires_signature_owner_membership_and_unexpired_export(): void
    {
        $order = $this->order();
        $export = $this->readyExport($order);
        $url = $this->downloadUrl($export);

        $this->actingAs($order->createdBy)->get(route('service-order-pdf-exports.download', $export))->assertForbidden();
        $other = User::factory()->create();
        $other->companies()->attach($order->company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($other)->get($url)->assertForbidden();

        $this->actingAs($order->createdBy)->get($url)->assertOk();
        $order->createdBy->companies()->updateExistingPivot($order->company_id, ['is_active' => false]);
        $this->get($url)->assertForbidden();
        $order->createdBy->companies()->updateExistingPivot($order->company_id, ['is_active' => true]);
        $export->update(['download_expires_at' => now()->subSecond()]);
        $this->get($url)->assertGone();
    }

    public function test_role_revocation_blocks_download_and_queued_rendering(): void
    {
        $order = $this->order();
        $user = $order->createdBy;
        $user->companies()->updateExistingPivot($order->company_id, ['access_mode' => 'roles']);
        $role = CompanyRole::query()->create([
            'company_id' => $order->company_id, 'name' => 'Exportador', 'is_active' => true,
            'permissions' => ['service_orders.view' => 'own', 'service_orders.export' => 'own'],
            'panels' => ['admin'],
        ]);
        CompanyRoleAssignment::query()->create([
            'company_id' => $order->company_id, 'user_id' => $user->id,
            'company_role_id' => $role->id, 'is_active' => true, 'granted_by' => $user->id,
        ]);
        $export = $this->readyExport($order);
        $this->actingAs($user)->get($this->downloadUrl($export))->assertOk();
        $role->update(['permissions' => ['service_orders.view' => 'own']]);
        $this->get($this->downloadUrl($export))->assertForbidden();

        $export->update(['status' => 'pending']);
        $this->expectException(HttpException::class);
        app(ServiceOrderPdfExportService::class)->renderPart($export->id, 0);
    }

    public function test_failed_job_removes_partial_files_and_notifies_only_once(): void
    {
        $order = $this->order();
        $service = app(ServiceOrderPdfExportService::class);
        $export = $service->create($order->company_id, $order->created_by, [$order->id]);
        Storage::disk('local')->put($export->partPath(0), 'partial');
        $job = new RenderServiceOrderPdfExportPartJob($export->id, 0);
        $job->failed(new RuntimeException('Falha de renderização'));
        $job->failed(new RuntimeException('Repetição'));

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertFalse(Storage::disk('local')->directoryExists($export->directory()));
        $this->assertSame(1, $order->createdBy->notifications()->count());
        $service->renderPart($export->id, 0);
        $service->finalize($export->id);
        $this->assertFalse($export->fresh()->isDownloadAvailable());
    }

    public function test_missing_part_prevents_publishing_an_incomplete_zip(): void
    {
        $order = $this->order();
        $service = app(ServiceOrderPdfExportService::class);
        $export = $service->create($order->company_id, $order->created_by, [$order->id]);
        $job = new FinalizeServiceOrderPdfExportJob($export->id);

        try {
            $job->handle($service);
            $this->fail('Não deveria publicar um ZIP incompleto.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }

        $this->assertSame('failed', $export->fresh()->status);
        $this->assertNull($export->fresh()->zip_path);
        $this->assertSame('Falha na exportação das ordens de serviço', $order->createdBy->notifications()->sole()->data['title']);
    }

    public function test_cleanup_removes_expired_and_abandoned_exports_but_preserves_available_zip(): void
    {
        $order = $this->order();
        $available = $this->readyExport($order);
        $expired = $this->readyExport($order);
        $expired->update(['download_expires_at' => now()->subMinute()]);
        $abandoned = app(ServiceOrderPdfExportService::class)->create($order->company_id, $order->created_by, [$order->id]);
        $abandoned->update(['updated_at' => now()->subDays(2)]);
        Storage::disk('local')->put($abandoned->partPath(0), 'partial');

        $this->artisan('service-order-pdf-exports:prune-expired')->assertSuccessful();

        $this->assertSame('expired', $expired->fresh()->status);
        $this->assertSame('expired', $abandoned->fresh()->status);
        $this->assertFalse(Storage::disk('local')->directoryExists($expired->directory()));
        $this->assertFalse(Storage::disk('local')->directoryExists($abandoned->directory()));
        Storage::disk('local')->assertExists($available->zip_path);
        $this->assertTrue($available->fresh()->isDownloadAvailable());
    }

    private function order(): ServiceOrder
    {
        $order = ServiceOrder::factory()->create();
        $order->createdBy->companies()->attach($order->company, ['role' => 'admin', 'is_active' => true]);

        return $order;
    }

    private function transparentPng(int $width, int $height, string $text): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, 127));
        imagestring($image, 5, 20, 20, $text, imagecolorallocatealpha($image, 0, 0, 0, 0));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        return $contents;
    }

    private function readyExport(ServiceOrder $order): ServiceOrderPdfExport
    {
        $export = app(ServiceOrderPdfExportService::class)->create($order->company_id, $order->created_by, [$order->id]);
        $path = $export->directory().'/ordens-servico-detalhadas.zip';
        Storage::disk('local')->put($path, 'ZIP de teste');
        $export->update(['status' => 'completed', 'zip_path' => $path, 'download_expires_at' => now()->addDay()]);

        return $export;
    }

    private function downloadUrl(ServiceOrderPdfExport $export): string
    {
        return URL::temporarySignedRoute('service-order-pdf-exports.download', now()->addDay(), ['export' => $export->id]);
    }
}
