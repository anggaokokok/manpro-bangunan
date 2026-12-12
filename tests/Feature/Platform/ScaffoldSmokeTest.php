<?php
namespace Tests\Feature\Platform;

use App\Domains\Master\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScaffoldSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_filament_login_page_is_reachable(): void
    {
        $this->get('/admin/login')->assertOk();
    }

    public function test_authenticated_user_can_open_filament_dashboard(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin')->assertOk();
    }

    public function test_pgsql_restore_connection_is_configured(): void
    {
        $config = config('database.connections.pgsql_restore');

        $this->assertIsArray($config);
        $this->assertSame('pgsql', $config['driver'] ?? null);
        $this->assertSame('manpro_restore_test', $config['database'] ?? null);
    }

    public function test_s3_disks_are_configured(): void
    {
        $s3 = config('filesystems.disks.s3');
        $backup = config('filesystems.disks.s3-backup');

        $this->assertIsArray($s3);
        $this->assertSame('s3', $s3['driver'] ?? null);
        $this->assertSame('manpro', $s3['bucket'] ?? null);

        $this->assertIsArray($backup);
        $this->assertSame('s3', $backup['driver'] ?? null);
        $this->assertSame('backups', $backup['bucket'] ?? null);
    }

    public function test_factory_guessing_is_registered(): void
    {
        $reflection = new \ReflectionClass(Factory::class);
        $property = $reflection->getProperty('factoryNameResolver');
        $property->setAccessible(true);
        $resolver = $property->getValue();

        $this->assertNotNull($resolver);
        $this->assertSame(
            'Database\\Factories\\UserFactory',
            $resolver('App\\Domains\\Master\\Models\\User')
        );
    }
}
