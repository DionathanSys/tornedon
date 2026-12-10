<?php

namespace Tests\Feature;

use App\Filament\Clusters\Sales\Resources\ServiceOrders\Pages\EditServiceOrder;
use App\Filament\Management\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Management\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Mobile\Resources\MobileServiceOrders\Pages\EditMobileServiceOrder;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderDetail;
use App\Filament\Operation\Pages\ServiceOrders\ServiceOrderQueue;
use App\Filament\Shared\Pages\AnnouncementHistory;
use App\Livewire\PageAnnouncements;
use App\Models\Announcement;
use App\Models\Company;
use App\Models\User;
use App\Services\Announcements\AnnouncementPages;
use App\Services\Announcements\AnnouncementService;
use App\Support\AnnouncementContent;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AnnouncementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['announcements.cache_store' => 'array']);
        Cache::store('array')->flush();
    }

    private function announcement(string $panel = 'admin', string $page = '*', array $attributes = []): Announcement
    {
        $announcement = Announcement::create(array_merge([
            'title' => 'Novo fluxo de ordens', 'summary' => 'Resumo do novo fluxo',
            'details' => 'Detalhes completos', 'type' => 'feature', 'is_published' => true,
        ], $attributes));
        $announcement->targets()->create(['panel' => $panel, 'page' => $page]);

        return $announcement;
    }

    public function test_destinations_dates_and_user_reads_are_respected(): void
    {
        $user = User::factory()->create();
        $service = app(AnnouncementService::class);
        $visible = $this->announcement('admin', Dashboard::class);
        $this->announcement('mobile');
        $this->announcement('admin', 'another-page');
        $this->announcement(attributes: ['is_published' => false]);
        $this->announcement(attributes: ['starts_at' => now()->addDay()]);
        $this->announcement(attributes: ['ends_at' => now()->subMinute()]);

        $this->assertSame([$visible->id], array_column($service->unread($user, 'admin', Dashboard::class), 'id'));
        $service->markRead($user, $visible->id, 'admin', Dashboard::class);
        $this->assertSame([], $service->unread($user, 'admin', Dashboard::class));
        $this->assertCount(1, $service->unread(User::factory()->create(), 'admin', Dashboard::class));
    }

    public function test_read_is_shared_across_panels_and_idempotent(): void
    {
        $user = User::factory()->create();
        $item = $this->announcement();
        $item->targets()->create(['panel' => 'mobile', 'page' => '*']);
        $service = app(AnnouncementService::class);
        $service->unread($user, 'mobile', Dashboard::class);
        $service->markRead($user, $item->id, 'admin', Dashboard::class);
        $service->markRead($user, $item->id, 'admin', Dashboard::class);
        $this->assertSame([], $service->unread($user, 'mobile', Dashboard::class));
        $this->assertDatabaseCount('announcement_reads', 1);
    }

    public function test_warm_cache_makes_no_sql_queries_and_empty_results_are_cached(): void
    {
        $user = User::factory()->create();
        $this->announcement();
        $service = app(AnnouncementService::class);
        $service->unread($user, 'admin', Dashboard::class);
        $service->unread($user, 'mobile', Dashboard::class);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->unread($user, 'admin', Dashboard::class);
        $service->unread($user, 'mobile', Dashboard::class);
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_cold_cache_has_two_queries_and_unrelated_pages_do_not_load_reads(): void
    {
        $user = User::factory()->create();
        $this->announcement('admin', Dashboard::class);
        $service = app(AnnouncementService::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->unread($user, 'admin', 'another-page');
        $this->assertCount(1, DB::getQueryLog());
        $this->assertFalse($service->cache()->has('announcements:reads:user:'.$user->id));

        Cache::store('array')->flush();
        DB::flushQueryLog();
        $service->unread($user, 'admin', Dashboard::class);
        $this->assertCount(2, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_schedules_are_evaluated_without_waiting_for_cache_expiration(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->announcement(attributes: ['starts_at' => now()->addMinute(), 'ends_at' => now()->addMinutes(3)]);
        $service = app(AnnouncementService::class);
        $this->assertSame([], $service->unread($user, 'admin', Dashboard::class));
        $this->travel(2)->minutes();
        $this->assertCount(1, $service->unread($user, 'admin', Dashboard::class));
        $this->travel(2)->minutes();
        $this->assertSame([], $service->unread($user, 'admin', Dashboard::class));
    }

    public function test_edits_and_destination_changes_invalidate_catalogs(): void
    {
        $item = $this->announcement();
        $service = app(AnnouncementService::class);
        $this->assertCount(1, $service->available('admin', Dashboard::class));
        $this->assertSame([], $service->available('mobile', Dashboard::class));
        $item->update(['title' => 'Título atualizado']);
        $this->assertSame('Título atualizado', $service->available('admin', Dashboard::class)[0]['title']);
        $item->targets()->first()->update(['panel' => 'mobile']);
        $this->assertSame([], $service->available('admin', Dashboard::class));
        $this->assertCount(1, $service->available('mobile', Dashboard::class));
        $item->delete();
        $this->assertSame([], $service->available('mobile', Dashboard::class));
    }

    public function test_mark_read_rejects_wrong_destination(): void
    {
        $item = $this->announcement('mobile');
        $this->expectException(HttpException::class);
        app(AnnouncementService::class)->markRead(User::factory()->create(), $item->id, 'admin', Dashboard::class);
    }

    public function test_banner_renders_and_read_action_hides_only_for_current_user(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('management'));
        $user = User::factory()->create(['is_admin' => true]);
        $this->actingAs($user);
        $page = CreateAnnouncement::class;
        $item = $this->announcement('management', $page);

        $this->get('/management/announcements/create')->assertOk()->assertSee($item->title);

        Livewire::test(PageAnnouncements::class, ['panel' => 'management', 'page' => $page])
            ->assertSee($item->title)->assertSee('Ver detalhes')
            ->call('markRead', $item->id)->assertDontSee($item->title);
        $this->assertDatabaseHas('announcement_reads', ['user_id' => $user->id, 'announcement_id' => $item->id]);
    }

    public function test_management_can_create_and_edit_announcement_with_destinations(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('management'));
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        Livewire::test(CreateAnnouncement::class)->fillForm([
            'title' => 'Teste de publicação', 'summary' => 'Resumo', 'details' => 'Explicação',
            'type' => 'rule', 'is_published' => true,
            'targets' => [['panel' => 'operation', 'page' => '*']],
        ])->call('create')->assertHasNoFormErrors();

        $item = Announcement::where('title', 'Teste de publicação')->firstOrFail();
        $this->assertDatabaseHas('announcement_targets', ['announcement_id' => $item->id, 'panel' => 'operation', 'page' => '*']);

        Livewire::test(EditAnnouncement::class, ['record' => $item->getRouteKey()])
            ->fillForm(['title' => 'Título revisado'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Título revisado', $item->fresh()->title);
        $this->get('/management/announcements')->assertOk();
    }

    public function test_regular_user_cannot_access_management_registration(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->get('/management/announcements')->assertForbidden();
        $this->get('/management/announcements/create')->assertForbidden();
    }

    public function test_registry_distinguishes_order_pages_in_each_panel(): void
    {
        $registry = app(AnnouncementPages::class);
        $this->assertArrayHasKey(ServiceOrderDetail::class, $registry->pages('operation'));
        $this->assertArrayHasKey(EditMobileServiceOrder::class, $registry->pages('mobile'));
        $this->assertArrayHasKey(EditServiceOrder::class, $registry->pages('admin'));
    }

    public function test_history_includes_read_and_expired_but_not_draft_future_or_other_panels(): void
    {
        Filament::setCurrentPanel('management');
        $user = User::factory()->create(['is_admin' => true]);
        $this->actingAs($user);
        $read = $this->announcement('management', attributes: ['title' => 'Comunicado já lido']);
        app(AnnouncementService::class)->markRead($user, $read->id, 'management', Dashboard::class);
        $this->announcement('management', attributes: ['title' => 'Comunicado encerrado', 'ends_at' => now()->subDay()]);
        $this->announcement('management', attributes: ['title' => 'Comunicado em rascunho', 'is_published' => false]);
        $this->announcement('management', attributes: ['title' => 'Comunicado futuro', 'starts_at' => now()->addDay()]);
        $this->announcement('mobile', attributes: ['title' => 'Exclusivo do mobile']);

        $this->get('/management/novidades')->assertOk()->assertSee('Comunicado já lido')
            ->assertSee('Lido em')->assertSee('Comunicado encerrado')->assertDontSee('Comunicado em rascunho')
            ->assertDontSee('Comunicado futuro')->assertDontSee('Exclusivo do mobile');
    }

    public function test_duplicate_destinations_are_rejected_by_form(): void
    {
        Filament::setCurrentPanel('management');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Livewire::test(CreateAnnouncement::class)->fillForm([
            'title' => 'Título', 'summary' => 'Resumo', 'details' => 'Texto', 'type' => 'feature',
            'targets' => [['panel' => 'operation', 'page' => '*'], ['panel' => 'operation', 'page' => '*']],
        ])->call('create')->assertHasFormErrors(['targets']);
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_operation_custom_layout_shows_its_own_announcements(): void
    {
        $user = User::factory()->create();
        $company = Company::create([
            'name' => 'Empresa dos comunicados', 'document_number' => '12345678000199',
            'address' => ['city' => 'São Paulo', 'state' => 'SP'], 'email' => 'comunicados@example.com',
            'is_active' => true, 'created_by' => $user->id,
        ]);
        $user->companies()->attach($company, ['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        Filament::setCurrentPanel('operation');
        Filament::setTenant($company);
        $page = ServiceOrderQueue::class;
        $this->announcement('operation', $page, ['title' => 'Aviso específico da fila']);
        $this->announcement('mobile', '*', ['title' => 'Aviso exclusivo mobile']);

        $this->get($page::getUrl(tenant: $company))->assertOk()->assertSee('Aviso específico da fila')
            ->assertDontSee('Aviso exclusivo mobile');
        $this->get(AnnouncementHistory::getUrl(panel: 'operation', tenant: $company))
            ->assertOk()->assertSee('Aviso específico da fila')->assertSee('operation-main', false);
    }

    public function test_banner_rejects_changing_its_locked_context(): void
    {
        Filament::setCurrentPanel('management');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(PageAnnouncements::class, ['panel' => 'management', 'page' => CreateAnnouncement::class])
            ->set('panel', 'mobile');
    }

    public function test_rich_details_can_be_saved_and_rendered_in_both_surfaces_with_emojis(): void
    {
        Filament::setCurrentPanel('management');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $item = $this->announcement('management', CreateAnnouncement::class);
        $details = '<p>🚀 <strong>Aprovação obrigatória</strong> com <em>mais controle</em>.</p><ul><li>Confira as regras 📋</li></ul>';

        Livewire::test(EditAnnouncement::class, ['record' => $item->getRouteKey()])
            ->fillForm(['title' => '✨ Nova aprovação', 'details' => $details])
            ->call('save')->assertHasNoFormErrors();
        $this->assertStringContainsString('<strong>Aprovação obrigatória</strong>', $item->fresh()->details);

        $this->get('/management/novidades')->assertOk()->assertSee('✨ Nova aprovação')
            ->assertSee('<strong>Aprovação obrigatória</strong>', false)->assertSee('<em>mais controle</em>', false)
            ->assertSee('Confira as regras 📋')->assertSee('<ul>', false);
        Livewire::test(PageAnnouncements::class, ['panel' => 'management', 'page' => CreateAnnouncement::class])
            ->assertSee('<strong>Aprovação obrigatória</strong>', false)->assertSee('Confira as regras 📋');
    }

    public function test_rich_details_remove_unsafe_markup(): void
    {
        $html = AnnouncementContent::render('<p>Seguro <strong>negrito</strong></p><script>alert(1)</script><a href="javascript:alert(1)" onclick="alert(1)">Link</a>')->toHtml();
        $this->assertStringContainsString('<strong>negrito</strong>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_legacy_plain_text_preserves_line_breaks_and_literal_angle_brackets(): void
    {
        $content = "Primeira linha ✨\nSegunda linha <limite> & detalhes";
        $html = AnnouncementContent::render($content)->toHtml();
        $this->assertStringContainsString('Primeira linha ✨', $html);
        $this->assertStringContainsString('<br', $html);
        $this->assertStringContainsString('&lt;limite&gt;', $html);

        Filament::setCurrentPanel('management');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $item = $this->announcement('management', attributes: ['details' => $content]);
        Livewire::test(EditAnnouncement::class, ['record' => $item->getRouteKey()])
            ->call('save')->assertHasNoFormErrors();
        $savedHtml = AnnouncementContent::render($item->fresh()->details)->toHtml();
        $this->assertStringContainsString('<br', $savedHtml);
        $this->assertStringContainsString('&lt;limite&gt;', $savedHtml);
    }
}
