<?php

declare(strict_types=1);

use Capell\Tests\Fixtures\Models\User;
use Capell\VoyagerImporter\Support\VoyagerRoleSafety;
use Capell\VoyagerImporter\Tests\Fixtures\VoyagerFixture;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;

it('reports and refuses source roles that match privileged Capell roles', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'super_admin']);
    $before = Role::query()->where('name', 'super_admin')->count();
    $options = ['--connection' => 'voyager_fixture', '--only' => 'roles', '--json' => true];
    expect(Artisan::call('voyager-importer:import', $options))->toBe(0);
    expect(data_get(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR), 'refused_roles'))->toContain('super_admin');
    expect(Artisan::call('voyager-importer:import', [...$options, '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true]))->toBe(1);
    expect(Role::query()->where('name', 'super_admin')->count())->toBe($before);
});

it('allows an explicit mapping to a non-privileged role and rejects privileged destinations', function (): void {
    $source = VoyagerFixture::load('1.8.0');
    $source->table('roles')->insert(['id' => 1, 'name' => 'admin']);
    $source->table('users')->insert(['id' => 90, 'name' => 'Fixture', 'email' => 'role-mapping@example.test', 'password' => password_hash('synthetic', PASSWORD_BCRYPT), 'role_id' => 1]);
    $before = Role::query()->where('name', 'super_admin')->count();
    $options = ['--connection' => 'voyager_fixture', '--only' => 'users,roles', '--execute' => true, '--force' => true, '--source-label' => 'fixture', '--no-interaction' => true, '--json' => true];
    expect(Artisan::call('voyager-importer:import', [...$options, '--role-map' => 'admin=super_admin']))->toBe(1);
    expect(Artisan::call('voyager-importer:import', [...$options, '--role-map' => 'admin=voyager-admin']))->toBe(0);
    expect(User::query()->where('email', 'role-mapping@example.test')->firstOrFail()->hasRole('voyager-admin'))->toBeTrue()
        ->and(User::query()->where('email', 'role-mapping@example.test')->firstOrFail()->hasRole('super_admin'))->toBeFalse()
        ->and(Role::query()->where('name', 'super_admin')->count())->toBe($before);
});

it('treats the former developer role as privileged, so an import cannot map people onto it', function (): void {
    // Catches: `developer` left reserved only through `capell.roles`, which no longer lists it.
    expect((new VoyagerRoleSafety)->isPrivileged('developer'))->toBeTrue();
});
