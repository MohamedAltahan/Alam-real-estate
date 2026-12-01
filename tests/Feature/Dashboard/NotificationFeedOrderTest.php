<?php

namespace Tests\Feature\Dashboard;

use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\User;
use App\Support\NotificationFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** قائمة الجرس: كل الإشعارات من الأحدث للأقدم، بلا تقديم غير المقروء أو المخزّن */
class NotificationFeedOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_feed_is_ordered_newest_first_regardless_of_read_state_or_source(): void
    {
        $user = User::factory()->create();
        foreach (['notifications.view', 'properties.view'] as $name) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        PropertyStatus::create(['name' => ['ar' => 'مباع', 'en' => 'Sold'], 'key' => 'sold']);
        $this->stored($user, 'إشعار قديم غير مقروء', now()->subMonth(), null);
        $this->stored($user, 'إشعار جديد مقروء', now()->subHour(), now());
        Property::create(['reference_code' => '77', 'title' => ['ar' => 'عقار', 'en' => 'Flat']])
            ->forceFill(['created_at' => now()->subMinutes(10)])->saveQuietly();

        $this->assertSame(
            ['تم إضافة عقار جديد 77', 'إشعار جديد مقروء', 'إشعار قديم غير مقروء'],
            NotificationFeed::items($user)->pluck('title')->all(),
        );

        $this->actingAs($user)->get(route('dashboard'))
            ->assertSeeInOrder(['تم إضافة عقار جديد 77', 'إشعار جديد مقروء', 'إشعار قديم غير مقروء']);
    }

    private function stored(User $user, string $title, $at, $readAt): void
    {
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\TaskEvent',
            'data' => ['kind' => 'task', 'title' => $title],
            'read_at' => $readAt,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
