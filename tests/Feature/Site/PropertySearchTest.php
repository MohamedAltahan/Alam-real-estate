<?php

namespace Tests\Feature\Site;

use App\Models\Property;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** بحث الموقع الحر: الرقم المرجعي أو اسم العقار أو اسم المبنى */
class PropertySearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // الأقدم هو المطابق تماماً، فترتيب «الأحدث» وحده كان سيضعه ثانياً
        Carbon::setTestNow(now()->subDays(3));
        Property::create(['reference_code' => '31', 'title' => ['ar' => 'شقة الرقم المطابق', 'en' => 'Exact ref flat']]);
        Carbon::setTestNow(now()->addDays(2));
        Property::create(['reference_code' => '131', 'title' => ['ar' => 'شقة الرقم الأطول', 'en' => 'Longer ref flat']]);
        Carbon::setTestNow();
        Property::create(['reference_code' => '500', 'title' => ['ar' => 'شقة مفروشة في السالمية', 'en' => 'Salmiya flat']]);
        Property::create(['reference_code' => '600', 'title' => ['ar' => 'دور أرضي', 'en' => 'Ground floor'], 'building_name' => 'برج الحمرا']);
    }

    public function test_home_search_box_has_a_free_text_name_or_reference_field(): void
    {
        $this->get(route('site.home'))
            ->assertOk()
            ->assertSee('name="q"', false)
            ->assertSee('ابحث باسم العقار أو المبنى أو الرقم المرجعي')
            ->assertDontSee('name="reference"', false);
    }

    public function test_search_matches_property_name(): void
    {
        $this->get(route('site.properties', ['q' => 'مفروشة']))
            ->assertOk()
            ->assertSee('شقة مفروشة في السالمية')
            ->assertDontSee('دور أرضي')
            ->assertDontSee('شقة الرقم المطابق');
    }

    public function test_search_matches_building_name(): void
    {
        $this->get(route('site.properties', ['q' => 'الحمرا']))
            ->assertOk()
            ->assertSee('دور أرضي')
            ->assertDontSee('شقة مفروشة في السالمية');
    }

    public function test_numeric_search_matches_the_reference_exactly(): void
    {
        // «31» رقم عقار موجود ⇒ يظهر وحده، بلا 131
        $this->get(route('site.properties', ['q' => '31']))
            ->assertOk()
            ->assertSee('شقة الرقم المطابق')
            ->assertDontSee('شقة الرقم الأطول')
            ->assertDontSee('شقة مفروشة في السالمية');

        // «13» ليس رقم عقار ⇒ لا نتائج (لا 131 ولا غيره)
        $this->get(route('site.properties', ['q' => '13']))
            ->assertOk()
            ->assertDontSee('شقة الرقم الأطول')
            ->assertDontSee('شقة الرقم المطابق')
            ->assertDontSee('شقة مفروشة في السالمية');
    }

    public function test_exact_reference_ignores_the_category_tab_of_the_home_search(): void
    {
        $residential = \App\Models\PropertyCategory::create(['name' => ['ar' => 'سكني', 'en' => 'Residential'], 'key' => 'residential']);
        $commercial = \App\Models\PropertyCategory::create(['name' => ['ar' => 'تجاري', 'en' => 'Commercial'], 'key' => 'commercial']);
        Property::where('reference_code', '31')->update(['category_id' => $commercial->id]);

        // البحث من تبويب «سكني» برقم عقار تجاري يجده
        $this->get(route('site.properties', ['home' => 1, 'category' => $residential->id, 'q' => '31']))
            ->assertOk()
            ->assertSee('شقة الرقم المطابق');
    }

    public function test_filters_chosen_on_the_properties_page_stay_with_an_exact_reference(): void
    {
        $commercial = \App\Models\PropertyCategory::create(['name' => ['ar' => 'تجاري', 'en' => 'Commercial'], 'key' => 'commercial', 'is_active' => true]);
        Property::where('reference_code', '31')->update(['category_id' => $commercial->id]);

        // الاختيار يبقى معلَّماً ويُطبَّق مع الرقم (131 بلا تصنيف فلا يظهر)
        $this->get(route('site.properties', ['q' => '31', 'category' => $commercial->id]))
            ->assertOk()
            ->assertSee('شقة الرقم المطابق')
            ->assertDontSee('شقة الرقم الأطول')
            ->assertSee('name="category" value="'.$commercial->id.'" checked', false);

        $this->get(route('site.properties', ['q' => '31', 'price' => '50000+']))
            ->assertDontSee('شقة الرقم المطابق');
    }

    public function test_reference_search_preselects_the_property_category_and_unit_type(): void
    {
        $residential = \App\Models\PropertyCategory::create(['name' => ['ar' => 'سكني', 'en' => 'Residential'], 'key' => 'residential', 'is_active' => true]);
        $villa = \App\Models\UnitType::create(['name' => ['ar' => 'فيلا', 'en' => 'Villa'], 'category' => 'residential', 'is_active' => true]);
        Property::where('reference_code', '31')->update(['category_id' => $residential->id, 'unit_type_id' => $villa->id]);

        $this->get(route('site.properties', ['home' => 1, 'q' => '31']))
            ->assertOk()
            ->assertSee('name="category" value="'.$residential->id.'" checked', false)
            ->assertSee('name="unit_type" value="'.$villa->id.'" checked', false);
    }

    public function test_search_term_is_kept_in_the_filters_panel(): void
    {
        $this->get(route('site.properties', ['q' => 'الحمرا']))
            ->assertOk()
            ->assertSee('name="q" value="الحمرا"', false);
    }
}
