<?php

namespace Tests\Feature\Site;

use App\Models\PageSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** بانر «عروض مميزة»: سلايدر صور فقط، لكل صورة رابط اختياري يفتح عند الضغط عليها */
class OffersBannerTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->editor = User::factory()->create();
        foreach (['website.view', 'website.edit'] as $name) {
            $this->editor->givePermissionTo(Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
        }
    }

    public function test_slides_keep_their_order_links_height_and_interval(): void
    {
        $this->save(['visible' => 1, 'height' => 320, 'interval' => 7], [
            'slide-b' => ['link' => 'www.example.com/offer', 'image' => $this->image()],
            'slide-a' => ['link' => '/properties?city=1', 'image' => $this->image()],
        ]);

        $section = $this->section();

        $this->assertSame([
            ['collection' => 'slide-b', 'link' => 'https://www.example.com/offer'],
            ['collection' => 'slide-a', 'link' => '/properties?city=1'],
        ], $section->getTranslation('content', 'ar')['slides']);

        $html = $this->get(route('site.home'))
            ->assertOk()
            ->assertSee('--banner-ratio: 1232 / 320; --banner-ratio-m: 1232 / 320', false)
            ->assertDontSee('<source media="(max-width: 639px)"', false)
            ->assertSee('seconds: 7', false)
            ->assertSee('href="https://www.example.com/offer"', false)
            ->assertSee('target="_blank" rel="noopener"', false)
            ->assertSee('href="/properties?city=1"', false)
            ->assertSee('count: 2', false)
            ->assertDontSee('اكتشف العروض')
            ->assertDontSee('slides[current]', false)
            ->assertDontSee('bg-primary-950/55')
            ->getContent();

        $this->assertLessThan(strpos($html, $section->imageUrl('slide-a')), strpos($html, $section->imageUrl('slide-b')));
    }

    public function test_slide_without_link_is_not_clickable(): void
    {
        $this->save(['visible' => 1], [
            'slide-x' => ['link' => '', 'image' => $this->image()],
        ]);

        $this->get(route('site.home'))
            ->assertOk()
            ->assertSee($this->section()->imageUrl('slide-x'), false)
            ->assertDontSee('aria-label="عرض العرض', false);
    }

    public function test_banner_needs_images_and_can_be_hidden(): void
    {
        $this->save(['visible' => 1]);
        $this->get(route('site.home'))->assertOk()->assertDontSee('bannerSlider', false);

        $this->save(['visible' => 0], ['slide-a' => ['image' => $this->image()]]);
        $this->get(route('site.home'))->assertOk()->assertDontSee('bannerSlider', false);

        $this->save(['visible' => 1], ['slide-a' => ['link' => '']]);
        $this->get(route('site.home'))->assertOk()->assertSee('bannerSlider', false);
    }

    public function test_unsafe_links_are_dropped_and_slides_without_images_ignored(): void
    {
        $this->save(['visible' => 1], [
            'slide-x' => ['link' => 'javascript:alert(1)', 'image' => $this->image()],
            'slide-empty' => ['link' => 'https://example.com'],
        ]);

        $this->assertSame([['collection' => 'slide-x', 'link' => null]], $this->section()->getTranslation('content', 'ar')['slides']);
    }

    public function test_removed_slide_loses_its_image(): void
    {
        $this->save(['visible' => 1], [
            'slide-a' => ['image' => $this->image()],
            'slide-b' => ['image' => $this->image()],
        ]);
        $this->save(['visible' => 1], ['slide-b' => ['link' => '']]);

        $section = $this->section();

        $this->assertNull($section->getFirstMedia('slide-a'));
        $this->assertNotNull($section->getFirstMedia('slide-b'));
        $this->assertCount(1, $section->getTranslation('content', 'ar')['slides']);
    }

    public function test_old_title_icon_button_and_destination_are_dropped_on_save(): void
    {
        $this->save(['visible' => 1]);
        $section = $this->section();
        $section->setTranslation('content', 'ar', ['title' => 'قديم', 'link' => ['city' => '1'], 'button' => 'اكتشف']);
        $section->save();
        $section->addMedia($this->image())->toMediaCollection('image');

        $this->save(['visible' => 1]);

        $section = $this->section();
        $content = $section->getTranslation('content', 'ar');
        $this->assertArrayNotHasKey('title', $content);
        $this->assertArrayNotHasKey('link', $content);
        $this->assertArrayNotHasKey('button', $content);
        $this->assertNull($section->getFirstMedia('image'));
    }

    public function test_old_background_image_becomes_the_first_slide(): void
    {
        $this->save(['visible' => 1, 'height' => 250]);
        $section = $this->section();
        $section->addMedia($this->image())->toMediaCollection('background');

        (require database_path('migrations/2026_11_29_000001_move_offers_banner_background_into_slides.php'))->up();

        $section->refresh();
        $this->assertNull($section->getFirstMedia('background'));
        $this->assertNotNull($section->getFirstMedia('slide-legacy'));
        $this->assertSame([['collection' => 'slide-legacy', 'link' => null]], $section->getTranslation('content', 'en')['slides']);
        $this->assertSame(250, $section->getTranslation('content', 'ar')['height']);
    }

    public function test_dashboard_shows_only_the_banner_controls_that_remain(): void
    {
        $this->save(['visible' => 1], ['slide-a' => ['link' => '/x', 'image' => $this->image()]]);

        $this->actingAs($this->editor)->get(route('dashboard.website.index'))
            ->assertOk()
            ->assertSee('slide-a')
            ->assertSee('featured_slides[${row.uid}][image]', false)
            ->assertSee('name="featured[visible]"', false)
            ->assertSee('name="featured[height]"', false)
            ->assertSee('name="featured[interval]"', false)
            ->assertSee('name="featured[mobile_height]"', false)
            ->assertSee('featured_slides[${row.uid}][mobile]', false)
            ->assertDontSee('name="featured[title_ar]"', false)
            ->assertDontSee('name="featured[button_ar]"', false)
            ->assertDontSee('name="featured[image]"', false)
            ->assertDontSee('name="featured[link][category]"', false);
    }

    public function test_mobile_image_is_optional_and_sets_the_mobile_ratio(): void
    {
        $this->save(['visible' => 1, 'height' => 300, 'mobile_height' => 450], [
            'slide-a' => ['image' => $this->image(), 'mobile' => UploadedFile::fake()->image('m.jpg', 1080, 450)],
            'slide-b' => ['image' => $this->image()],
        ]);

        $section = $this->section();
        $this->assertNotNull($section->getFirstMedia('slide-a-mobile'));
        $this->assertNull($section->getFirstMedia('slide-b-mobile'));

        $this->get(route('site.home'))
            ->assertOk()
            ->assertSee('--banner-ratio: 1232 / 300; --banner-ratio-m: 1080 / 450', false)
            ->assertSee('<source media="(max-width: 639px)" srcset="'.$section->imageUrl('slide-a-mobile').'">', false)
            ->assertSee($section->imageUrl('slide-b'), false);
    }

    public function test_removed_slide_also_loses_its_mobile_image(): void
    {
        $this->save(['visible' => 1], [
            'slide-a' => ['image' => $this->image(), 'mobile' => $this->image()],
            'slide-b' => ['image' => $this->image()],
        ]);
        $this->save(['visible' => 1], ['slide-b' => ['link' => '']]);

        $this->assertNull($this->section()->getFirstMedia('slide-a-mobile'));
        $this->assertNotNull($this->section()->getFirstMedia('slide-b'));
    }

    public function test_slide_with_only_a_mobile_image_is_ignored(): void
    {
        $this->save(['visible' => 1], ['slide-a' => ['mobile' => $this->image()]]);

        $section = $this->section();
        $this->assertSame([], $section->getTranslation('content', 'ar')['slides']);
        $this->assertNull($section->getFirstMedia('slide-a-mobile'));
    }

    public function test_height_and_interval_are_limited(): void
    {
        $this->actingAs($this->editor)
            ->put(route('dashboard.website.homepage'), ['featured' => ['height' => 5000, 'mobile_height' => 50, 'interval' => 1]])
            ->assertSessionHasErrors(['featured.height', 'featured.mobile_height', 'featured.interval']);
    }

    private function save(array $featured, array $slides = []): void
    {
        $this->actingAs($this->editor)->put(route('dashboard.website.homepage'), [
            'featured' => $featured,
            'featured_slides' => $slides,
        ])->assertSessionHasNoErrors();
    }

    private function section(): PageSection
    {
        return PageSection::where('key', 'featured')->firstOrFail();
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('slide.jpg', 1232, 200);
    }
}
