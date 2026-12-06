<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\City;
use App\Models\ContactRequest;
use App\Models\Faq;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\RequestType;
use App\Models\Testimonial;
use App\Models\UnitType;
use App\Models\User;
use App\Support\Honeypot;
use App\Support\PropertyViews;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SiteController extends Controller
{
    private const PHONE_COUNTRIES = [
        ['code' => '+965', 'ar' => 'الكويت', 'en' => 'Kuwait'],
        ['code' => '+966', 'ar' => 'السعودية', 'en' => 'Saudi Arabia'],
        ['code' => '+971', 'ar' => 'الإمارات', 'en' => 'UAE'],
        ['code' => '+974', 'ar' => 'قطر', 'en' => 'Qatar'],
        ['code' => '+973', 'ar' => 'البحرين', 'en' => 'Bahrain'],
        ['code' => '+968', 'ar' => 'عُمان', 'en' => 'Oman'],
        ['code' => '+20', 'ar' => 'مصر', 'en' => 'Egypt'],
        ['code' => '+962', 'ar' => 'الأردن', 'en' => 'Jordan'],
        ['code' => '+964', 'ar' => 'العراق', 'en' => 'Iraq'],
        ['code' => '+961', 'ar' => 'لبنان', 'en' => 'Lebanon'],
    ];

    public function home(): View
    {
        $c = $this->pageSections('home');
        $hidden = PageSection::hiddenKeys('home');

        return view('site.home', [
            'c' => $c,
            // بانر «عروض مميزة» يُخفيه المدير من «إدارة الموقع»
            'offersBannerVisible' => ! in_array('featured', $hidden, true),
            // القسمان يُخفيهما المدير من «إدارة الموقع» (قسم areas = المحافظات)
            'featuredProperties' => in_array('featured_properties', $hidden, true) ? collect() : $this->homeFeatured(),
            'governorates' => in_array('areas', $hidden, true) ? collect() : $this->homeGovernorates($c['areas'] ?? []),
            'testimonials' => Testimonial::where('is_active', true)->orderBy('sort_order')->get(),
            // المنطقة تتبع المحافظة، ونوع الوحدة يتبع التصنيف (سكني/تجاري) داخل صندوق البحث
            'searchCities' => City::where('is_active', true)->orderBy('sort_order')->get(),
            'searchAreas' => Area::where('is_active', true)->orderBy('sort_order')->get(),
            'searchUnitTypes' => UnitType::where('is_active', true)->orderBy('sort_order')->get(),
            'searchCategories' => PropertyCategory::where('is_active', true)->orderBy('sort_order')->get(),
            'videoProperties' => $this->homeVideos($c['videos'] ?? []),
            // خيار «للبيع» في البحث لا يظهر إلا عند وجود عقار للبيع
            'hasSale' => Property::onSite()->where('purpose', 'sale')->exists(),
        ]);
    }

    /**
     * فيديوهات الصفحة الرئيسية: ما اختاره المحرّر بترتيبه، وإن لم يختر شيئاً
     * (أو فقدت كل اختياراته فيديوهاتها) نعرض أحدث ٨ عقارات لها فيديو.
     */
    private function homeVideos(array $section)
    {
        $ids = collect($section['items'] ?? [])->map(fn ($v) => (int) $v)->filter();

        if ($ids->isNotEmpty()) {
            $picked = Property::onSite()->withVideo()->whereIn('id', $ids)->get();

            // نحافظ على ترتيب المحرّر ونتخطّى ما لم يعد صالحاً
            $ordered = $ids->map(fn ($id) => $picked->firstWhere('id', $id))->filter()->values();

            if ($ordered->isNotEmpty()) {
                return $ordered;
            }
        }

        return Property::onSite()->withVideo()->latest()->take(8)->get();
    }

    /** العقارات المعلَّم عليها «عقار مميّز» من لوحة التحكم — الأحدث أولاً */
    private function homeFeatured(): Collection
    {
        return Property::onSite()->featured()
            ->with(['area', 'agent', 'status', 'media'])
            ->latest()->take(12)->get();
    }

    /**
     * بطاقات المحافظات: ما اختاره المحرّر بترتيبه مع صورة كل بطاقة،
     * وعدد عقارات المحافظة يُحسب الآن لا من رقم مخزَّن في المحتوى.
     *
     * @return Collection<int, array{city: City, image: ?string}>
     */
    private function homeGovernorates(array $section): Collection
    {
        $items = collect($section['items'] ?? [])->filter(fn ($it) => ! empty($it['city_id']));

        $cities = City::where('is_active', true)
            ->whereIn('id', $items->map(fn ($it) => (int) $it['city_id']))
            ->withCount(['properties' => fn ($q) => $q->onSite()])
            ->get()
            ->keyBy('id');

        return $items
            ->map(fn ($it) => ($city = $cities->get((int) $it['city_id'])) ? ['city' => $city, 'image' => $it['image'] ?? null] : null)
            ->filter()
            ->values();
    }

    /** قائمة العقارات مع الفلاتر */
    public function properties(Request $request): View
    {
        $search = trim((string) $request->q);
        $exactRef = $this->exactReference($search);
        // أرقام فقط = رقم مرجعي ⇒ العقار المطابق تماماً وحده، ولا نتائج إن لم يوجد (بلا 113/130 لمن يكتب 13)
        $refSearch = $exactRef ?? (ctype_digit($search) ? $search : null);
        // من بحث الرئيسية: الرقم يحدّد عقاراً واحداً ولو خالف تبويباته وقوائمه فتُسقَط.
        // أما فلاتر صفحة العقارات فيختارها الزائر بنفسه، فتبقى وتُطبَّق مع الرقم
        if ($exactRef !== null && $request->boolean('home')) {
            foreach (['category', 'unit_type', 'city', 'area', 'bedrooms', 'purpose', 'reference', 'price', 'size'] as $key) {
                $request->query->remove($key);
            }
        }

        $properties = Property::onSite()
            ->with(['area', 'agent', 'status', 'unitType', 'media'])
            ->when($refSearch !== null, fn ($q) => $q->where('reference_code', $refSearch))
            ->when($request->category, fn ($q, $v) => $q->where('category_id', $v))
            ->when($request->unit_type, fn ($q, $v) => $q->where('unit_type_id', $v))
            ->when($request->city, fn ($q, $v) => $q->where('city_id', (int) $v))
            ->when($request->area, fn ($q, $v) => $q->where('area_id', $v))
            ->when($request->bedrooms, fn ($q, $v) => $q->where('bedrooms', '>=', (int) $v))
            ->when($request->purpose, fn ($q, $v) => $q->where('purpose', $v))
            // روابط قديمة بالرقم المرجعي بالضبط
            ->when($request->reference, fn ($q, $v) => $q->where('reference_code', $v))
            // البحث الحر (نص): جزء من اسم العقار أو اسم المبنى
            ->when($refSearch === null && $search !== '' ? $search : null, function ($q, $v) {
                $term = '%'.mb_strtolower($v).'%';

                $q->where(fn ($w) => $w->whereRaw('LOWER(reference_code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(building_name) LIKE ?', [$term]));
            })
            ->when($request->price, fn ($q, $v) => $this->applyRange($q, 'price', (string) $v))
            ->when($request->size, fn ($q, $v) => $this->applyRange($q, 'area_size', (string) $v))
            ->when($request->sort === 'price_asc', fn ($q) => $q->orderBy('price'))
            ->when($request->sort === 'price_desc', fn ($q) => $q->orderByDesc('price'))
            ->when(! in_array($request->sort, ['price_asc', 'price_desc']), fn ($q) => $q->latest())
            ->paginate(9)
            ->withQueryString();

        // البحث برقم عقار بلا اختيار تصنيف/نوع ⇒ نعلّم تصنيف هذا العقار ونوعه في الفلتر
        $filters = $request->only('q', 'category', 'unit_type', 'city', 'area', 'bedrooms', 'purpose', 'reference', 'price', 'size');
        $autoSelected = false;
        if ($exactRef !== null && ! $request->filled('category') && ! $request->filled('unit_type')
            && $match = Property::onSite()->where('reference_code', $exactRef)->first()) {
            $filters['category'] = $match->category_id;
            $filters['unit_type'] = $match->unit_type_id;
            $autoSelected = true;
        }

        $categories = PropertyCategory::where('is_active', true)->get();
        // اختيار سكني/تجاري يقصر قائمة أنواع الوحدات على أنواعه
        $categoryKey = ! empty($filters['category']) ? $categories->firstWhere('id', (int) $filters['category'])?->key : null;

        return view('site.properties', [
            'properties' => $properties,
            'header' => $this->pageHeader('properties'),
            'categories' => $categories,
            'unitTypes' => UnitType::where('is_active', true)->category($categoryKey)->orderBy('sort_order')->get(),
            'cities' => City::where('is_active', true)->orderBy('sort_order')->get(),
            // اختيار محافظة يقصر قائمة المناطق على مناطقها
            'areas' => Area::where('is_active', true)
                ->when($request->city, fn ($q, $v) => $q->where('city_id', (int) $v))
                ->orderBy('sort_order')->get(),
            'filters' => $filters,
            'autoSelected' => $autoSelected,
        ]);
    }

    /** نص البحث هو رقم مرجعي لعقار موجود بالضبط؟ — يرجع الرقم أو null */
    private function exactReference(string $q): ?string
    {
        $q = trim($q);

        return $q !== '' && Property::onSite()->where('reference_code', $q)->exists() ? $q : null;
    }

    /** نطاق بصيغة «من-إلى» أو «من+» (السعر، المساحة) */
    private function applyRange($query, string $column, string $value)
    {
        if (str_ends_with($value, '+')) {
            return $query->where($column, '>=', (float) rtrim($value, '+'));
        }
        [$min, $max] = array_pad(explode('-', $value), 2, null);

        return $query->where($column, '>=', (float) $min)->when($max !== null, fn ($q) => $q->where($column, '<=', (float) $max));
    }

    /** تفاصيل عقار */
    public function property(Request $request, Property $property): View
    {
        // «قيد التدقيق» و«قيد الإنتظار» غير منشورين ⇒ غير موجودين للزوّار ولو عرفوا الرابط
        abort_unless($property->isOnSite(), 404);

        PropertyViews::record($request, $property);

        $property->load(['area', 'agent', 'owner', 'status', 'unitType', 'category', 'amenities', 'media', 'reviews.createdBy']);

        $similar = Property::onSite()->with(['area', 'agent', 'status', 'media'])
            ->where('id', '!=', $property->id)
            ->where(fn ($q) => $q->where('area_id', $property->area_id)->orWhere('unit_type_id', $property->unit_type_id))
            ->latest()->take(8)->get();

        // لا يوجد شبيه بنفس المنطقة/النوع ⇒ اعرض أحدث العقارات الأخرى بدل قسم فارغ
        if ($similar->isEmpty()) {
            $similar = Property::onSite()->with(['area', 'agent', 'status', 'media'])
                ->where('id', '!=', $property->id)
                ->latest()->take(8)->get();
        }

        return view('site.property', compact('property', 'similar'));
    }

    /** ملف الوكيل + عقاراته + تقييماته */
    public function agent(User $agent): View
    {
        abort_unless($agent->is_agent && $agent->status === 'active', 404);

        $properties = $agent->properties()->onSite()
            ->with(['area', 'agent', 'status', 'media'])
            ->latest()->paginate(6);

        $reviews = $agent->reviews()->where('is_published', true)->latest()->get();

        return view('site.agent', [
            'agent' => $agent,
            'properties' => $properties,
            'reviews' => $reviews,
            'listingsCount' => $agent->properties()->onSite()->count(),
        ]);
    }

    /** من نحن */
    public function about(): View
    {
        return view('site.about', [
            'c' => $this->pageSections('about'),
            'agents' => User::where('is_agent', true)->where('status', 'active')
                ->withCount(['properties' => fn ($q) => $q->onSite(), 'clients'])
                ->orderBy('name')->get(),
            'testimonials' => Testimonial::where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }

    /** تواصل معنا (عرض النموذج) */
    public function contact(): View
    {
        return view('site.contact', [
            'types' => RequestType::whereIn('key', ['general', 'property_inquiry'])->get(),
            'phoneCountries' => self::PHONE_COUNTRIES,
        ]);
    }

    /** حفظ رسالة تواصل */
    public function storeContact(Request $request): RedirectResponse
    {
        Honeypot::assertHuman($request, 'contact');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone_country_code' => ['required', Rule::in(array_column(self::PHONE_COUNTRIES, 'code'))],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){6,15}\\D*$)[0-9+()\\s.\\-]+$/'],
            'email' => ['nullable', 'email', 'max:120'],
            'request_type_id' => ['nullable', 'exists:request_types,id'],
            'subject' => ['nullable', 'string', 'max:160'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $data['phone'] = $this->fullPhone($data['phone_country_code'], $data['phone'] ?? null);
        unset($data['phone_country_code']);

        ContactRequest::create($data);

        return back()->with('sent', true);
    }

    /** أعرض عقارك (عرض النموذج) */
    public function listProperty(): View
    {
        return view('site.list-property', [
            'unitTypes' => UnitType::where('is_active', true)->orderBy('sort_order')->get(),
            'areas' => Area::where('is_active', true)->orderBy('sort_order')->get(),
            'phoneCountries' => self::PHONE_COUNTRIES,
        ]);
    }

    /** حفظ طلب عرض عقار (ضمن contact_requests بنوع list_property) */
    public function storeListProperty(Request $request): RedirectResponse
    {
        Honeypot::assertHuman($request, 'list-property');

        $v = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone_country_code' => ['required', Rule::in(array_column(self::PHONE_COUNTRIES, 'code'))],
            'phone' => ['required', 'string', 'max:30', 'regex:/^(?=(?:\\D*\\d){6,15}\\D*$)[0-9+()\\s.\\-]+$/'],
            'email' => ['nullable', 'email', 'max:120'],
            'unit_type_id' => ['nullable', 'exists:unit_types,id'],
            'area_id' => ['nullable', 'exists:areas,id'],
            'price' => ['nullable', 'string', 'max:60'],
            'details' => ['required', 'string', 'max:2000'],
        ]);

        $unit = ! empty($v['unit_type_id']) ? UnitType::find($v['unit_type_id']) : null;
        $area = ! empty($v['area_id']) ? Area::find($v['area_id']) : null;
        $type = RequestType::where('key', 'list_property')->first();
        $phone = $this->fullPhone($v['phone_country_code'], $v['phone']);

        $summary = collect([
            $unit?->name ? 'النوع: '.$unit->name : null,
            $area?->name ? 'المنطقة: '.$area->name : null,
            ! empty($v['price']) ? 'السعر المطلوب: '.$v['price'] : null,
        ])->filter()->implode(' — ');

        ContactRequest::create([
            'name' => $v['name'],
            'phone' => $phone,
            'email' => $v['email'] ?? null,
            'request_type_id' => $type?->id,
            'subject' => trim('طلب عرض عقار'.($summary ? ' — '.$summary : '')),
            'message' => $v['details'],
        ]);

        return back()->with('sent', true);
    }

    private function fullPhone(string $countryCode, ?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if ($digits === '') {
            return null;
        }

        $countryDigits = ltrim($countryCode, '+');
        if (str_starts_with($digits, $countryDigits)) {
            $digits = substr($digits, strlen($countryDigits));
        }

        return $countryCode.' '.ltrim($digits, '0');
    }

    /** الأسئلة الشائعة */
    public function faq(): View
    {
        return view('site.faq', [
            'faqs' => Faq::where('is_active', true)->orderBy('sort_order')->get(),
        ]);
    }

    /** الشروط والأحكام */
    public function terms(): View
    {
        return $this->legal('terms');
    }

    /** سياسة الخصوصية */
    public function privacy(): View
    {
        return $this->legal('privacy');
    }

    /** عرض صفحة قانونية (نص واحد من الـ CMS) */
    private function legal(string $slug): View
    {
        $page = Page::where('slug', $slug)->with('sections')->first();
        $sec = $page?->sections->firstWhere('key', 'body');

        return view('site.legal', [
            'slug' => $slug,
            'body' => $sec ? (string) data_get($sec->content, 'body', '') : '',
            'updatedAt' => $sec?->updated_at ?? $page?->updated_at,
        ]);
    }

    /** تبديل لغة الزائر */
    public function switchLocale(string $locale): RedirectResponse
    {
        if (in_array($locale, ['ar', 'en'])) {
            session(['locale' => $locale]);
        }

        return back();
    }

    /** أقسام صفحة كـ [key => content(باللغة الحالية)] */
    private function pageSections(string $slug): array
    {
        $page = Page::where('slug', $slug)->with('sections')->first();

        if (! $page) {
            return [];
        }

        // صور الأقسام مخزَّنة في media library — نحقن روابطها الجاهزة في المحتوى
        return $page->sections->mapWithKeys(function ($s) {
            $content = $s->content ?? [];

            $gallery = $s->getMedia('images')
                ->map(fn ($m) => $m->hasGeneratedConversion('web') ? $m->getUrl('web') : $m->getUrl())
                ->all();

            if ($gallery) {
                $content['images'] = $gallery;
            }

            if ($single = $s->imageUrl('image')) {
                $content['image'] = $single;
            }

            // كل بند له مجموعة صور مستقلة (المناطق · صور بانر العروض)
            foreach (['items', 'slides'] as $list) {
                if (! empty($content[$list]) && is_array($content[$list])) {
                    $content[$list] = array_map(function ($item) use ($s, $list) {
                        if (! empty($item['collection'])) {
                            $item['image'] = $s->imageUrl($item['collection']);

                            // صورة البانر للموبايل (اختيارية)
                            if ($list === 'slides') {
                                $item['mobile'] = $s->imageUrl($item['collection'].'-mobile');
                            }
                        }

                        return $item;
                    }, $content[$list]);
                }
            }

            return [$s->key => $content];
        })->all();
    }

    /** رأس صفحة قائمة (title/description باللغة الحالية) */
    private function pageHeader(string $slug): array
    {
        $page = Page::where('slug', $slug)->first();
        $sec = $page?->sections()->where('key', 'header')->first();

        return $sec ? ($sec->content ?? []) : [];
    }
}
