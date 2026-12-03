<?php

namespace Tests\Integration;

use App\Models\Company;
use App\Models\SefazDistributionDocument;
use App\Models\SefazDistributionReceipt;
use App\Services\Fiscal\Sefaz\DTO\DfeDistributionDocument;
use App\Services\Fiscal\Sefaz\SefazDistributionDocumentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Services\Fiscal\Sefaz\SefazDistributionIdentityTest;
use Tests\TestCase;

class SefazDistributionConcurrencyTest extends TestCase
{
    public function test_independent_mysql_connections_serialize_first_insertion_and_summary_full_updates(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requer configuração MySQL dedicada e pcntl.');
        }
        $this->assertSame('testing', app()->environment());
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $company = Company::factory()->create(['document_number' => '22345678000188']);
        $companyId = $company->id;
        Storage::fake('local');
        $children = [];
        // All workers start together; two also race on the same receipt fingerprint.
        $start = microtime(true) + 0.5;
        DB::disconnect();
        foreach (['summary', 'full', 'full', 'summary'] as $kind) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                try {
                    DB::purge();
                    while (microtime(true) < $start) {
                        usleep(1000);
                    }
                    app(SefazDistributionDocumentService::class)->persistFromDistribution(
                        Company::findOrFail($companyId),
                        new DfeDistributionDocument($kind === 'full' ? '102' : '100', $kind, $kind === 'full' ? SefazDistributionIdentityTest::fullXml() : SefazDistributionIdentityTest::summaryXml()),
                        'concurrency-batch.xml',
                    );
                    exit(0);
                } catch (\Throwable $exception) {
                    fwrite(STDERR, $exception->getMessage().PHP_EOL);
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
        }
        DB::purge();
        $document = SefazDistributionDocument::query()->where('company_id', $companyId)->sole();
        $this->assertTrue($document->full_xml_available);
        $this->assertSame('ready_to_import', $document->import_status->value);
        $this->assertSame(2, SefazDistributionReceipt::query()->where('company_id', $companyId)->count());
        $this->assertSame(2, $document->nsus()->count());
    }
}
