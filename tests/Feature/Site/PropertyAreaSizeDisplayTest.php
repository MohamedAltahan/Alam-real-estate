<?php

namespace Tests\Feature\Site;

use App\Models\Property;
use App\Models\PropertyStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** المساحة على الموقع العام: 30 م² تظهر 30 وليس 3 (كان الأصفار الحقيقية تُحذف) */
class PropertyAreaSizeDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_area_size_keeps_its_real_zeros_on_card_and_property_page(): void
    {
        $status = PropertyStatus::create(['name' => ['ar' => 'متاح', 'en' => 'Available'], 'key' => 'available']);

        $cases = ['30' => '30 م²', '100' => '100 م²', '1200' => '1,200 م²', '30.5' => '30.5 م²', '250.25' => '250.25 م²'];

        foreach ($cases as $size => $expected) {
            $p = Property::create([
                'reference_code' => 'A'.str_replace('.', '', $size),
                'title' => ['ar' => 'عقار '.$size, 'en' => 'P '.$size],
                'status_id' => $status->id,
                'area_size' => $size,
            ]);

            $this->get(route('site.property', $p))->assertOk()->assertSee('</svg>'.$expected, false);
        }

        $list = $this->get(route('site.properties'))->assertOk();
        foreach ($cases as $expected) {
            $list->assertSee('</svg>'.$expected, false);
        }
    }
}
