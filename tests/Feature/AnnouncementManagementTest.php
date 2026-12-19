<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\Notification;
use App\Models\Office;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnnouncementManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_targets_full_older_announcement_and_marks_only_its_notification_read(): void
    {
        $employee = User::factory()->create();
        $old = Announcement::create(['title' => 'Pengumuman lama', 'body' => str_repeat('Isi lengkap pengumuman. ', 30), 'active' => true, 'published_at' => now()->subDays(10)]);
        foreach (range(1, 4) as $i) Announcement::create(['title' => 'Baru '.$i, 'body' => 'Informasi baru', 'active' => true, 'published_at' => now()->subDays($i)]);
        $notification = Notification::deliver($employee->id, 'announcement', $old->id, $old->title, 'Pratinjau');
        $this->actingAs($employee)->post(route('employee.notifications.read', ['kind' => 'announcement', 'id' => $old->id]))
            ->assertRedirect(route('employee.dashboard', ['announcement' => $old->id]).'#home');
        $this->assertNotNull($notification->fresh()->read_at);
        $this->get(route('employee.dashboard', ['announcement' => $old->id]))->assertOk()
            ->assertViewHas('announcements', fn ($rows) => $rows->contains('id', $old->id))
            ->assertSee('id="announcement-'.$old->id.'"', false)->assertSee($old->body)->assertSee('Baca selengkapnya');
    }

    public function test_admin_can_edit_and_retarget_announcement_with_notifications_updated_without_duplicates(): void
    {
        $a = Office::create(['office_name' => 'Kantor A', 'active' => true]);
        $b = Office::create(['office_name' => 'Kantor B', 'active' => true]);
        $employeeA = User::factory()->create(['office_id' => $a->id]);
        $employeeB = User::factory()->create(['office_id' => $b->id]);
        $admin = User::factory()->create(['role' => 'admin']);
        $row = Announcement::create(['title' => 'Awal', 'body' => 'Isi awal', 'active' => true, 'office_id' => $a->id, 'published_at' => now()->subDay()]);
        $published = $row->published_at->toDateTimeString();
        Notification::deliver($employeeA->id, 'announcement', $row->id, 'Awal', 'Isi awal');
        $this->actingAs($admin)->get(route('admin.documents'))->assertOk()->assertSee(route('admin.announcements.update', $row), false)->assertSee('Edit pengumuman');
        $values = ['title' => 'Revisi', 'body' => "Isi lengkap revisi\nBaris kedua", 'office_id' => $b->id];
        $this->patch(route('admin.announcements.update', $row), $values)->assertSessionHasNoErrors();
        $this->assertSame($published, $row->fresh()->published_at->toDateTimeString());
        $this->assertDatabaseHas('announcements', ['id' => $row->id, 'title' => 'Revisi', 'office_id' => $b->id]);
        $this->assertDatabaseMissing('notifications', ['kind' => 'announcement', 'source_id' => $row->id, 'user_id' => $employeeA->id]);
        $this->assertDatabaseHas('notifications', ['kind' => 'announcement', 'source_id' => $row->id, 'user_id' => $employeeB->id, 'title' => 'Revisi']);
        $this->patch(route('admin.announcements.update', $row), $values)->assertSessionHasNoErrors();
        $this->assertSame(1, Notification::where('kind', 'announcement')->where('source_id', $row->id)->count());
    }

    public function test_edit_is_protected_and_stale_notification_cannot_open_another_offices_announcement(): void
    {
        $a = Office::create(['office_name' => 'Kantor A']);
        $b = Office::create(['office_name' => 'Kantor B']);
        $employee = User::factory()->create(['office_id' => $a->id]);
        $scoped = User::factory()->create(['role' => 'admin', 'admin_scope' => 'ASSIGNED']);
        $row = Announcement::create(['title' => 'Khusus B', 'body' => 'Isi rahasia B', 'active' => true, 'office_id' => $b->id, 'published_at' => now()]);
        $values = ['title' => 'Diubah', 'body' => 'Baru'];
        $this->actingAs($employee)->patch(route('admin.announcements.update', $row), $values)->assertForbidden();
        $this->actingAs($scoped)->patch(route('admin.announcements.update', $row), $values)->assertForbidden();
        Notification::deliver($employee->id, 'announcement', $row->id, 'Notifikasi lama', 'Informasi');
        $this->actingAs($employee)->post(route('employee.notifications.read', ['kind' => 'announcement', 'id' => $row->id]))->assertNotFound();
        $this->get(route('employee.dashboard', ['announcement' => $row->id]))->assertOk()
            ->assertViewHas('announcements', fn ($rows) => !$rows->contains('id', $row->id));
        $this->assertSame('Khusus B', $row->fresh()->title);
    }
}
