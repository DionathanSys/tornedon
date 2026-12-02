<?php

namespace Tests\Feature\Services\ServiceOrder;

use App\Models\ServiceOrder;
use App\Services\ServiceOrder\Support\ServiceOrderPdfDataFormatter;
use App\Services\ServiceOrder\Support\ServiceOrderPdfImageOptimizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ServiceOrderPdfImageOptimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_logo_and_signature_are_resized_with_transparency_without_changing_originals(): void
    {
        Storage::fake('pdf-logos');
        config(['uploads.logo_disk' => 'pdf-logos']);
        $logo = $this->transparentPng(2000, 1000);
        $signature = 'data:image/png;base64,'.base64_encode($this->transparentPng(2000, 600));
        Storage::disk('pdf-logos')->put('logo.png', $logo);
        $order = ServiceOrder::factory()->create(['customer_signature' => $signature]);
        $order->company->update(['logo_path' => 'logo.png']);

        $formatter = app(ServiceOrderPdfDataFormatter::class);
        $data = $formatter->format($order);

        $this->assertImage($data['company_logo'], 174, 87);
        $this->assertImage($data['customer_signature'], 520, 156);
        $this->assertSame($logo, Storage::disk('pdf-logos')->get('logo.png'));
        $this->assertSame($signature, $order->fresh()->customer_signature);

        // The same formatter reuses the logo even if storage is no longer available.
        Storage::disk('pdf-logos')->delete('logo.png');
        $this->assertSame($data['company_logo'], $formatter->format($order)['company_logo']);
        $this->assertNull(app(ServiceOrderPdfDataFormatter::class)->format($order)['company_logo']);
    }

    public function test_small_or_unsupported_images_are_preserved(): void
    {
        $optimizer = app(ServiceOrderPdfImageOptimizer::class);
        $small = 'data:image/png;base64,'.base64_encode($this->transparentPng(100, 40));
        $svg = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>');

        foreach ([null, '', $small, $svg, 'data:image/png;base64,invalid!', 'data:image/png;base64,'.base64_encode('invalid')] as $source) {
            $this->assertSame($source, $optimizer->resizeDataUri($source, 520, 220));
        }
    }

    public function test_batch_pdf_renders_57_orders_with_large_transparent_images_and_no_photos(): void
    {
        Storage::fake('pdf-logos');
        config(['uploads.logo_disk' => 'pdf-logos']);
        Storage::disk('pdf-logos')->put('logo.png', $this->transparentPng(2000, 2000));
        $first = ServiceOrder::factory()->create();
        $first->company->update(['logo_path' => 'logo.png']);
        $orders = ServiceOrder::factory()->count(56)->create([
            'company_id' => $first->company_id,
            'customer_id' => $first->customer_id,
            'created_by' => $first->created_by,
        ])->prepend($first);
        $orders->load(['company', 'customer', 'equipment', 'technician', 'supervisor', 'salesperson', 'items.service', 'requisition.items.product']);
        $formatter = app(ServiceOrderPdfDataFormatter::class);
        $documents = [];

        foreach ($orders as $index => $order) {
            $order->customer_signature = 'data:image/png;base64,'.base64_encode($this->transparentPng(1600, 600, (string) $index));
            $data = $formatter->format($order);
            $this->assertSame([], $data['service_photos']);
            $documents[] = ['record' => $order, 'pdfData' => $data];
        }

        $pdf = Pdf::loadView('pdf.service-order-batch', ['documents' => $documents])->setPaper('a4');

        $this->assertStringStartsWith('%PDF-', $pdf->output());
        $this->assertSame(57, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }

    private function transparentPng(int $width, int $height, string $text = 'Assinatura'): string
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

    private function assertImage(string $source, int $width, int $height): void
    {
        $contents = base64_decode(explode(',', $source, 2)[1]);
        $dimensions = getimagesizefromstring($contents);
        $this->assertSame($width, $dimensions[0]);
        $this->assertSame($height, $dimensions[1]);
        $image = imagecreatefromstring($contents);
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 0, 0))['alpha']);
        imagedestroy($image);
    }
}
