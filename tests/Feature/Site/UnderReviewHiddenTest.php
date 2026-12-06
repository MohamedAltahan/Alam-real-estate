<?php

namespace Tests\Feature\Site;

use App\Models\Property;
use App\Models\PropertyStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** عقار «قيد التدقيق» أو «قيد الإنتظار» غير منشور ⇒ لا يظهر في أي مكان على الموقع العام */
class UnderReviewHiddenTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Property $live;

    private Property $review;

    private Property $pending;

    protected function setUp(): void
    {
        parent::setUp();

        $available = PropertyStatus::create(['name' => ['ar' => 'متاح', 'en' => 'Available'], 'key' => 'available']);
        $review = PropertyStatus::create(['name' => ['ar' => 'قيد التدقيق', 'en' => 'Under Review'], 'key' => PropertyStatus::KEY_REVIEW]);
        $pending = PropertyStatus::create(['name' => ['ar' => 'قيد الإنتظار', 'en' => 'Pending'], 'key' => PropertyStatus::KEY_PENDING]);

        $this->agent = User::factory()->create(['is_agent' => true, 'status' => 'active']);
        $base = ['agent_id' => $this->agent->id, 'is_featured' => true, 'purpose' => 'rent'];

        $this->live = Property::create($base + ['reference_code' => '701', 'title' => ['ar' => 'شقة منشورة', 'en' => 'Live flat'], 'status_id' => $available->id]);
        $this->review = Property::create($base + ['reference_code' => '702', 'title' => ['ar' => 'مكتب تحت المراجعة', 'en' => 'Review office'], 'status_id' => $review->id]);
        $this->pending = Property::create($base + ['reference_code' => '703', 'title' => ['ar' => 'محل منتظر', 'en' => 'Pending shop'], 'status_id' => $pending->id]);
    }

    public function test_listing_home_and_agent_pages_skip_unpublished_properties(): void
    {
        foreach ([route('site.properties'), route('site.home'), route('site.agent', $this->agent)] as $url) {
            $this->get($url)->assertOk()->assertSee('شقة منشورة')
                ->assertDontSee('مكتب تحت المراجعة')->assertDontSee('محل منتظر');
        }
    }

    public function test_reference_search_does_not_find_unpublished_properties(): void
    {
        $this->get(route('site.properties', ['q' => '702']))->assertOk()->assertDontSee('مكتب تحت المراجعة');
        $this->get(route('site.properties', ['q' => '703']))->assertOk()->assertDontSee('محل منتظر');
    }

    public function test_their_pages_are_not_found_and_they_are_not_counted_for_the_agent(): void
    {
        $this->get(route('site.property', $this->review))->assertNotFound();
        $this->get(route('site.property', $this->pending))->assertNotFound();

        $page = $this->get(route('site.property', $this->live))->assertOk()->getContent();
        $this->assertStringNotContainsString('مكتب تحت المراجعة', $page);
        $this->assertStringNotContainsString('محل منتظر', $page);
        $this->assertMatchesRegularExpression('~text-lg font-bold text-ink tabular-nums">1</p>~u', $page);
    }

    public function test_changing_the_status_publishes_them(): void
    {
        $this->review->update(['status_id' => $this->live->status_id]);
        $this->pending->update(['status_id' => $this->live->status_id]);

        $this->get(route('site.properties'))->assertOk()->assertSee('مكتب تحت المراجعة')->assertSee('محل منتظر');
        $this->get(route('site.property', $this->review))->assertOk();
        $this->get(route('site.property', $this->pending))->assertOk();
    }
}
