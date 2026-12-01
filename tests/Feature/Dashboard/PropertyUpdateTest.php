<?php

namespace Tests\Feature\Dashboard;

use App\Models\Area;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyStatus;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PropertyUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->user = User::factory()->create();
        foreach (['properties.view', 'properties.view_commission', 'properties.edit', 'properties.edit_all', 'properties.assign', 'properties.change_status'] as $permission) {
            $this->user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $area = Area::create(['name' => ['ar' => 'السالمية', 'en' => 'Salmiya']]);
        $category = PropertyCategory::create(['name' => ['ar' => 'سكني', 'en' => 'Residential'], 'key' => 'residential']);
        $unitType = UnitType::create(['name' => ['ar' => 'شقة', 'en' => 'Apartment'], 'category' => 'residential']);
        $status = PropertyStatus::create([
            'name' => ['ar' => 'متاح', 'en' => 'Available'],
            'key' => 'available',
        ]);
        $this->property = Property::create([
            'reference_code' => '900',
            'title' => ['ar' => 'عقار قديم', 'en' => 'Old property'],
            'area_id' => $area->id,
            'category_id' => $category->id,
            'unit_type_id' => $unitType->id,
            'status_id' => $status->id,
            'purpose' => 'sale',
            'price' => 100000,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'title' => ['ar' => 'عقار محدث', 'en' => 'Updated property'],
            'short_description' => ['ar' => '', 'en' => ''],
            'description' => ['ar' => '', 'en' => ''],
            'specifications' => ['ar' => '', 'en' => ''],
            'area_id' => $this->property->area_id,
            'category_id' => $this->property->category_id,
            'unit_type_id' => $this->property->unit_type_id,
            'purpose' => 'sale',
            'price' => 125000,
            'status_id' => $this->property->status_id,
            'amenities' => [],
        ];
    }

    public function test_property_can_be_updated_with_a_gallery_image(): void
    {
        $this->actingAs($this->user)->put(route('dashboard.properties.update', $this->property), $this->payload([
            'gallery' => [UploadedFile::fake()->image('gallery.jpg', 800, 600)],
        ]))->assertRedirect(route('dashboard.properties.show', $this->property))
            ->assertSessionHasNoErrors();

        $property = $this->property->refresh();
        $this->assertSame('عقار محدث', $property->getTranslation('title', 'ar'));
        $this->assertSame('125000.000', $property->price);
        $this->assertCount(1, $property->getMedia('gallery'));
    }

    public function test_edit_form_sends_deleted_photos_under_the_names_the_update_reads(): void
    {
        $this->actingAs($this->user)->get(route('dashboard.properties.edit', $this->property))
            ->assertOk()
            ->assertSee('name="cover_removed[]"', false)
            ->assertSee('name="gallery_removed[]"', false);
    }

    public function test_deleted_photos_are_removed_while_new_ones_are_added(): void
    {
        $cover = $this->property->addMedia(UploadedFile::fake()->image('cover.jpg', 800, 600))->toMediaCollection('cover');
        $keep = $this->property->addMedia(UploadedFile::fake()->image('keep.jpg', 800, 600))->toMediaCollection('gallery');
        $drop = $this->property->addMedia(UploadedFile::fake()->image('drop.jpg', 800, 600))->toMediaCollection('gallery');

        $this->actingAs($this->user)->put(route('dashboard.properties.update', $this->property), $this->payload([
            'cover_removed' => [$cover->id],
            'gallery_removed' => [$drop->id],
            'gallery' => [UploadedFile::fake()->image('new.jpg', 800, 600)],
        ]))->assertRedirect(route('dashboard.properties.show', $this->property))
            ->assertSessionHasNoErrors();

        $property = $this->property->refresh();
        $this->assertNull($property->getFirstMedia('cover'));
        $this->assertEqualsCanonicalizing(
            ['keep.jpg', 'new.jpg'],
            $property->getMedia('gallery')->pluck('file_name')->all(),
        );
        $this->assertDatabaseMissing('media', ['id' => $drop->id]);
        $this->assertDatabaseHas('media', ['id' => $keep->id]);
    }
}
