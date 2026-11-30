<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Amenity;
use App\Models\Area;
use App\Models\City;
use App\Models\FieldOwner;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyOwner;
use App\Models\PropertyOwnerContact;
use App\Models\PropertyStatus;
use App\Models\PublishingChannel;
use App\Models\UnitType;
use App\Models\User;
use App\Services\FieldOwnerService;
use App\Services\PropertyService;
use App\Support\PhoneCountries;
use App\Support\Watermark;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PropertyController extends Controller
{
    public function __construct(private PropertyService $properties, private FieldOwnerService $fieldOwners) {}

    public function index(Request $request): View
    {
        $filters = $request->only(PropertyService::FILTER_KEYS);
        // فلتر العمولة لمن يرى نسبة العمولة فقط، وفلتر المالك لمن يرى المالك فقط
        if (! $request->user()->can('properties.view_commission')) {
            unset($filters['commission']);
        }
        $canSeeOwner = Property::ownerVisible();
        if (! $canSeeOwner) {
            unset($filters['owner_id']);
        }

        return view('dashboard.properties.index', [
            'properties' => $this->properties->paginate($filters),
            'statuses' => PropertyStatus::where('is_active', true)->orderBy('sort_order')->get(),
            'cities' => City::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name']),
            'areas' => Area::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'city_id']),
            'categories' => PropertyCategory::where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'key']),
            'unitTypes' => UnitType::where('is_active', true)->orderBy('sort_order')->get(),
            'channels' => $this->channelsByKind(),
            'owners' => $canSeeOwner ? PropertyOwner::orderBy('name')->get(['id', 'name']) : collect(),
            'canSeeOwner' => $canSeeOwner,
            'agents' => User::where('is_agent', true)->orderBy('name')->get(['id', 'name']),
            'commissionOptions' => $this->properties->commissionOptions(),
            'filters' => $filters,
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        abort_unless(auth()->user()->can('properties.create'), 403);

        // «حفظ كعقار» من شاشة ميداني: الفورم يُعبَّأ مسبقًا من بيانات الزيارة (من زياراته فقط بلا «عرض كل الزيارات»)
        $fieldOwner = $request->filled('field_owner') ? FieldOwner::visibleTo($request->user())->findOrFail($request->integer('field_owner')) : null;

        if ($fieldOwner) {
            abort_unless(auth()->user()->can('field_owners.view'), 403);

            if ($fieldOwner->isPropertyConverted()) {
                return redirect()
                    ->route('dashboard.field-owners.show', $fieldOwner)
                    ->with('error', 'هذه الزيارة محوَّلة بالفعل إلى عقار.');
            }
        }

        $property = new Property($fieldOwner ? $this->fieldOwners->propertyPrefill($fieldOwner) : []);

        // أرقام الزيارة الميدانية تُختار مسبقاً من مسؤولي مالكها (إن حُوِّلت لمالك)
        $suggested = $fieldOwner ? $this->fieldOwners->suggestedResponsibles($fieldOwner) : [];

        return view('dashboard.properties.form', $this->formData($property, $suggested) + [
            'nextCode' => $this->generateNextCode(),
            'fieldOwner' => $fieldOwner,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()->can('properties.create'), 403);

        [$data, $responsibles] = $this->validated($request);
        $user = $request->user();
        // بدون «عرض نسبة عمولة المالك» الحقل مخفي في الفورم — لا نلمس القيمة المحفوظة
        if (! $user->can('properties.view_commission')) {
            unset($data['owner_commission_rate']);
        }
        // بدون «تغيير مندوب المبيعات للعقار»: العقار الجديد يُسجَّل باسم من أضافه (إن كان مندوباً)
        if (! $user->can('properties.assign')) {
            $data['agent_id'] = $user->is_agent ? $user->id : null;
        }
        // بدون «تغيير حالة العقار»: العقار الجديد «قيد التدقيق» حتى تراجعه الإدارة
        if (! $user->can('properties.change_status')) {
            $data['status_id'] = PropertyStatus::reviewId()
                ?? PropertyStatus::where('is_active', true)->orderBy('sort_order')->value('id');
        }
        // بدون «عرض مالك العقار» قسم المالك مخفي: لا مالك ولا مسؤولين (الزيارة الميدانية تحدّد مالكها بنفسها)
        if (! Property::ownerVisible()) {
            $data['owner_id'] = null;
            $responsibles = [];
        }

        // عقار قادم من زيارة ميدانية: يُربط بالزيارة وتُنسخ صورها ويُنشأ المالك إن لزم
        $fieldOwner = $request->filled('field_owner_id') ? FieldOwner::visibleTo($user)->findOrFail($request->integer('field_owner_id')) : null;

        $property = $fieldOwner
            ? $this->fieldOwners->createProperty($fieldOwner, $data, $request->input('amenities', []), $responsibles)
            : $this->properties->create($data, $request->input('amenities', []), $responsibles);
        $this->syncImages($request, $property);

        return redirect()
            ->route('dashboard.properties.show', $property)
            ->with('success', 'تم إضافة العقار رقم '.$property->reference_code.($fieldOwner ? ' وربطه بالزيارة الميدانية.' : '.'));
    }

    public function show(Property $property): View
    {
        $property->load(['area', 'city', 'category', 'unitType', 'status', 'owner', 'agent', 'responsibles', 'amenities', 'media', 'reviews.createdBy', 'channels.media']);

        return view('dashboard.properties.show', ['property' => $property]);
    }

    public function edit(Property $property): View
    {
        $this->authorizeManage($property, 'properties.edit');
        $property->load('amenities', 'media', 'responsibles', 'agent', 'status');

        return view('dashboard.properties.form', $this->formData($property));
    }

    public function update(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeManage($property, 'properties.edit');

        [$data, $responsibles] = $this->validated($request);
        $user = $request->user();
        // الحقول المخفية عن المستخدم في الفورم لا تُلمس قيمها المحفوظة: العمولة · المندوب · المالك ومسؤولوه
        if (! $user->can('properties.view_commission')) {
            unset($data['owner_commission_rate']);
        }
        if (! $user->can('properties.assign')) {
            unset($data['agent_id']);
        }
        if (! $user->can('properties.change_status')) {
            unset($data['status_id']);
        }
        if (! Property::ownerVisible()) {
            unset($data['owner_id']);
            $responsibles = $property->responsibles()->pluck('property_owner_contacts.id')->map(fn ($id) => (int) $id)->all();
        }

        // تغيّر «تطبيق العلامة المائية» ⇒ تُعاد صوره الحالية (الجديدة تُرفع بالاختيار الجديد أصلاً)
        $watermarkBefore = (bool) ($property->watermark ?? true);
        $existingImages = $property->media()->whereIn('collection_name', Watermark::COLLECTIONS)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->properties->update($property, $data, $request->input('amenities', []), $responsibles);
        $this->syncImages($request, $property);

        $message = 'تم تحديث العقار.';
        if ($watermarkBefore !== (bool) $property->watermark && Watermark::active()) {
            $failed = $this->properties->refreshWatermark($property, $existingImages);
            $message = ($property->watermark ? 'تم تحديث العقار وإضافة العلامة المائية إلى صوره.' : 'تم تحديث العقار وإزالة العلامة المائية من صوره.')
                .($failed ? ' (تعذّر تحديث '.$failed.' صورة)' : '');
        }

        return redirect()
            ->route('dashboard.properties.show', $property)
            ->with('success', $message);
    }

    public function destroy(Property $property): RedirectResponse
    {
        $this->authorizeManage($property, 'properties.delete');
        $this->properties->delete($property);

        return redirect()->route('dashboard.properties.index')
            ->with('success', 'تمت أرشفة العقار رقم '.$property->reference_code.' — مخفي من الموقع ويمكنك استرجاعه من «الأرشيف».');
    }

    /**
     * «الأرشيف»: العقارات المؤرشفة بحالتها وقت الأرشفة (متاح/مباع...) مع زر استرجاع — لا حذف نهائي.
     * لمن يملك صلاحية الحذف (= الأرشفة) — وبلا «تعديل كل العقارات» عقاراته فقط.
     */
    public function archive(Request $request): View
    {
        abort_unless($request->user()->can('properties.delete'), 403);

        return view('dashboard.properties.archive', [
            'properties' => $this->properties->paginateArchived($request->input('search'), $request->user()),
            'search' => (string) $request->input('search', ''),
        ]);
    }

    public function restore(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeManage($property, 'properties.delete');
        abort_unless($property->trashed(), 404);

        $this->properties->restore($property);

        // يرجع لنفس الشاشة (الأرشيف أو صفحة العقار)
        return back(fallback: route('dashboard.properties.archive'))
            ->with('success', 'تم استرجاع العقار رقم '.$property->reference_code.' من الأرشيف — عاد إلى قائمة العقارات والموقع بحالته.');
    }

    public function addReview(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeManage($property, 'properties.edit');
        $data = $request->validate([
            'reviewer_name' => ['required', 'string', 'max:120'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string'],
        ]);
        $this->properties->addReview($property, $data);

        return back()->with('success', 'تمت إضافة التقييم.');
    }

    /** تغيير حالة العقار من عمود الحالة في الجدول (JSON) */
    public function updateStatus(Request $request, Property $property): JsonResponse
    {
        $this->authorizeManage($property, 'properties.edit');
        abort_unless($request->user()->can('properties.change_status'), 403);

        $data = $request->validate([
            'status_id' => ['required', Rule::exists('property_statuses', 'id')->where('is_active', true)],
        ], [], ['status_id' => 'الحالة']);

        $property = $this->properties->updateStatus($property, (int) $data['status_id']);

        return response()->json([
            'ok' => true,
            'status' => [
                'id' => (int) $property->status->id,
                'key' => $property->status->key,
                'name' => $property->status->name,
                'color' => $property->status->color,
            ],
            'sold_at' => $property->sold_at?->toDateTimeString(),
        ]);
    }

    /** حفظ قنوات النشر (مواقع أو سوشال) التي نُشر عليها العقار مع روابط الإعلانات */
    public function updateChannels(Request $request, Property $property): RedirectResponse
    {
        $this->authorizeManage($property, 'properties.edit');

        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(PublishingChannel::KINDS))],
            'channels' => ['nullable', 'array'],
            'channels.*.on' => ['nullable', 'boolean'],
            'channels.*.url' => ['nullable', 'url', 'max:500'],
        ], [
            'channels.*.url.url' => 'رابط الإعلان غير صالح — يجب أن يبدأ بـ http:// أو https://',
        ]);

        $this->properties->syncChannels($property, $data['kind'], (array) ($data['channels'] ?? []));

        return back()->with('success', 'تم حفظ قنوات النشر للعقار رقم '.$property->reference_code.'.');
    }

    // ===== Helpers =====

    /** صلاحية الفعل (تعديل/أرشفة) + أن يكون العقار باسمه كمندوب ما لم يملك «تعديل كل العقارات» */
    private function authorizeManage(Property $property, string $ability): void
    {
        $user = auth()->user();

        abort_unless($user->can($ability) && $property->managedBy($user), 403);
    }

    /** @return array<string, Collection> */
    private function channelsByKind(): array
    {
        $all = PublishingChannel::query()->active()->with('media')->orderBy('sort_order')->orderBy('id')->get();

        return [
            PublishingChannel::KIND_WEBSITE => $all->where('kind', PublishingChannel::KIND_WEBSITE)->values(),
            PublishingChannel::KIND_SOCIAL => $all->where('kind', PublishingChannel::KIND_SOCIAL)->values(),
        ];
    }

    private function generateNextCode(): string
    {
        return $this->properties->generateReferenceCode();
    }

    /** @param  array<int, int>  $suggested  مسؤولون يُختارون مسبقاً لعقار جديد (من زيارة ميدانية) */
    private function formData(Property $property, array $suggested = []): array
    {
        // بدون «عرض مالك العقار» قسم المالك والمسؤولين لا يُرسم، فلا نرسل أسماء الملاك وأرقامهم للصفحة
        $owners = Property::ownerVisible()
            ? PropertyOwner::with('contacts')->orderBy('name')->get(['id', 'name', 'phone'])
            : collect();

        // بعد فشل التحقق نعيد ما أُرسل (حتى لو أُلغي اختيار الكل)، وإلا المحفوظ أو المقترح
        $picked = session()->hasOldInput()
            ? (array) old('responsibles', [])
            : ($property->exists ? $property->responsibles->pluck('id')->all() : $suggested);

        return [
            'property' => $property,
            'owners' => $owners,
            'peopleState' => [
                'owner' => (string) old('owner_id', $property->owner_id ?? ''),
                'picked' => array_values(array_map('strval', $picked)),
                'owners' => $owners->map(fn (PropertyOwner $owner) => [
                    'id' => (string) $owner->id,
                    'contacts' => $owner->contacts->map(fn (PropertyOwnerContact $c) => [
                        'id' => (string) $c->id,
                        'name' => $c->isOwnerSelf($owner) ? (string) $owner->name : (string) ($c->name ?? ''),
                        'role' => $c->isOwnerSelf($owner) ? 'المالك' : (string) ($c->role ?? ''),
                        'phone' => $c->full_phone,
                    ])->values()->all(),
                ])->values()->all(),
                'ownerUrl' => auth()->user()->can('property_owners.edit') ? url('dashboard/owners') : null,
            ],
            'countries' => PhoneCountries::all(),
            'cities' => City::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name']),
            'areas' => Area::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'city_id']),
            'categories' => PropertyCategory::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'unitTypes' => UnitType::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'statuses' => PropertyStatus::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'agents' => User::where('is_agent', true)->orderBy('name')->get(['id', 'name']),
            'amenities' => Amenity::where('is_active', true)->orderBy('sort_order')->get(),
        ];
    }

    /** رقم الحارس قبل التحقق: أرقام فقط وبلا صفر بادئ */
    private function normalizeGuard(Request $request): void
    {
        $phone = ltrim(preg_replace('/\D+/', '', (string) $request->input('guard_phone', '')) ?? '', '0');

        $request->merge([
            'guard_phone' => $phone !== '' ? $phone : null,
            'guard_phone_code' => $request->input('guard_phone_code') ?: PhoneCountries::DEFAULT,
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: array<int, int>} بيانات العقار + معرّفات المسؤولين المختارين */
    private function validated(Request $request): array
    {
        $this->normalizeGuard($request);

        $v = $request->validate([
            'title.ar' => ['required', 'string', 'max:255'],
            'title.en' => ['nullable', 'string', 'max:255'],
            'short_description.ar' => ['nullable', 'string', 'max:500'],
            'short_description.en' => ['nullable', 'string', 'max:500'],
            'description.ar' => ['nullable', 'string'],
            'description.en' => ['nullable', 'string'],
            'specifications.ar' => ['nullable', 'string'],
            'specifications.en' => ['nullable', 'string'],
            'city_id' => ['nullable', 'exists:cities,id'],
            'area_id' => ['required', 'exists:areas,id'],
            'category_id' => ['required', 'exists:property_categories,id'],
            'unit_type_id' => ['required', 'exists:unit_types,id'],
            'purpose' => ['required', 'in:sale,rent'],
            'price' => ['required', 'numeric', 'min:0'],
            'price_period' => ['nullable', 'in:monthly,yearly'],
            // بلا «تغيير حالة العقار» الخانة مخفية والحالة تُفرض (قيد التدقيق) أو تبقى كما هي
            'status_id' => [$request->user()->can('properties.change_status') ? 'required' : 'nullable', 'exists:property_statuses,id'],
            'owner_id' => ['nullable', 'exists:property_owners,id'],
            'owner_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:999.99'], // قد تتجاوز 100% (مثل شهر ونصف إيجار) — حدّها سعة العمود decimal(5,2)
            'agent_id' => ['nullable', 'exists:users,id'],
            'bedrooms' => ['nullable', 'integer', 'min:0'],
            'bathrooms' => ['nullable', 'integer', 'min:0'],
            'area_size' => ['nullable', 'numeric', 'min:0'],
            'is_furnished' => ['nullable', 'boolean'],
            'building_name' => ['nullable', 'string', 'max:150'],
            'block' => ['nullable', 'string', 'max:60'],
            'street' => ['nullable', 'string', 'max:120'],
            'building' => ['nullable', 'string', 'max:120'],
            'map_url' => ['nullable', 'url', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'video_url' => ['nullable', 'url', 'max:255'],
            'is_featured' => ['nullable', 'boolean'],
            'watermark' => ['nullable', 'boolean'],
            'cover' => Property::imageRules(),
            'gallery.*' => Property::imageRules(),
            'amenities' => ['array'],
            'amenities.*' => ['exists:amenities,id'],
            'field_owner_id' => ['nullable', 'integer', 'exists:field_owners,id'],
            // المسؤولون يُختارون من مسؤولي المالك المختار فقط
            'responsibles' => ['nullable', 'array', 'max:20'],
            'responsibles.*' => ['integer', 'distinct', Rule::exists('property_owner_contacts', 'id')->where('owner_id', $request->integer('owner_id'))],
            'guard_name' => ['nullable', 'string', 'max:150'],
            'guard_phone_code' => ['required', 'string', Rule::in(PhoneCountries::codes())],
            'guard_phone' => ['nullable', 'string', 'regex:/^[0-9]{4,15}$/'],
        ], [
            'map_url.url' => 'رابط الموقع يجب أن يكون رابط خرائط جوجل صالحًا (يبدأ بـ https://).',
            'responsibles.*.exists' => 'المسؤول المختار ليس من مسؤولي المالك المختار.',
            'guard_phone.regex' => 'رقم الحارس يجب أن يكون أرقاماً فقط (من 4 إلى 15 رقماً).',
        ], [
            'title.ar' => 'العنوان (عربي)', 'city_id' => 'المحافظة', 'area_id' => 'المنطقة', 'category_id' => 'التصنيف',
            'unit_type_id' => 'نوع الوحدة', 'purpose' => 'الغرض', 'price' => 'السعر', 'status_id' => 'الحالة',
            'owner_commission_rate' => 'نسبة العمولة من المالك', 'building_name' => 'إسم المبنى',
            'map_url' => 'رابط موقع العقار', 'responsibles' => 'المسؤولون عن العقار',
            'guard_name' => 'اسم الحارس', 'guard_phone' => 'رقم الحارس', 'guard_phone_code' => 'مفتاح دولة الحارس',
        ]);

        // المنطقة تتبع المحافظة، ونوع الوحدة يتبع التصنيف، والمالك الذي له مسؤولون يُختار منهم واحد على الأقل
        $area = Area::find($v['area_id']);
        $category = PropertyCategory::find($v['category_id']);
        $unitType = UnitType::find($v['unit_type_id']);
        $this->crossChecks($v, $area, $category, $unitType);

        $cityId = ($v['city_id'] ?? null) ?: $area?->city_id;
        $isResidential = $category?->key !== PropertyCategory::COMMERCIAL;
        $hasGuardPhone = filled($v['guard_phone'] ?? null);

        return [[
            'title' => array_filter($request->input('title', []), fn ($x) => $x !== null),
            'short_description' => array_filter($request->input('short_description', []), fn ($x) => $x !== null),
            'description' => array_filter($request->input('description', []), fn ($x) => $x !== null),
            'specifications' => array_filter($request->input('specifications', []), fn ($x) => $x !== null),
            'city_id' => $cityId,
            'area_id' => $v['area_id'],
            'category_id' => $v['category_id'],
            'unit_type_id' => $v['unit_type_id'],
            'purpose' => $v['purpose'],
            'price' => $v['price'],
            'price_period' => $v['purpose'] === 'rent' ? ($v['price_period'] ?? 'monthly') : null,
            'status_id' => $v['status_id'] ?? null,
            'owner_id' => $v['owner_id'] ?? null,
            'owner_commission_rate' => $v['owner_commission_rate'] ?? null,
            'agent_id' => $v['agent_id'] ?? null,
            'bedrooms' => $isResidential ? ($v['bedrooms'] ?? null) : null,
            'bathrooms' => $v['bathrooms'] ?? null,
            'area_size' => $v['area_size'] ?? null,
            'is_furnished' => $request->boolean('is_furnished'),
            'building_name' => $v['building_name'] ?? null,
            'block' => $v['block'] ?? null,
            'street' => $v['street'] ?? null,
            'building' => $v['building'] ?? null,
            'map_url' => $v['map_url'] ?? null,
            'latitude' => $v['latitude'] ?? null,
            'longitude' => $v['longitude'] ?? null,
            'video_url' => $v['video_url'] ?? null,
            'is_featured' => $request->boolean('is_featured'),
            'guard_name' => $v['guard_name'] ?? null,
            'guard_phone_code' => $hasGuardPhone ? $v['guard_phone_code'] : null,
            'guard_phone' => $hasGuardPhone ? $v['guard_phone'] : null,
            // الخانة تظهر فقط والعلامة مفعّلة عموماً — بغيابها لا نلمس القيمة المحفوظة
            ...($request->has('watermark') ? ['watermark' => $request->boolean('watermark')] : []),
        ], array_map('intval', $v['responsibles'] ?? [])];
    }

    /** تحقق مترابط: المنطقة داخل المحافظة المختارة، نوع الوحدة من تصنيف العقار، ومسؤول واحد على الأقل */
    private function crossChecks(array $v, ?Area $area, ?PropertyCategory $category, ?UnitType $unitType): void
    {
        $errors = [];

        if ($area && ! empty($v['city_id']) && $area->city_id && (int) $area->city_id !== (int) $v['city_id']) {
            $errors['area_id'] = 'المنطقة المختارة لا تتبع المحافظة المختارة.';
        }

        if ($category && $unitType && $category->key && $unitType->category && $unitType->category !== $category->key) {
            $errors['unit_type_id'] = 'نوع الوحدة لا يتبع التصنيف المختار.';
        }

        $ownerId = (int) ($v['owner_id'] ?? 0);

        if ($ownerId && empty($v['responsibles']) && PropertyOwnerContact::where('owner_id', $ownerId)->exists()) {
            $errors['responsibles'] = 'اختر مسؤولاً واحداً على الأقل من مسؤولي المالك.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** الغلاف والمعرض عبر media library (٦ ميجا · ارتفاع ١٠٨٠) */
    private function syncImages(Request $request, Property $property): void
    {
        foreach ((array) $request->input('cover_removed', []) as $id) {
            $property->media()->where('id', $id)->first()?->delete();
        }
        foreach ((array) $request->input('gallery_removed', []) as $id) {
            $property->media()->where('id', $id)->first()?->delete();
        }

        if ($request->hasFile('cover')) {
            $property->clearMediaCollection('cover');
            $property->addMedia($request->file('cover'))->toMediaCollection('cover');
        }

        foreach ((array) $request->file('gallery', []) as $file) {
            $property->addMedia($file)->toMediaCollection('gallery');
        }
    }
}
