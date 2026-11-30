<?php

namespace Tests\Feature\Dashboard;

use App\Models\Area;
use App\Models\City;
use App\Models\Client;
use App\Models\ContactRequest;
use App\Models\FieldOwner;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyOwner;
use App\Models\PropertyStatus;
use App\Models\Task;
use App\Models\UnitType;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppService;
use App\Support\WhatsAppTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * صلاحيات الملكية: تعديل كل العقارات · تغيير مندوب العقار · عرض مالك العقار ·
 * عرض كل الزيارات الميدانية · عرض كل المهام — وإغلاق تعديل مهام لا يراها المستخدم.
 */
class OwnershipPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_edit_all_an_agent_changes_only_their_own_properties(): void
    {
        $agent = $this->userWith(['properties.view', 'properties.edit', 'properties.delete', 'properties.change_status'], ['is_agent' => true]);
        $other = User::factory()->create(['is_agent' => true]);
        $status = PropertyStatus::create(['name' => ['ar' => 'متاح', 'en' => 'Available'], 'key' => 'available']);

        $mine = Property::create(['reference_code' => '501', 'title' => ['ar' => 'عقاري', 'en' => 'Mine'], 'agent_id' => $agent->id, 'status_id' => $status->id]);
        $theirs = Property::create(['reference_code' => '502', 'title' => ['ar' => 'عقار زميلي', 'en' => 'Theirs'], 'agent_id' => $other->id, 'status_id' => $status->id]);

        // القائمة: يرى العقارين، وتغيير الحالة لعقاره فقط
        $this->actingAs($agent)->get(route('dashboard.properties.index'))->assertOk()
            ->assertSee('عقار زميلي')
            ->assertSee('data-property-status="'.route('dashboard.properties.status', $mine).'"', false)
            ->assertDontSee('data-property-status="'.route('dashboard.properties.status', $theirs).'"', false);

        // عقار غيره: يُعرض، ولا يُعدَّل بأي طريق
        $this->actingAs($agent)->get(route('dashboard.properties.show', $theirs))->assertOk()
            ->assertDontSee(route('dashboard.properties.edit', $theirs));
        $this->actingAs($agent)->get(route('dashboard.properties.edit', $theirs))->assertForbidden();
        $this->actingAs($agent)->put(route('dashboard.properties.update', $theirs), [])->assertForbidden();
        $this->actingAs($agent)->patchJson(route('dashboard.properties.status', $theirs), ['status_id' => $status->id])->assertForbidden();
        $this->actingAs($agent)->put(route('dashboard.properties.channels.update', $theirs), ['kind' => 'website'])->assertForbidden();
        $this->actingAs($agent)->post(route('dashboard.properties.reviews.store', $theirs), ['reviewer_name' => 'x', 'rating' => 5])->assertForbidden();
        $this->actingAs($agent)->delete(route('dashboard.properties.destroy', $theirs))->assertForbidden();
        $this->assertNotSoftDeleted('properties', ['id' => $theirs->id]);

        // عقاره: يعدّله ويؤرشفه
        $this->actingAs($agent)->get(route('dashboard.properties.edit', $mine))->assertOk();
        $this->actingAs($agent)->patchJson(route('dashboard.properties.status', $mine), ['status_id' => $status->id])->assertOk();
        $this->actingAs($agent)->delete(route('dashboard.properties.destroy', $mine))->assertRedirect();

        // الأرشيف: عقاراته فقط، ولا يسترجع عقار غيره
        $theirs->delete();
        $this->actingAs($agent)->get(route('dashboard.properties.archive'))->assertOk()
            ->assertSee('عقاري')->assertDontSee('عقار زميلي');
        $this->actingAs($agent)->patch(route('dashboard.properties.restore', $theirs))->assertForbidden();
        $this->actingAs($agent)->patch(route('dashboard.properties.restore', $mine))->assertRedirect();
        $this->assertNotSoftDeleted('properties', ['id' => $mine->id]);

        // مع «تعديل كل العقارات»: الكل
        $this->grant($agent, 'properties.edit_all');
        $this->actingAs($agent->fresh())->patch(route('dashboard.properties.restore', $theirs))->assertRedirect();
        $this->actingAs($agent->fresh())->get(route('dashboard.properties.edit', $theirs))->assertOk();
    }

    public function test_without_assign_the_property_agent_is_locked_to_whoever_added_it(): void
    {
        $agent = $this->userWith(['properties.view', 'properties.create', 'properties.edit'], ['is_agent' => true, 'name' => 'المندوب سامي']);
        $other = User::factory()->create(['is_agent' => true]);
        $lookups = $this->lookups();

        $this->actingAs($agent)->get(route('dashboard.properties.create'))->assertOk()
            ->assertDontSee('name="agent_id"', false)->assertSee('المندوب سامي');

        // يحاول تسجيل العقار باسم مندوب آخر ⇒ يُسجَّل باسمه هو
        $this->actingAs($agent)->post(route('dashboard.properties.store'), $this->payload($lookups, ['agent_id' => $other->id]))
            ->assertSessionHasNoErrors();
        $property = Property::latest('id')->firstOrFail();
        $this->assertSame($agent->id, (int) $property->agent_id);

        // ولا يغيّره عند التعديل
        $this->actingAs($agent)->put(route('dashboard.properties.update', $property), $this->payload($lookups, ['agent_id' => $other->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($agent->id, (int) $property->fresh()->agent_id);

        $this->grant($agent, 'properties.assign');
        $this->actingAs($agent->fresh())->put(route('dashboard.properties.update', $property), $this->payload($lookups, ['agent_id' => $other->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($other->id, (int) $property->fresh()->agent_id);
    }

    public function test_without_change_status_new_properties_start_under_review_and_the_status_is_locked(): void
    {
        $agent = $this->userWith(['properties.view', 'properties.create', 'properties.edit', 'properties.edit_all'], ['is_agent' => true]);
        $lookups = $this->lookups();
        $review = PropertyStatus::create(['name' => ['ar' => 'قيد التدقيق', 'en' => 'Under Review'], 'key' => 'review']);
        $sold = PropertyStatus::create(['name' => ['ar' => 'مباع', 'en' => 'Sold'], 'key' => 'sold']);

        $this->actingAs($agent)->get(route('dashboard.properties.create'))->assertOk()
            ->assertDontSee('name="status_id"', false)->assertSee('قيد التدقيق');

        // يحاول إضافته «متاح» ⇒ يُسجَّل «قيد التدقيق»
        $this->actingAs($agent)->post(route('dashboard.properties.store'), $this->payload($lookups))->assertSessionHasNoErrors();
        $property = Property::latest('id')->firstOrFail();
        $this->assertSame((int) $review->id, (int) $property->status_id);

        // ولا يغيّر الحالة: لا من فورم التعديل (باقي البيانات تُحفظ) ولا من القائمة
        $this->actingAs($agent)->put(route('dashboard.properties.update', $property), $this->payload($lookups, ['status_id' => $sold->id, 'price' => 2000]))
            ->assertSessionHasNoErrors();
        $this->assertSame((int) $review->id, (int) $property->fresh()->status_id);
        $this->assertEquals(2000, $property->fresh()->price);
        $this->actingAs($agent)->patchJson(route('dashboard.properties.status', $property), ['status_id' => $sold->id])->assertForbidden();
        $this->actingAs($agent)->get(route('dashboard.properties.index'))->assertOk()->assertDontSee('data-property-status=', false);

        // مع الصلاحية: يختار الحالة ويغيّرها
        $this->grant($agent, 'properties.change_status');
        $this->actingAs($agent->fresh())->patchJson(route('dashboard.properties.status', $property), ['status_id' => $lookups['status']->id])->assertOk();
        $this->assertSame((int) $lookups['status']->id, (int) $property->fresh()->status_id);
        $this->actingAs($agent->fresh())->get(route('dashboard.properties.create'))->assertOk()->assertSee('name="status_id"', false);
    }

    public function test_without_view_owner_the_owner_name_is_hidden_everywhere_and_kept_on_save(): void
    {
        $user = $this->userWith(['properties.view', 'properties.edit', 'properties.edit_all', 'properties.assign', 'tasks.view']);
        $lookups = $this->lookups();
        $owner = PropertyOwner::create(['name' => 'سالم المالك', 'phone_code' => '+965', 'phone' => '55110000']);
        // رقم المالك بصورتيه: بلا اسم ولا صفة، وبصفة «المالك» واسمه — وكلاهما لا يكشف الاسم
        $self = $owner->contacts()->create(['phone_code' => '+965', 'phone' => '55110000', 'sort_order' => 0]);
        $byRole = $owner->contacts()->create(['phone_code' => '+965', 'phone' => '55110001', 'role' => 'المالك', 'name' => 'سالم المالك', 'sort_order' => 1]);
        $wakeel = $owner->contacts()->create(['phone_code' => '+965', 'phone' => '55220000', 'role' => 'الوكيل', 'name' => 'فهد', 'sort_order' => 2]);
        $property = Property::create(array_diff_key($this->payload($lookups, [
            'reference_code' => '601', 'building_name' => 'برج النخيل', 'owner_id' => $owner->id,
        ]), ['amenities' => true]));
        $property->responsibles()->attach([$self->id, $byRole->id, $wakeel->id]);

        $this->actingAs($user)->get(route('dashboard.properties.show', $property))->assertOk()
            ->assertDontSee('سالم المالك')->assertSee('برج النخيل')->assertSee('الوكيل · فهد');
        $this->actingAs($user)->get(route('dashboard.properties.index'))->assertOk()
            ->assertSee('برج النخيل')->assertDontSee('سالم المالك')->assertDontSee('name="owner_id"', false);
        $this->actingAs($user)->get(route('dashboard.properties.edit', $property))->assertOk()
            ->assertDontSee('سالم المالك')->assertDontSee('name="owner_id"', false);

        // اختيار العقار في المهام والمعاينات: لا بحث باسم المالك، والتسمية بالمبنى فقط
        $this->actingAs($user)->getJson(route('dashboard.tasks.property-lookup', ['q' => 'سالم']))->assertOk()->assertExactJson([]);
        $this->actingAs($user)->getJson(route('dashboard.tasks.property-lookup', ['q' => 'النخيل']))->assertOk()
            ->assertJsonPath('0.building', 'مبنى: برج النخيل');

        // الحفظ لا يمسح المالك ولا مسؤوليه المخفيين
        $this->actingAs($user)->put(route('dashboard.properties.update', $property), $this->payload($lookups, ['title' => ['ar' => 'عقار معدّل'], 'building_name' => 'برج النخيل']))
            ->assertSessionHasNoErrors();
        $property->refresh();
        $this->assertSame('عقار معدّل', $property->title);
        $this->assertSame((int) $owner->id, (int) $property->owner_id);
        $this->assertCount(3, $property->responsibles);

        // مع الصلاحية يظهر ويُبحث به
        $this->grant($user, 'properties.view_owner');
        $this->actingAs($user->fresh())->get(route('dashboard.properties.show', $property))->assertOk()->assertSee('سالم المالك');
        $this->actingAs($user->fresh())->getJson(route('dashboard.tasks.property-lookup', ['q' => 'سالم']))->assertOk()->assertJsonCount(1);
    }

    public function test_whatsapp_window_hides_the_owner_name_but_the_sent_message_carries_it(): void
    {
        config(['services.khabeersoft.api_key' => 'wag_test_key', 'services.khabeersoft.base_url' => 'https://gateway.test/api/v1']);
        WhatsappInstance::create(['external_id' => '9', 'name' => 'المكتب', 'status' => 'connected', 'phone' => '96599000000', 'connected_at' => now(), 'checked_at' => now()]);
        Http::fake(['*/messages/send' => Http::response(['id' => 1, 'status' => 'queued'], 202)]);

        $user = $this->userWith(['clients.view', 'clients.view_all', 'clients.edit', 'clients.edit_all']);
        $owner = PropertyOwner::create(['name' => 'سالم المالك', 'phone_code' => '+965', 'phone' => '55110000']);
        $self = $owner->contacts()->create(['phone_code' => '+965', 'phone' => '55110000', 'sort_order' => 0]);
        $property = Property::create(['reference_code' => '12', 'title' => ['ar' => 'شقة', 'en' => 'Flat'], 'owner_id' => $owner->id]);
        $property->responsibles()->attach($self->id);
        $client = Client::create(['name' => 'عميل المعاينة', 'phone_code' => '+965', 'phone' => '66000001']);
        $viewing = $client->viewings()->create(['property_id' => $property->id, 'scheduled_at' => now()->addDay()]);

        $this->actingAs($user);
        $payload = app(WhatsAppService::class)->sendPayload($viewing->load('property.responsibles', 'property.owner', 'client'), WhatsAppTemplates::KIND_OWNER);
        $this->assertSame('المالك', $payload['recipients'][0]['label']);
        $this->assertStringNotContainsString('سالم المالك', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('{اسم_المستلم}', $payload['bodies']['96555110000']);

        $this->post(route('dashboard.viewings.whatsapp', $viewing), [
            'kind' => WhatsAppTemplates::KIND_OWNER, 'to' => '96555110000', 'body' => 'عميلنا العزيز {اسم_المستلم}، المالك: {اسم_المالك}',
        ])->assertSessionHas('success');

        $this->assertSame('عميلنا العزيز سالم المالك، المالك: سالم المالك', WhatsappMessage::firstOrFail()->body);
    }

    public function test_without_view_all_field_visits_are_limited_to_their_creator(): void
    {
        $rep = $this->userWith(['field_owners.view', 'field_owners.edit', 'properties.view', 'properties.create']);
        $other = User::factory()->create();
        $visit = fn (string $name, string $phone, int $by) => FieldOwner::forceCreate([
            'name' => $name, 'phone_code' => '+965', 'phone' => $phone, 'contact_method' => 'visit', 'stage' => 'new', 'created_by' => $by,
        ]);
        $mine = $visit('زيارتي', '99000001', $rep->id);
        $theirs = $visit('زيارة زميلي', '99000002', $other->id);

        $this->actingAs($rep)->get(route('dashboard.field-owners.index'))->assertOk()
            ->assertSee('زيارتي')->assertDontSee('زيارة زميلي')->assertDontSee('name="created_by"', false);
        $this->actingAs($rep)->get(route('dashboard.field-owners.show', $mine))->assertOk();
        $this->actingAs($rep)->get(route('dashboard.field-owners.show', $theirs))->assertNotFound();
        $this->actingAs($rep)->get(route('dashboard.field-owners.edit', $theirs))->assertNotFound();
        $this->actingAs($rep)->put(route('dashboard.field-owners.update', $theirs), [])->assertNotFound();
        $this->actingAs($rep)->get(route('dashboard.properties.create', ['field_owner' => $theirs->id]))->assertNotFound();

        $this->grant($rep, 'field_owners.view_all');
        $this->actingAs($rep->fresh())->get(route('dashboard.field-owners.index'))->assertOk()
            ->assertSee('زيارة زميلي')->assertSee('name="created_by"', false);
        $this->actingAs($rep->fresh())->get(route('dashboard.field-owners.show', $theirs))->assertOk();
    }

    public function test_task_edit_permission_does_not_reach_tasks_the_user_cannot_see(): void
    {
        $editor = $this->userWith(['tasks.view', 'tasks.edit', 'tasks.delete']);
        $colleague = User::factory()->create();
        $foreign = Task::create(['title' => 'مهمة غريبة', 'assignee_id' => $colleague->id, 'created_by' => $colleague->id]);

        // طلبات مباشرة برقم المهمة: كلها ممنوعة (والتعديل قبل رسائل التحقق)
        $this->actingAs($editor)->put(route('dashboard.tasks.update', $foreign), ['title' => 'x', 'priority' => 'low'])->assertForbidden();
        $this->actingAs($editor)->put(route('dashboard.tasks.update', $foreign), [])->assertForbidden();
        $this->actingAs($editor)->patchJson(route('dashboard.tasks.move', $foreign), ['status' => 'done'])->assertForbidden();
        $this->actingAs($editor)->patchJson(route('dashboard.tasks.assign', $foreign), ['assignee_id' => $editor->id])->assertForbidden();
        $this->actingAs($editor)->post(route('dashboard.tasks.comments.store', $foreign), ['body' => 'تعليق'])->assertForbidden();
        $this->actingAs($editor)->delete(route('dashboard.tasks.destroy', $foreign))->assertForbidden();

        $foreign->refresh();
        $this->assertSame('مهمة غريبة', $foreign->title);
        $this->assertSame((int) $colleague->id, (int) $foreign->assignee_id);
        $this->assertDatabaseCount('task_comments', 0);

        // «عرض كل المهام»: يراها ويعدّلها
        $this->grant($editor, 'tasks.view_all');
        $this->actingAs($editor->fresh())->get(route('dashboard.tasks.index'))->assertOk()->assertSee('مهمة غريبة');
        $this->actingAs($editor->fresh())->patchJson(route('dashboard.tasks.move', $foreign), ['status' => 'done'])->assertOk();
        $this->assertSame('done', $foreign->fresh()->status);
    }

    public function test_without_edit_all_an_agent_sees_every_client_but_edits_only_their_own(): void
    {
        $agent = $this->userWith(['clients.view', 'clients.view_all', 'clients.create', 'clients.edit', 'clients.delete', 'contact_requests.view'], ['is_agent' => true]);
        $other = User::factory()->create(['is_agent' => true]);
        $client = fn (string $name, string $phone, array $attrs) => Client::create(['name' => $name, 'phone_code' => '+965', 'phone' => $phone] + $attrs);
        $mine = $client('عميلي', '55000001', ['agent_id' => $agent->id]);
        $recorded = $client('عميل سجلته', '55000002', ['agent_id' => $other->id, 'recorded_by' => $agent->id]);
        $theirs = $client('عميل زميلي', '55000003', ['agent_id' => $other->id]);
        $property = Property::create(['reference_code' => '9', 'title' => ['ar' => 'عقار', 'en' => 'P']]);
        $myViewing = $mine->viewings()->create(['property_id' => $property->id, 'scheduled_at' => now()->addDay()]);
        $theirViewing = $theirs->viewings()->create(['property_id' => $property->id, 'scheduled_at' => now()->addDay()]);

        // يرى عميل زميله (مع «عرض كل العملاء») بلا أدوات تعديل
        $this->actingAs($agent)->get(route('dashboard.clients.show', $theirs))->assertOk()
            ->assertSee('عميل زميلي')->assertDontSee('تعديل البيانات')
            ->assertDontSee(route('dashboard.viewings.outcome', $theirViewing))
            ->assertDontSee(route('dashboard.clients.interactions.store', $theirs));
        $this->actingAs($agent)->get(route('dashboard.clients.show', $mine))->assertOk()->assertSee('تعديل البيانات');
        $this->actingAs($agent)->get(route('dashboard.clients.index'))->assertOk()
            ->assertSee("delAction = '".route('dashboard.clients.destroy', $mine)."'", false)
            ->assertDontSee("delAction = '".route('dashboard.clients.destroy', $theirs)."'", false);

        // ولا يعدّله بأي طريق (حتى بطلب مباشر)
        $this->actingAs($agent)->put(route('dashboard.clients.update', $theirs), ['name' => 'x', 'phone_code' => '+965', 'phone' => '55000003'])->assertForbidden();
        $this->actingAs($agent)->patch(route('dashboard.clients.stage', $theirs), ['stage_id' => 1])->assertForbidden();
        $this->actingAs($agent)->post(route('dashboard.clients.interactions.store', $theirs), ['type' => 'call'])->assertForbidden();
        $this->actingAs($agent)->patchJson(route('dashboard.viewings.notes', $theirViewing), ['notes' => 'x'])->assertForbidden();
        $this->actingAs($agent)->patch(route('dashboard.viewings.outcome', $theirViewing), ['outcome' => 'interested'])->assertForbidden();
        $this->actingAs($agent)->post(route('dashboard.viewings.whatsapp', $theirViewing), ['kind' => WhatsAppTemplates::KIND_OWNER, 'to' => '1', 'body' => 'x'])->assertForbidden();
        $this->actingAs($agent)->delete(route('dashboard.clients.destroy', $theirs))->assertForbidden();
        $this->assertSame('عميل زميلي', $theirs->fresh()->name);
        $this->assertNull($theirViewing->fresh()->notes);

        // ولا يربط طلب تواصل بعميل زميله
        $request = ContactRequest::create(['name' => 'طلب', 'phone' => '+96555000003', 'message' => 'x']);
        $this->actingAs($agent)->post(route('dashboard.requests.convert', $request), ['existing_client_id' => $theirs->id])->assertForbidden();

        // عملاؤه (باسمه أو أضافهم): يعدّلهم (الملاحظة قبل التعديل — فورم التعديل يزامن المعاينات)
        $this->actingAs($agent)->patchJson(route('dashboard.viewings.notes', $myViewing), ['notes' => 'ملاحظة'])->assertOk();
        $this->actingAs($agent)->put(route('dashboard.clients.update', $mine), ['name' => 'عميلي المعدّل', 'phone_code' => '+965', 'phone' => '55000001'])
            ->assertSessionHasNoErrors();
        $this->assertSame('عميلي المعدّل', $mine->fresh()->name);
        $this->actingAs($agent)->post(route('dashboard.clients.interactions.store', $recorded), ['type' => 'call', 'notes' => 'اتصال'])
            ->assertSessionHasNoErrors();

        // مع «تعديل كل العملاء»: الكل
        $this->grant($agent, 'clients.edit_all');
        $this->actingAs($agent->fresh())->patchJson(route('dashboard.viewings.notes', $theirViewing), ['notes' => 'ملاحظة'])->assertOk();
        $this->actingAs($agent->fresh())->get(route('dashboard.clients.show', $theirs))->assertOk()->assertSee('تعديل البيانات');
    }

    public function test_clients_edit_all_migration_goes_to_roles_that_edit_clients(): void
    {
        $sales = Role::create(['name' => 'sales-agent', 'guard_name' => 'web']);
        $viewer = Role::create(['name' => 'accountant', 'guard_name' => 'web']);
        $sales->givePermissionTo($this->permissions(['clients.view', 'clients.edit']));
        $viewer->givePermissionTo($this->permissions(['clients.view']));

        (require database_path('migrations/2026_11_29_000003_add_clients_edit_all_permission.php'))->up();

        $this->assertTrue($sales->fresh()->hasPermissionTo('clients.edit_all'));
        $this->assertFalse($viewer->fresh()->hasPermissionTo('clients.edit_all'));
    }

    public function test_migration_keeps_existing_roles_working_as_before(): void
    {
        $sales = Role::create(['name' => 'sales-agent', 'guard_name' => 'web']);
        $manager = Role::create(['name' => 'property-manager', 'guard_name' => 'web']);
        $admin = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $sales->givePermissionTo($this->permissions(['properties.view', 'field_owners.view', 'tasks.view', 'tasks.edit']));
        $manager->givePermissionTo($this->permissions(['properties.view', 'properties.edit']));

        (require database_path('migrations/2026_11_29_000002_add_ownership_permissions.php'))->up();

        $sales = $sales->fresh();
        $manager = $manager->fresh();
        $this->assertTrue($sales->hasPermissionTo('properties.view_owner'));
        $this->assertTrue($sales->hasPermissionTo('field_owners.view_all'));
        $this->assertFalse($sales->hasPermissionTo('properties.edit_all'));
        $this->assertFalse($sales->hasPermissionTo('tasks.view_all'));
        $this->assertTrue($manager->hasPermissionTo('properties.edit_all'));
        $this->assertTrue($manager->hasPermissionTo('properties.assign'));
        $this->assertFalse($manager->hasPermissionTo('tasks.view_all'));
        $this->assertTrue($admin->fresh()->hasPermissionTo('tasks.view_all'));
    }

    public function test_permission_matrix_lists_the_ownership_permissions(): void
    {
        $admin = $this->userWith(['permissions.view', 'permissions.edit']);
        $role = Role::create(['name' => 'sales-agent', 'guard_name' => 'web', 'description' => 'مندوب مبيعات']);

        $this->actingAs($admin)->get(route('dashboard.permissions.index', ['role' => $role->id]))->assertOk()
            ->assertSee('تعديل كل العقارات')->assertSee('تغيير مندوب المبيعات للعقار')->assertSee('عرض مالك العقار')
            ->assertSee('عرض كل الزيارات الميدانية')->assertSee('عرض كل المهام')->assertSee('تعديل كل العملاء')
            ->assertSee('value="tasks.view_all"', false);

        $this->actingAs($admin)->put(route('dashboard.permissions.update'), [
            'role_id' => $role->id,
            'permissions' => ['properties.view', 'properties.view_owner', 'tasks.view_all'],
        ])->assertRedirect();

        $this->assertTrue($role->fresh()->hasPermissionTo('properties.view_owner'));
        $this->assertTrue($role->fresh()->hasPermissionTo('tasks.view_all'));
    }

    // ===== Helpers =====

    private function userWith(array $permissions, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->givePermissionTo($this->permissions($permissions));

        return $user;
    }

    private function grant(User $user, string $permission): void
    {
        $user->givePermissionTo($this->permissions([$permission]));
    }

    /** @return array<int, Permission> */
    private function permissions(array $names): array
    {
        return array_map(fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']), $names);
    }

    /** @return array{city: City, area: Area, category: PropertyCategory, unitType: UnitType, status: PropertyStatus} */
    private function lookups(): array
    {
        $city = City::create(['name' => ['ar' => 'حولي', 'en' => 'Hawalli']]);

        return [
            'city' => $city,
            'area' => Area::create(['name' => ['ar' => 'السالمية', 'en' => 'Salmiya'], 'city_id' => $city->id]),
            'category' => PropertyCategory::create(['name' => ['ar' => 'سكني', 'en' => 'Residential'], 'key' => 'residential']),
            'unitType' => UnitType::create(['name' => ['ar' => 'شقة', 'en' => 'Apartment'], 'category' => 'residential']),
            'status' => PropertyStatus::create(['name' => ['ar' => 'متاح', 'en' => 'Available'], 'key' => 'available']),
        ];
    }

    private function payload(array $lookups, array $overrides = []): array
    {
        return array_merge([
            'title' => ['ar' => 'شقة للبيع', 'en' => 'Flat'],
            'city_id' => $lookups['city']->id,
            'area_id' => $lookups['area']->id,
            'category_id' => $lookups['category']->id,
            'unit_type_id' => $lookups['unitType']->id,
            'purpose' => 'sale',
            'price' => 1000,
            'status_id' => $lookups['status']->id,
            'amenities' => [],
        ], $overrides);
    }
}
