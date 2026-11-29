<?php

namespace Tests\Feature\Dashboard;

use App\Models\Client;
use App\Models\ClientStage;
use App\Models\ClientViewing;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * الحالة مربوطة بالمعاينات من كل مكان: فورم العميل وتسجيل التواصل بنفس قواعد قائمة الحالة،
 * وإضافة معاينة تنقل العميل إلى «معاينة العقار» (للأمام فقط)، وأمر تصحيح البيانات السابقة.
 */
class ClientStageViewingsLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Property $flat;

    private Property $villa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        foreach (['clients.view', 'clients.view_all', 'clients.create', 'clients.edit', 'clients.edit_all', 'clients.assign'] as $name) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }

        $stages = [
            ['new', 'طلب جديد', 0, false], ['potential', 'عميل محتمل', 1, false], ['viewing', 'معاينة العقار', 2, false],
            ['negotiating', 'تفاوض', 3, false], ['closed_won', 'ربح', 4, true], ['closed_lost', 'خسارة', 5, true],
        ];
        foreach ($stages as [$key, $name, $order, $final]) {
            ClientStage::updateOrCreate(['key' => $key], ['name' => ['ar' => $name, 'en' => $key], 'color' => '#2E7D5B', 'sort_order' => $order, 'is_final' => $final, 'is_active' => true]);
        }

        $this->flat = Property::create(['reference_code' => '701', 'title' => ['ar' => 'شقة', 'en' => 'Flat']]);
        $this->villa = Property::create(['reference_code' => '702', 'title' => ['ar' => 'فيلا', 'en' => 'Villa']]);
    }

    public function test_the_client_form_won_stage_marks_the_chosen_property_won(): void
    {
        $client = $this->clientWith('viewing', [[$this->flat, 'interested'], [$this->villa, 'studying']]);

        // بلا اختيار وللعميل عقاران ⇒ خطأ ولا يتغير شيء
        $this->putForm($client, ['stage_id' => $this->stage('closed_won')->id])->assertSessionHasErrors('won_property_id');
        $this->assertSame('viewing', $client->refresh()->stage->key);

        $this->putForm($client, ['stage_id' => $this->stage('closed_won')->id, 'won_property_id' => $this->flat->id])->assertSessionHasNoErrors();

        $this->assertSame('closed_won', $client->refresh()->stage->key);
        $this->assertNotNull($client->won_at);
        $this->assertSame(['won', 'not_interested'], $this->outcomes($client));
    }

    public function test_won_with_a_single_property_picks_it_without_asking(): void
    {
        $client = $this->clientWith('viewing', [[$this->flat, 'interested'], [$this->flat, 'pending']]);

        $this->putForm($client, ['stage_id' => $this->stage('closed_won')->id])->assertSessionHasNoErrors();

        $this->assertSame(['won', 'won'], $this->outcomes($client));
    }

    public function test_saving_the_form_without_changing_the_stage_keeps_the_outcomes(): void
    {
        $client = $this->clientWith('closed_won', [[$this->flat, 'won'], [$this->villa, 'not_interested']]);

        $this->putForm($client, ['stage_id' => $client->stage_id])->assertSessionHasNoErrors();
        $this->putForm($client, ['stage_id' => ''])->assertSessionHasNoErrors();   // الخيار الفارغ = بدون تغيير

        $this->assertSame('closed_won', $client->refresh()->stage->key);
        $this->assertSame(['won', 'not_interested'], $this->outcomes($client));
    }

    public function test_logging_an_interaction_with_won_or_lost_updates_the_viewings(): void
    {
        $client = $this->clientWith('viewing', [[$this->flat, 'interested'], [$this->villa, 'pending']]);

        $this->actingAs($this->user)->from(route('dashboard.clients.show', $client))
            ->post(route('dashboard.clients.interactions.store', $client), ['type' => 'call', 'stage_id' => $this->stage('closed_won')->id])
            ->assertSessionHasErrors('won_property_id');
        $this->assertSame(0, $client->interactions()->count());   // التواصل لا يُحفظ بلا عقار الربح

        $this->actingAs($this->user)->post(route('dashboard.clients.interactions.store', $client), [
            'type' => 'call', 'stage_id' => $this->stage('closed_won')->id, 'won_property_id' => $this->villa->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('closed_won', $client->refresh()->stage->key);
        $this->assertSame(['not_interested', 'won'], $this->outcomes($client));

        $this->actingAs($this->user)->post(route('dashboard.clients.interactions.store', $client), [
            'type' => 'meeting', 'stage_id' => $this->stage('closed_lost')->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('closed_lost', $client->refresh()->stage->key);
        $this->assertSame(['not_interested', 'not_interested'], $this->outcomes($client));
    }

    public function test_adding_a_viewing_moves_an_early_client_to_the_viewing_stage(): void
    {
        $client = $this->clientWith('potential', []);

        $this->putForm($client, ['stage_id' => $client->stage_id, 'viewings' => [$this->row($this->flat)]])->assertSessionHasNoErrors();

        $this->assertSame('viewing', $client->refresh()->stage->key);

        // إضافة معاينة لعميل جديد من فورم الإضافة
        $this->actingAs($this->user)->post(route('dashboard.clients.store'), [
            'name' => 'عميل جديد', 'phone_code' => '+965', 'phone' => '55002233', 'viewings' => [$this->row($this->villa)],
        ])->assertSessionHasNoErrors();

        $this->assertSame('viewing', Client::where('name', 'عميل جديد')->firstOrFail()->stage->key);
    }

    public function test_adding_a_viewing_never_moves_a_client_backwards(): void
    {
        foreach (['negotiating', 'closed_won', 'closed_lost'] as $key) {
            $client = $this->clientWith($key, []);

            $this->putForm($client, ['stage_id' => $client->stage_id, 'viewings' => [$this->row($this->flat)]])->assertSessionHasNoErrors();

            $this->assertSame($key, $client->refresh()->stage->key);
        }

        // تعديل معاينة قائمة (بدون إضافة) لا يغيّر الحالة
        $client = $this->clientWith('potential', [[$this->flat, 'pending']]);
        $viewing = $client->viewings()->first();
        $this->putForm($client, ['stage_id' => $client->stage_id, 'viewings' => [['id' => $viewing->id] + $this->row($this->flat)]])->assertSessionHasNoErrors();

        $this->assertSame('potential', $client->refresh()->stage->key);
    }

    public function test_the_form_and_interaction_log_show_the_won_property_picker(): void
    {
        $client = $this->clientWith('viewing', [[$this->flat, 'interested']]);

        $this->actingAs($this->user)->get(route('dashboard.clients.show', $client))
            ->assertOk()
            ->assertSee('stagePicker(', false)
            ->assertSee('name="won_property_id"', false)
            ->assertSee('تم الربح على أي عقار؟');
    }

    public function test_the_sync_command_fixes_older_clients(): void
    {
        $single = $this->clientWith('closed_won', [[$this->flat, 'interested'], [$this->villa, 'not_interested']]);
        $ambiguous = $this->clientWith('closed_won', [[$this->flat, 'interested'], [$this->villa, 'interested']]);
        $lost = $this->clientWith('closed_lost', [[$this->flat, 'interested']]);
        $early = $this->clientWith('potential', [[$this->flat, 'pending']]);
        $done = $this->clientWith('closed_won', [[$this->flat, 'won']]);

        // العرض فقط لا يغيّر شيئاً
        $this->artisan('clients:sync-stage-viewings')->assertSuccessful();
        $this->assertSame(['interested', 'not_interested'], $this->outcomes($single));
        $this->assertSame('potential', $early->refresh()->stage->key);

        $this->artisan('clients:sync-stage-viewings', ['--apply' => true])
            ->expectsOutputToContain('تم تعديل 3 عميل.')
            ->assertSuccessful();

        $this->assertSame(['won', 'not_interested'], $this->outcomes($single));
        $this->assertSame(['interested', 'interested'], $this->outcomes($ambiguous));   // يُترك للاختيار اليدوي
        $this->assertSame(['not_interested'], $this->outcomes($lost));
        $this->assertSame('viewing', $early->refresh()->stage->key);
        $this->assertSame(['won'], $this->outcomes($done));
    }

    /** @param  array<int, array{0: Property, 1: string}>  $viewings */
    private function clientWith(string $stage, array $viewings): Client
    {
        static $phone = 55100000;

        $client = Client::create(['name' => 'عميل '.$stage, 'phone_code' => '+965', 'phone' => (string) ++$phone, 'stage_id' => $this->stage($stage)->id]);

        foreach ($viewings as [$property, $outcome]) {
            $client->viewings()->create(['property_id' => $property->id, 'scheduled_at' => now()->subDay(), 'outcome' => $outcome]);
        }

        return $client;
    }

    private function putForm(Client $client, array $data)
    {
        $viewings = $client->viewings()->orderBy('id')->get()->map(fn (ClientViewing $v) => [
            'id' => $v->id, 'property_id' => $v->property_id, 'scheduled_at' => $v->scheduled_at->format('Y-m-d H:i'), 'in_person' => '1', 'outcome' => $v->outcome,
        ])->all();

        return $this->actingAs($this->user)->from(route('dashboard.clients.show', $client))
            ->put(route('dashboard.clients.update', $client), $data + [
                'name' => $client->name, 'phone_code' => '+965', 'phone' => $client->phone, 'viewings' => $viewings,
            ]);
    }

    private function row(Property $property): array
    {
        return ['property_id' => $property->id, 'scheduled_at' => now()->addDay()->format('Y-m-d H:i'), 'in_person' => '1', 'outcome' => 'pending'];
    }

    /** @return list<string> نتائج المعاينات بترتيب إضافتها */
    private function outcomes(Client $client): array
    {
        // العلاقة مرتبة بالموعد — هنا بترتيب الإضافة
        return ClientViewing::where('client_id', $client->id)->orderBy('id')->pluck('outcome')->all();
    }

    private function stage(string $key): ClientStage
    {
        return ClientStage::where('key', $key)->firstOrFail();
    }
}
