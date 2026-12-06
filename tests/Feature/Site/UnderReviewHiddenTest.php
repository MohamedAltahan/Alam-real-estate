<?php

namespace Tests\Feature\Site;

use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** عقار «قيد التدقيق» لم يُعتمد بعد ⇒ لا يظهر في أي مكان على الموقع العام */
class UnderReviewHiddenTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Property $live;

    private Property $review;

    protected function setUp(): void
    {
        parent::setUp();

        $available = PropertyStatus::create(['name' => ['ar' => 'متاح', 'en' => 'Available'], 'key' => 'available']);
        $review = PropertyStatus::create(['name' => ['ar' => 'قيد التدقيق', 'en' => 'Under Review'], 'key' => PropertyStatus::KEY_REVIEW]);

        $this->agent = User::factory()->create(['is_agent' => true, 'status' => 'active']);
        $base = ['agent_id' => $this->agent->id, 'is_featured' => true, 'purpose' => 'rent'];

        $this->live = Property::create($base + ['reference_code' => '701', 'title' => ['ar' => 'شقة منشورة', 'en' => 'Live flat'], 'status_id' => $available->id]);
        $this->review = Property::create($base + ['reference_code' => '702', 'title' => ['ar' => 'مكتب تحت المراجعة', 'en' => 'Pending office'], 'status_id' => $review->id]);
    }

    public function test_listing_home_and_agent_pages_skip_under_review_properties(): void
    {
        foreach ([route('site.properties'), route('site.home'), route('site.agent', $this->agent)] as $url) {
            $this->get($url)->assertOk()->assertSee('شقة منشورة')->assertDontSee('مكتب تحت المراجعة');
        }
    }

    public function test_reference_search_does_not_find_an_under_review_property(): void
    {
        $this->get(route('site.properties', ['q' => '702']))->assertOk()->assertDontSee('مكتب تحت المراجعة');
    }

    public function test_its_page_is_not_found_and_it_is_not_counted_for_the_agent(): void
    {
        $this->get(route('site.property', $this->review))->assertNotFound();

        $page = $this->get(route('site.property', $this->live))->assertOk()->getContent();
        $this->assertStringNotContainsString('مكتب تحت المراجعة', $page);
        $this->assertMatchesRegularExpression('~text-lg font-bold text-ink tabular-nums">1</p>~u', $page);
    }

    public function test_approving_it_publishes_it(): void
    {
        $this->review->update(['status_id' => $this->live->status_id]);

        $this->get(route('site.properties'))->assertOk()->assertSee('مكتب تحت المراجعة');
        $this->get(route('site.property', $this->review))->assertOk();
    }
}
