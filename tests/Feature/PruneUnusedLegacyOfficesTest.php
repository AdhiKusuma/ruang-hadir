<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneUnusedLegacyOfficesTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_removes_only_unreferenced_uncoded_offices(): void
    {
        $unused = Office::create(['office_name' => 'Kantor Lama Kosong', 'active' => true]);
        $used = Office::create(['office_name' => 'Kantor Lama Dipakai', 'active' => true]);
        $employee = User::factory()->create(['role' => 'employee', 'office_id' => $used->id]);

        $this->artisan('offices:prune-unused')->assertExitCode(0);
        $this->assertDatabaseHas('offices', ['id' => $unused->id]);

        $this->artisan('offices:prune-unused --apply')->assertExitCode(0);
        $this->assertDatabaseMissing('offices', ['id' => $unused->id]);
        $this->assertDatabaseHas('offices', ['id' => $used->id]);
        $this->assertSame($used->id, $employee->fresh()->office_id);
    }
}
