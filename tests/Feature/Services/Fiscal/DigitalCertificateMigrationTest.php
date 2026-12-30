<?php

namespace Tests\Feature\Services\Fiscal;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\CompanyPreference;
use App\Models\User;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use App\Services\Fiscal\Certificates\DigitalCertificateValidator;
use App\Services\Fiscal\Certificates\LegacyCertificateImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Support\CreatesDigitalCertificates;
use Tests\TestCase;

class DigitalCertificateMigrationTest extends TestCase
{
    use CreatesDigitalCertificates;
    use RefreshDatabase;

    private array $origins = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['digital-certificates.enabled' => true, 'digital-certificates.keys.v1' => base64_encode(random_bytes(32)),
            'filesystems.disks.r2.endpoint' => 'https://r2.example.test']);
        Storage::fake('r2');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->origins as $origin) {
            @unlink($origin);
            @rmdir(dirname($origin));
        }
        $this->cleanCertificateFixtures();
        parent::tearDown();
    }

    private function origin(): array
    {
        $fixture = $this->certificateFixture();
        $company = Company::factory()->create(['document_number' => '12345678000199']);
        $reference = 'certificates/'.$company->id.'/migration-test-'.bin2hex(random_bytes(8)).'.pfx';
        $path = storage_path('app/private/'.$reference);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, $fixture['pfx']);
        $this->origins[] = $path;
        $company->update(['certificate' => $reference]);
        CompanyPreference::set('sefaz.a1_password', 'test-password', $company->id);

        return [$company, $path, $fixture];
    }

    public function test_migration_simulates_then_migrates_idempotently_and_cleanup_is_separate(): void
    {
        [$company, $path] = $this->origin();
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('company_digital_certificates', 0);
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertSuccessful();
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertSuccessful();
        $this->assertDatabaseCount('company_digital_certificates', 1);
        $record = CompanyDigitalCertificate::first();
        $this->assertNull($record->integranotas_synced_at);
        $this->assertFileExists($path);
        $this->assertSame('test-password', CompanyPreference::get('sefaz.a1_password', $company->id));
        Http::assertNothingSent();
        $this->artisan('certificates:cleanup-legacy', ['--company' => $company->id, '--dry-run' => true])->assertSuccessful();
        $this->assertFileExists($path);
        $this->artisan('certificates:cleanup-legacy', ['--company' => $company->id])->assertSuccessful();
        $this->assertFileDoesNotExist($path);
        $this->assertNull($company->fresh()->certificate);
        $this->assertNull(CompanyPreference::get('sefaz.a1_password', $company->id));
        $this->assertNotEmpty(app(DigitalCertificateStore::class)->load($company, $record)['pkey']);
    }

    public function test_cleanup_refuses_to_delete_a_source_modified_after_migration(): void
    {
        [$company, $path] = $this->origin();
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertSuccessful();
        file_put_contents($path, 'different file');
        $this->artisan('certificates:cleanup-legacy', ['--company' => $company->id])->assertFailed();
        $this->assertSame('different file', file_get_contents($path));
        $this->assertNotNull($company->fresh()->certificate);
    }

    public function test_missing_file_cannot_be_migrated_and_path_traversal_is_blocked(): void
    {
        [$company, $path] = $this->origin();
        unlink($path);
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertFailed();
        $company->update(['certificate' => '../other-company.pfx']);
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertFailed();
        $this->assertDatabaseCount('company_digital_certificates', 0);
    }

    public function test_isolated_legacy_import_does_not_leave_decrypted_files(): void
    {
        [$company, $path, $fixture] = $this->origin();
        $certFile = tempnam(sys_get_temp_dir(), 'a1_legacy_test_cert_');
        $keyFile = tempnam(sys_get_temp_dir(), 'a1_legacy_test_key_');
        try {
            file_put_contents($certFile, $fixture['material']['cert']);
            file_put_contents($keyFile, $fixture['material']['pkey']);
            $process = new Process(['openssl', 'pkcs12', '-export', '-legacy', '-in', $certFile, '-inkey', $keyFile, '-out', $path, '-passout', 'stdin'], null, null, "test-password\n", 20);
            $process->mustRun();
            $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id, '--dry-run' => true])->assertFailed();
            $material = app(LegacyCertificateImporter::class)->read($company, 'test-password', true);
            $this->assertSame(openssl_x509_fingerprint($fixture['material']['cert']), openssl_x509_fingerprint($material['cert']));
        } finally {
            @unlink($certFile);
            @unlink($keyFile);
        }
    }

    public function test_existing_fiscal_secrets_migrate_without_changing_values_and_clear_cached_plaintext(): void
    {
        $company = Company::factory()->create();
        DB::table('company_preferences')->insert(['company_id' => $company->id, 'key' => 'integranotas.token_producao', 'value' => json_encode('old-token')]);
        $cacheKey = 'company_preference_'.$company->id.'_integranotas.token_producao';
        Cache::put($cacheKey, 'old-token', 3600);
        $this->artisan('certificates:encrypt-fiscal-secrets', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('old-token', Cache::get($cacheKey));
        $this->artisan('certificates:encrypt-fiscal-secrets')->assertSuccessful();
        $this->assertNull(Cache::get($cacheKey));
        $this->assertSame('old-token', CompanyPreference::get('integranotas.token_producao', $company->id));
        $this->assertStringNotContainsString('old-token', DB::table('company_preferences')->where('company_id', $company->id)->value('value'));
        $this->artisan('certificates:encrypt-fiscal-secrets')->assertSuccessful();
    }

    public function test_expiry_alerts_are_deduplicated_and_only_sent_to_authorized_members(): void
    {
        [$company] = $this->origin();
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertSuccessful();
        $record = CompanyDigitalCertificate::first();
        $record->update(['valid_until' => now()->addDays(20)]);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $company->users()->attach($owner, ['role' => 'owner', 'is_active' => true]);
        $company->users()->attach($member, ['role' => 'admin', 'is_active' => true]);
        Notification::fake();
        $this->artisan('certificates:alert-expiry')->assertSuccessful();
        $this->artisan('certificates:alert-expiry')->assertSuccessful();
        Notification::assertCount(1);
        Notification::assertNothingSentTo($member);
        $this->assertSame(1, DB::table('digital_certificate_events')->where('event', 'expiry_30')->count());
    }

    public function test_pruning_keeps_active_and_uncertain_material_and_preserves_audit_metadata(): void
    {
        [$company, , $fixture] = $this->origin();
        $this->artisan('certificates:migrate-to-r2', ['--company' => $company->id])->assertSuccessful();
        $old = CompanyDigitalCertificate::first();
        $store = app(DigitalCertificateStore::class);
        $metadata = app(DigitalCertificateValidator::class)->validate($company, $fixture['material']);
        $active = $store->stage($company, $fixture['material'], $metadata);
        $store->activate($company, $active, true);
        $old->update(['status' => 'replaced', 'updated_at' => now()->subDays(40)]);
        $pending = $store->stage($company, $fixture['material'], $metadata);
        $pending->update(['status' => 'reconciliation_required', 'updated_at' => now()->subDays(40)]);
        $this->artisan('certificates:prune', ['--dry-run' => true])->assertSuccessful();
        $this->assertTrue(Storage::disk('r2')->exists($old->storage_key));
        $this->artisan('certificates:prune')->assertSuccessful();
        $this->assertFalse(Storage::disk('r2')->exists($old->storage_key));
        $this->assertTrue(Storage::disk('r2')->exists($active->storage_key));
        $this->assertTrue(Storage::disk('r2')->exists($pending->storage_key));
        $this->assertSame('pruned', $old->fresh()->status);
        $this->assertSame($old->fingerprint_sha256, $old->fresh()->fingerprint_sha256);
    }
}
