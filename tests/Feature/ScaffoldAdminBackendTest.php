<?php

namespace Tests\Feature;

use App\Models\User;
use Composer\Autoload\ClassLoader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Sulzanoks\Scaffold\Actions\User\SetUserRole;
use Sulzanoks\Scaffold\Http\Middleware\HandleAppearance;
use Sulzanoks\Scaffold\Http\Middleware\HandleInertiaRequests;
use Tests\TestCase;

class ScaffoldAdminBackendTest extends TestCase
{
    public function createApplication(): Application
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addPsr4('Sulzanoks\\Scaffold\\', dirname(__DIR__, 2).'/packages/scaffold/src', true);
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'scaffold.administrator_role' => 'admin',
        ]);
        DB::purge('sqlite');

        // Isolated in-memory schema: never run application migrations.
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('avatar_disk')->nullable();
            $table->string('avatar_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        foreach (['roles', 'permissions'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name): void {
                $table->id();
                $table->string('name');
                $table->string('guard_name');
                if ($name === 'permissions') {
                    $table->string('description')->nullable();
                    $table->string('group')->nullable();
                }
                $table->timestamps();
                $table->unique(['name', 'guard_name']);
            });
        }
        Schema::create('role_has_permissions', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('permission_id');
            $table->primary(['role_id', 'permission_id']);
        });
        foreach (['roles' => 'role_id', 'permissions' => 'permission_id'] as $name => $key) {
            Schema::create('model_has_'.$name, function (Blueprint $table) use ($key): void {
                $table->unsignedBigInteger($key);
                $table->string('model_type');
                $table->unsignedBigInteger('model_id');
                $table->primary([$key, 'model_id', 'model_type']);
            });
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->withoutMiddleware([HandleAppearance::class, HandleInertiaRequests::class]);
        $this->withoutVite();

        // Host routes deliberately override package routes; exercise package endpoints here.
        Route::middleware('web')->group(base_path('packages/scaffold/routes/admin.php'));
        app('router')->getRoutes()->refreshNameLookups();
    }

    public static function protectedEndpoints(): array
    {
        return [
            'user list' => ['GET', '/admin/users', []],
            'user details' => ['GET', '/admin/users/1', []],
            'role assignment' => ['POST', '/admin/users/1/toggle-role', ['role' => 'admin', 'add' => true]],
            'role list' => ['GET', '/admin/roles', []],
            'role details' => ['GET', '/admin/roles/1', []],
            'role creation' => ['POST', '/admin/roles', ['name' => 'Editors']],
            'permission assignment' => ['POST', '/admin/roles/1/toggle-permission', ['permission' => 'Lomu pārvaldība', 'state' => true]],
        ];
    }

    #[DataProvider('protectedEndpoints')]
    public function test_guests_receive_401(string $method, string $url, array $payload): void
    {
        User::factory()->create();
        Role::findOrCreate('admin', 'web');

        $this->json($method, $url, $payload)->assertUnauthorized();
    }

    #[DataProvider('protectedEndpoints')]
    public function test_admin_role_without_permissions_receives_403(string $method, string $url, array $payload): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin', 'web'));

        $this->actingAs($user)->json($method, $url, $payload)->assertForbidden();
    }

    public function test_user_permission_allows_listing_without_role_management_access(): void
    {
        $actor = $this->manager('Lietotāju pārvaldība');
        $target = User::factory()->create(['name' => 'Visible Person']);
        $deleted = User::factory()->create(['name' => 'Visible Deleted']);
        $deleted->delete();

        $this->actingAs($actor)->get('/admin/users?search=Visible')
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/user/Index')
            ->has('users.data', 1)->where('users.data.0.id', $target->id)
            ->missing('users.data.0.password'));

        $this->getJson('/admin/roles')->assertForbidden();
    }

    public function test_user_details_expose_only_profile_fields_and_role_states(): void
    {
        $actor = $this->manager('Lietotāju pārvaldība');
        $target = User::factory()->create();
        $target->assignRole(Role::findOrCreate('Editor', 'web'));

        $this->actingAs($actor)->get('/admin/users/'.$target->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/user/Show')->where('user.id', $target->id)
            ->where('userRoles.Editor', true)->missing('user.password')
            ->missing('user.two_factor_secret'));
    }

    public function test_user_list_rejects_invalid_search_and_page(): void
    {
        $actor = $this->manager('Lietotāju pārvaldība');

        $this->actingAs($actor)->getJson('/admin/users?search[]=invalid&page=0')
            ->assertUnprocessable()->assertJsonValidationErrors(['search', 'page']);
    }

    public function test_role_manager_cannot_view_or_modify_another_guards_role(): void
    {
        $actor = $this->manager('Lomu pārvaldība');
        $role = Role::findOrCreate('Api Editors', 'api');

        $this->actingAs($actor)->getJson('/admin/roles/'.$role->id)->assertForbidden();
        $this->postJson('/admin/roles/'.$role->id.'/toggle-permission', [
            'permission' => 'Lomu pārvaldība', 'state' => true,
        ])->assertForbidden();
        $this->assertSame(0, $role->permissions()->count());
    }

    public function test_role_assignment_preserves_other_roles_and_allows_self_removal(): void
    {
        $actor = $this->manager('Lietotāju pārvaldība');
        $actor->assignRole(Role::findOrCreate('admin', 'web'));
        $editor = Role::findOrCreate('Editor', 'web');

        $this->actingAs($actor)->postJson('/admin/users/'.$actor->id.'/toggle-role', [
            'role' => $editor->name, 'add' => true,
        ])->assertOk();
        $this->assertTrue($actor->fresh()->hasAllRoles(['admin', 'Editor']));

        $this->postJson('/admin/users/'.$actor->id.'/toggle-role', [
            'role' => 'admin', 'add' => false,
        ])->assertOk();
        $this->assertFalse($actor->fresh()->hasRole('admin'));
        $this->assertTrue($actor->fresh()->hasRole('Editor'));
    }

    public function test_role_assignment_rejects_wrong_guard_and_invalid_state(): void
    {
        $actor = $this->manager('Lietotāju pārvaldība');
        Role::findOrCreate('Api Only', 'api');

        $this->actingAs($actor)->postJson('/admin/users/'.$actor->id.'/toggle-role', [
            'role' => 'Api Only', 'add' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['role', 'add']);
        $this->assertSame(0, $actor->roles()->count());
    }

    public function test_role_manager_can_create_trimmed_role_and_cannot_view_users(): void
    {
        $actor = $this->manager('Lomu pārvaldība');

        $this->actingAs($actor)->get('/admin/roles')->assertOk();
        $this->post('/admin/roles', ['name' => '  Editors  ', 'guard_name' => 'api'])
            ->assertRedirect(route('admin.roles.show', Role::where('name', 'Editors')->firstOrFail()));
        $this->assertDatabaseHas('roles', ['name' => 'Editors', 'guard_name' => 'web']);
        $this->getJson('/admin/users')->assertForbidden();
    }

    public function test_role_creation_rejects_blank_and_duplicate_names(): void
    {
        $actor = $this->manager('Lomu pārvaldība');
        Role::findOrCreate('Editors', 'web');

        $this->actingAs($actor)->postJson('/admin/roles', ['name' => '  '])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/admin/roles', ['name' => 'Editors'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, Role::where('name', 'Editors')->count());
    }

    public function test_role_details_include_permission_descriptions_and_groups(): void
    {
        $actor = $this->manager('Lomu pārvaldība');
        $role = Role::findOrCreate('Editors', 'web');
        $permission = Permission::findOrCreate('Edit articles', 'web');
        $permission->update(['description' => 'Edit existing articles.', 'group' => 'Articles']);
        $role->givePermissionTo($permission);
        $member = User::factory()->create();
        $member->assignRole($role);

        $this->actingAs($actor)->get('/admin/roles/'.$role->id)
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/roles/Show')
            ->has('permissions', 2)
            ->where('permissions.1.name', 'Edit articles')
            ->where('permissions.1.description', 'Edit existing articles.')
            ->where('permissions.1.group', 'Articles')
            ->where('permissions.1.hasPermission', true)
            ->has('users', 1)
            ->where('users.0.id', $member->id)
            ->missing('users.0.email'));
    }

    public function test_self_removal_reports_loss_of_user_management_access(): void
    {
        $actor = User::factory()->create();
        $role = Role::findOrCreate('admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('Lietotāju pārvaldība', 'web'));
        $actor->assignRole($role);

        $this->actingAs($actor)->postJson('/admin/users/'.$actor->id.'/toggle-role', [
            'role' => 'admin', 'add' => false,
        ])->assertOk()->assertJsonPath('canManageUsers', false);
    }

    public function test_self_revocation_reports_loss_of_role_management_access(): void
    {
        $actor = User::factory()->create();
        $role = Role::findOrCreate('admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('Lomu pārvaldība', 'web'));
        $actor->assignRole($role);

        $this->actingAs($actor)->postJson('/admin/roles/'.$role->id.'/toggle-permission', [
            'permission' => 'Lomu pārvaldība', 'state' => false,
        ])->assertOk()->assertJsonPath('canManageRoles', false);
    }

    public function test_permission_assignment_adds_and_removes_without_changing_other_permissions(): void
    {
        $actor = $this->manager('Lomu pārvaldība');
        $role = Role::findOrCreate('Editors', 'web');
        $role->givePermissionTo(Permission::findOrCreate('Read articles', 'web'));
        Permission::findOrCreate('Edit articles', 'web');

        $this->actingAs($actor)->postJson('/admin/roles/'.$role->id.'/toggle-permission', [
            'permission' => 'Edit articles', 'state' => true,
        ])->assertOk();
        $this->assertTrue($role->fresh()->hasPermissionTo('Edit articles'));

        $this->postJson('/admin/roles/'.$role->id.'/toggle-permission', [
            'permission' => 'Edit articles', 'state' => false,
        ])->assertOk();
        $this->assertFalse($role->fresh()->hasPermissionTo('Edit articles'));
        $this->assertTrue($role->fresh()->hasPermissionTo('Read articles'));
    }

    public function test_permission_assignment_rejects_wrong_guard_and_invalid_state(): void
    {
        $actor = $this->manager('Lomu pārvaldība');
        $role = Role::findOrCreate('Editors', 'web');
        Permission::findOrCreate('Api Only', 'api');

        $this->actingAs($actor)->postJson('/admin/roles/'.$role->id.'/toggle-permission', [
            'permission' => 'Api Only', 'state' => 'invalid',
        ])->assertUnprocessable()->assertJsonValidationErrors(['permission', 'state']);
        $this->assertSame(0, $role->permissions()->count());
    }

    public function test_actions_enforce_authorization_outside_http(): void
    {
        $actor = User::factory()->create();
        $role = Role::findOrCreate('Editors', 'web');
        $this->expectException(AuthorizationException::class);

        app(SetUserRole::class)->handle($actor, $actor, $role->name, true);
    }

    private function manager(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }
}
