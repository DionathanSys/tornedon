<?php

namespace Tests\Feature\Services\Fiscal;

use App\Models\Company;
use App\Models\CompanyDigitalCertificate;
use App\Models\CompanyPreference;
use App\Services\Fiscal\Certificates\CertificateDocument;
use App\Services\Fiscal\Certificates\CertificateException;
use App\Services\Fiscal\Certificates\DigitalCertificateEncryption;
use App\Services\Fiscal\Certificates\DigitalCertificateRotation;
use App\Services\Fiscal\Certificates\DigitalCertificateStore;
use App\Services\Fiscal\Certificates\DigitalCertificateValidator;
use App\Services\Fiscal\IntegranotasRateLimiter;
use App\Services\Fiscal\Sefaz\CompanySefazCertificateService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CreatesDigitalCertificates;
use Tests\TestCase;

class DigitalCertificateTest extends TestCase
{
    use CreatesDigitalCertificates;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['digital-certificates.enabled' => true, 'digital-certificates.keys.v1' => base64_encode(random_bytes(32)),
            'filesystems.disks.r2.endpoint' => 'https://r2.example.test']);
        Storage::fake('r2');
        Http::preventStrayRequests();
        $this->mock(IntegranotasRateLimiter::class, function ($mock) {
            $mock->shouldReceive('run')->andReturnUsing(fn ($token, $bucket, $key, $callback) => $callback());
        });
    }

    protected function tearDown(): void
    {
        $this->cleanCertificateFixtures();
        parent::tearDown();
    }

    private function company(): Company
    {
        $company = Company::factory()->create(['document_number' => '12345678000199']);
        CompanyPreference::set('integranotas.ambiente', 1, $company->id);
        CompanyPreference::set('integranotas.token_producao', 'test-token', $company->id);

        return $company;
    }

    public function test_rotation_uses_only_configured_environment_and_encrypted_r2_and_loads_for_sefaz(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        Http::fake(function ($request, array $options) {
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(60, $options['timeout']);

            return Http::response(['sucesso' => true, 'codigo' => 200]);
        });
        $record = app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
        $this->assertSame('active', $record->status);
        $this->assertSame($record->id, $company->fresh()->active_digital_certificate_id);
        $ciphertext = Storage::disk('r2')->get($record->storage_key);
        $this->assertStringNotContainsString('PRIVATE KEY', $ciphertext);
        $this->assertStringNotContainsString('test-password', json_encode($record->getAttributes()));
        $loaded = app(CompanySefazCertificateService::class)->loadForCompany($company);
        $this->assertSame($fixture['material']['cert'], $loaded['certificate_pem']);
        $this->assertArrayNotHasKey('password', $loaded);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.integranotas.com.br/v1/certificado' &&
            $request->hasHeader('Authorization', 'test-token') && $request['senha'] === 'test-password' &&
            base64_decode($request['certificado']) === $fixture['pfx']);
    }

    public function test_uncertain_result_preserves_previous_active_and_can_be_explicitly_resumed(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        $rotation = app(DigitalCertificateRotation::class);
        Http::fake(['*' => Http::sequence()->push(['sucesso' => true, 'codigo' => 200])->pushStatus(503)->push(['sucesso' => true, 'codigo' => 200])]);
        $old = $rotation->rotate($company, $fixture['pfx'], 'test-password', 1);
        try {
            $rotation->rotate($company, $fixture['pfx'], 'test-password', 1);
            $this->fail('Expected uncertain result');
        } catch (CertificateException) {
            $this->assertSame($old->id, $company->fresh()->active_digital_certificate_id);
            $this->assertSame(1, CompanyDigitalCertificate::where('status', 'reconciliation_required')->count());
        }
        $new = $rotation->resume($company);
        $this->assertSame($new->id, $company->fresh()->active_digital_certificate_id);
        $this->assertSame('replaced', $old->fresh()->status);
        Http::assertSentCount(3);
    }

    public function test_http_200_business_error_does_not_activate(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        Http::fake(['*' => Http::response(['sucesso' => false, 'codigo' => 5001, 'mensagem' => 'SECRET SHOULD NEVER SURFACE'])]);
        try {
            app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
            $this->fail('Expected rejection');
        } catch (CertificateException $e) {
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
            $this->assertNull($company->fresh()->active_digital_certificate_id);
            $this->assertSame('failed', CompanyDigitalCertificate::first()->status);
        }
    }

    public function test_wrong_password_and_wrong_document_never_contact_provider(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        foreach (['wrong', 'test-password'] as $password) {
            if ($password === 'test-password') {
                $company->update(['document_number' => '12345678000270']);
            }
            try {
                app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], $password, 1);
                $this->fail('Expected invalid input');
            } catch (CertificateException) {
                Http::assertNothingSent();
                $this->assertDatabaseCount('company_digital_certificates', 0);
            }
        }
    }

    public function test_cnpj_is_read_from_oid_and_not_faked_common_name(): void
    {
        $fixture = $this->certificateFixture();
        $this->assertSame('12345678000199', app(CertificateDocument::class)->cnpj($fixture['material']['cert']));
        $withoutOid = $this->certificateFixture(withDocument: false);
        $this->assertNull(app(CertificateDocument::class)->cnpj($withoutOid['material']['cert']));
    }

    public function test_chain_must_be_trusted_and_expired_certificates_are_rejected(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        $this->certificateFixture('12345678000199'); // another root, not the original trust anchor
        try {
            app(DigitalCertificateValidator::class)->validate($company, $fixture['material']);
            $this->fail('Expected untrusted chain');
        } catch (CertificateException $e) {
            $this->assertStringContainsString('cadeia', $e->getMessage());
        }
        $expired = $this->certificateFixture(days: 0);
        $this->expectException(CertificateException::class);
        app(DigitalCertificateValidator::class)->validate($company, $expired['material']);
    }

    public function test_ciphertext_cannot_be_moved_between_tenants_or_modified(): void
    {
        $crypto = app(DigitalCertificateEncryption::class);
        $envelope = $crypto->encrypt(['pkey' => 'private'], 'company-one:uuid');
        foreach (['company-two:uuid', 'company-one:different-uuid'] as $context) {
            try {
                $crypto->decrypt($envelope['payload'], $envelope['encrypted_data_key'], 'v1', $context);
                $this->fail('Expected authentication failure');
            } catch (CertificateException) {
                $this->assertTrue(true);
            }
        }
        $envelope['payload'][45] = $envelope['payload'][45] === 'A' ? 'B' : 'A';
        $this->expectException(CertificateException::class);
        $crypto->decrypt($envelope['payload'], $envelope['encrypted_data_key'], 'v1', 'company-one:uuid');
    }

    public function test_concurrent_update_and_environment_changes_are_blocked(): void
    {
        $company = $this->company();
        $lock = Cache::lock('digital-certificate:'.$company->id, 1200);
        $this->assertTrue($lock->get());
        try {
            app(DigitalCertificateRotation::class)->rotate($company, 'invalid', 'password', 1);
            $this->fail('Expected lock failure');
        } catch (CertificateException $e) {
            $this->assertStringContainsString('andamento', $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->expectException(CertificateException::class);
        app(DigitalCertificateRotation::class)->rotate($company, 'invalid', 'password', 2);
    }

    public function test_r2_failure_does_not_call_remote_and_runtime_never_uses_legacy_file(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        Storage::disk('r2')->put('unrelated', 'something');
        config(['digital-certificates.keys.v1' => 'invalid']);
        try {
            app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
            $this->fail('Expected preparation failure');
        } catch (CertificateException) {
            Http::assertNothingSent();
        }
        $company->update(['certificate' => 'certificates/'.$company->id.'/old.pfx']);
        $this->expectException(CertificateException::class);
        app(CompanySefazCertificateService::class)->loadForCompany($company);
    }

    public function test_failed_r2_write_is_sanitized_and_does_not_send_certificate(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('put')->once()->andThrow(new \RuntimeException('sensitive-storage-error'));
        $disk->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('r2')->andReturn($disk);
        try {
            app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
            $this->fail('Expected storage failure');
        } catch (CertificateException $e) {
            $this->assertStringNotContainsString('sensitive-storage-error', $e->getMessage());
            $this->assertDatabaseCount('company_digital_certificates', 0);
            Http::assertNothingSent();
        }
    }

    public function test_database_failure_after_remote_acceptance_keeps_durable_pending_record(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        Http::fake(['*' => Http::response(['sucesso' => true, 'codigo' => 200])]);
        $old = app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
        $fail = true;
        Company::updating(function ($record) use (&$fail): void {
            if ($fail && $record->isDirty('active_digital_certificate_id')) {
                $fail = false;
                throw new \RuntimeException('database failure');
            }
        });
        try {
            app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
            $this->fail('Expected database failure');
        } catch (\RuntimeException) {
            $this->assertSame($old->id, $company->fresh()->active_digital_certificate_id);
            $this->assertSame(1, CompanyDigitalCertificate::where('status', 'reconciliation_required')->count());
        }
        $resumed = app(DigitalCertificateRotation::class)->resume($company);
        $this->assertSame($resumed->id, $company->fresh()->active_digital_certificate_id);
    }

    public function test_only_explicit_homologation_is_used_and_metadata_does_not_activate_anything(): void
    {
        $company = $this->company();
        CompanyPreference::set('integranotas.ambiente', 2, $company->id);
        CompanyPreference::set('integranotas.token_homologacao', 'hom-token', $company->id);
        Http::fake(['https://hom-api.integranotas.com.br/v1/certificado' => Http::response(['sucesso' => true, 'codigo' => 200, 'validade' => '2027-10-10 00:00:00'])]);
        $this->artisan('certificates:remote-status', ['--company' => $company->id])->assertSuccessful();
        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === 'https://hom-api.integranotas.com.br/v1/certificado' && $request->hasHeader('Authorization', 'hom-token'));
        $this->assertDatabaseCount('company_digital_certificates', 0);
        $this->assertNull($company->fresh()->active_digital_certificate_id);
    }

    public function test_master_key_rotation_keeps_r2_material_readable_without_reencrypting_object(): void
    {
        $fixture = $this->certificateFixture();
        $company = $this->company();
        Http::fake(['*' => Http::response(['sucesso' => true, 'codigo' => 200])]);
        $record = app(DigitalCertificateRotation::class)->rotate($company, $fixture['pfx'], 'test-password', 1);
        $before = Storage::disk('r2')->get($record->storage_key);
        config(['digital-certificates.keys.v2' => base64_encode(random_bytes(32))]);
        $this->artisan('certificates:rotate-key', ['--to' => 'v2', '--dry-run' => true])->assertSuccessful();
        $this->assertSame('v1', $record->fresh()->key_version);
        $this->artisan('certificates:rotate-key', ['--to' => 'v2'])->assertSuccessful();
        config(['digital-certificates.keys.v1' => null]);
        $material = app(DigitalCertificateStore::class)->load($company, $record->fresh());
        $this->assertSame($fixture['material']['cert'], $material['cert']);
        $this->assertSame($before, Storage::disk('r2')->get($record->storage_key));
    }

    public function test_fiscal_secrets_are_encrypted_bound_to_company_and_not_cached_or_serialized(): void
    {
        $company = $this->company();
        $pref = CompanyPreference::where('company_id', $company->id)->where('key', 'integranotas.token_producao')->first();
        $raw = DB::table('company_preferences')->where('id', $pref->id)->value('value');
        $this->assertStringNotContainsString('test-token', $raw);
        Cache::put('company_preference_'.$company->id.'_integranotas.token_producao', 'stale-leaked-value');
        $this->assertSame('test-token', CompanyPreference::get('integranotas.token_producao', $company->id));
        $this->assertArrayNotHasKey('value', $pref->toArray());
        $other = Company::factory()->create();
        DB::table('company_preferences')->insert(['company_id' => $other->id, 'key' => 'integranotas.token_producao', 'value' => $raw]);
        $this->expectException(\RuntimeException::class);
        CompanyPreference::get('integranotas.token_producao', $other->id);
    }
}
