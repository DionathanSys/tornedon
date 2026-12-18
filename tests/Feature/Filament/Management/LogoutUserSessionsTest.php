<?php

namespace Tests\Feature\Filament\Management;

use App\Enum\User\ManagementRole;
use App\Filament\Management\Resources\Users\Pages\EditUser;
use App\Filament\Management\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Services\Management\UserAdministrationService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class LogoutUserSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_management_action_removes_only_target_sessions_and_revokes_remember_token(): void
    {
        $admin = User::factory()->create(['management_role' => ManagementRole::MANAGEMENT_ADMIN]);
        $target = User::factory()->create();
        $password = $target->password;
        $this->createSession($target, 'first-device');
        $this->createSession($target, 'second-device');
        $this->createSession($admin, 'admin-device');
        $rememberToken = $target->remember_token;

        $this->actingAs($admin);
        Filament::setCurrentPanel('management');

        config(['session.driver' => 'database']);

        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('logoutSessions', $target)
            ->callTableAction('logoutSessions', $target)
            ->assertHasNoErrors()
            ->assertNotified('Todas as sessões do usuário foram encerradas.');

        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'admin-device', 'user_id' => $admin->id]);
        $this->assertNotSame($rememberToken, $target->fresh()->remember_token);
        $this->assertSame($password, $target->fresh()->password);
        $this->assertTrue(Hash::check('password', $target->fresh()->password));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_management_admin_cannot_logout_a_super_admin(): void
    {
        $admin = User::factory()->create(['management_role' => ManagementRole::MANAGEMENT_ADMIN]);
        $target = User::factory()->create(['is_admin' => true]);
        $this->createSession($target, 'super-admin-device');
        $this->actingAs($admin);
        Filament::setCurrentPanel('management');

        Livewire::test(ListUsers::class)
            ->assertTableActionHidden('logoutSessions', $target);

        try {
            app(UserAdministrationService::class)->logoutSessions($admin, $target);
            $this->fail('A ação deveria ter sido negada.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('sessions', ['id' => 'super-admin-device']);
        }
    }

    public function test_regular_user_cannot_logout_other_users(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();

        $this->expectException(AuthorizationException::class);

        app(UserAdministrationService::class)->logoutSessions($actor, $target);
    }

    public function test_old_remember_cookie_cannot_restore_login_after_sessions_are_revoked(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $target = User::factory()->create(['is_admin' => true]);
        $guard = auth()->guard('web');
        $cookieName = $guard->getRecallerName();
        $cookie = $target->id.'|'.$target->remember_token.'|'.$target->password;
        Filament::setCurrentPanel('management');
        config(['session.driver' => 'database']);

        app(UserAdministrationService::class)->logoutSessions($admin, $target);

        $this->withCookie($cookieName, $cookie)
            ->get('/management')
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertGuest();
    }

    public function test_super_admin_can_logout_self_from_edit_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->createSession($admin, 'another-device');
        $this->actingAs($admin);
        Filament::setCurrentPanel('management');
        config(['session.driver' => 'database']);

        Livewire::test(EditUser::class, ['record' => $admin->getRouteKey()])
            ->callAction('logoutSessions')
            ->assertHasNoErrors()
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertGuest();
        $this->assertDatabaseMissing('sessions', ['id' => 'another-device']);
    }

    private function createSession(User $user, string $id): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'payload' => base64_encode(serialize([])),
            'last_activity' => time(),
        ]);
    }
}
