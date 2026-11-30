<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PublishingChannel;
use App\Models\User;
use App\Support\PropertyFields;
use App\Support\Watermark;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * منطق العقارات المشترك (API-first) — يخدم الداشبورد والـ API.
 */
class PropertyService
{
    /** مفاتيح فلاتر القائمة */
    public const FILTER_KEYS = [
        'search', 'status_id', 'city_id', 'area_id', 'unit_type_id', 'purpose', 'website_id', 'social_id', 'from', 'to',
        'owner_id', 'agent_id', 'commission', 'price_from', 'price_to', 'category_id',
    ];

    /** قيمة فلتر النسبة للعقارات التي لم تُحدَّد لها عمولة */
    public const NO_COMMISSION = 'none';

    public function paginate(array $filters = [], int $perPage = 12): LengthAwarePaginator
    {
        return Property::query()
            ->with(['area', 'city', 'category', 'unitType', 'status', 'agent', 'owner', 'channels'])
            ->when($filters['search'] ?? null, function ($query, $search) {
                // رقم مرجعي مطابق تماماً ⇒ هذا العقار وحده (بلا 112/212 لمن يكتب 12)
                if (Property::where('reference_code', trim($search))->exists()) {
                    $query->where('reference_code', trim($search));

                    return;
                }

                $term = '%'.mb_strtolower(trim($search)).'%';

                $query->where(function ($query) use ($term) {
                    $query->whereRaw('LOWER(reference_code) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(title) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(building_name) LIKE ?', [$term]);
                });
            })
            // نطاق السعر (الإيجار غالباً) — «0» قيمة صالحة فلا نعتمد على truthiness
            ->when(is_numeric($filters['price_from'] ?? null), fn ($q) => $q->where('price', '>=', (float) $filters['price_from']))
            ->when(is_numeric($filters['price_to'] ?? null), fn ($q) => $q->where('price', '<=', (float) $filters['price_to']))
            ->when($filters['status_id'] ?? null, fn ($q, $v) => $q->where('status_id', $v))
            ->when($filters['category_id'] ?? null, fn ($q, $v) => $q->where('category_id', $v))
            ->when($filters['city_id'] ?? null, fn ($q, $v) => $q->where('city_id', $v))
            ->when($filters['area_id'] ?? null, fn ($q, $v) => $q->where('area_id', $v))
            ->when($filters['unit_type_id'] ?? null, fn ($q, $v) => $q->where('unit_type_id', $v))
            ->when($filters['purpose'] ?? null, fn ($q, $v) => $q->where('purpose', $v))
            ->when($filters['website_id'] ?? null, fn ($q, $v) => $q->whereHas('channels', fn ($c) => $c->where('publishing_channels.id', $v)))
            ->when($filters['social_id'] ?? null, fn ($q, $v) => $q->whereHas('channels', fn ($c) => $c->where('publishing_channels.id', $v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($filters['owner_id'] ?? null, fn ($q, $v) => $q->where('owner_id', $v))
            ->when($filters['agent_id'] ?? null, fn ($q, $v) => $q->where('agent_id', $v))
            ->when($filters['commission'] ?? null, fn ($q, $v) => $v === self::NO_COMMISSION
                ? $q->whereNull('owner_commission_rate')
                : $q->where('owner_commission_rate', PropertyFields::rateKey($v)))
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * خيارات فلتر نسبة العمولة: النسب المستخدمة فعلاً (مرتبة) + «بدون نسبة».
     *
     * @return array<string, string>
     */
    public function commissionOptions(): array
    {
        $rates = Property::query()
            ->whereNotNull('owner_commission_rate')
            ->distinct()
            ->orderBy('owner_commission_rate')
            ->pluck('owner_commission_rate')
            ->mapWithKeys(fn ($rate) => [PropertyFields::rateKey($rate) => PropertyFields::percent($rate)])
            ->all();

        return $rates + [self::NO_COMMISSION => 'بدون نسبة'];
    }

    /** @param  array<int, int>  $responsibleIds  مسؤولو المالك المختارون للعقار */
    public function create(array $data, array $amenityIds = [], array $responsibleIds = []): Property
    {
        return DB::transaction(function () use ($data, $amenityIds, $responsibleIds) {
            $data['reference_code'] = $this->generateReferenceCode();
            $property = Property::create($data);
            $property->amenities()->sync($amenityIds);
            $property->responsibles()->sync($responsibleIds);

            return $property;
        });
    }

    /** @param  array<int, int>  $responsibleIds  مسؤولو المالك المختارون للعقار */
    public function update(Property $property, array $data, array $amenityIds = [], array $responsibleIds = []): Property
    {
        return DB::transaction(function () use ($property, $data, $amenityIds, $responsibleIds) {
            $property->update($data);
            $property->amenities()->sync($amenityIds);
            $property->responsibles()->sync($responsibleIds);
            $property->unsetRelation('responsibles');

            return $property;
        });
    }

    /**
     * «أرشفة» = soft delete مع تسجيل من أرشفه — يختفي من الموقع والقوائم ونتائج البحث.
     * مستقلة عن الحالة: status_id لا يُلمس، فيبقى العقار بحالته وقت الأرشفة.
     */
    public function delete(Property $property): void
    {
        $property->forceFill(['deleted_by' => auth()->id()])->saveQuietly();
        $property->delete();
    }

    /**
     * بعد تغيير «تطبيق العلامة المائية» لعقار: تُعاد نسخة العرض (web) لصوره من الأصل
     * (الأصل بلا علامة دائماً) — فتُضاف العلامة أو تُزال. بلا علامة مفعّلة عموماً لا شيء يتغيّر.
     *
     * @param  array<int, int>|null  $mediaIds  صور بعينها (الموجودة قبل الحفظ) — null = كل صوره
     * @return int عدد الصور التي تعذّر تحديثها
     */
    public function refreshWatermark(Property $property, ?array $mediaIds = null): int
    {
        if (! Watermark::active()) {
            return 0;
        }

        @set_time_limit(120);
        $failed = 0;

        $property->media()
            ->whereIn('collection_name', Watermark::COLLECTIONS)
            ->when($mediaIds !== null, fn ($q) => $q->whereIn('id', $mediaIds))
            ->get()
            ->each(function (Media $media) use (&$failed) {
                try {
                    app(FileManipulator::class)->createDerivedFiles($media, [Property::WEB_CONVERSION]);
                } catch (Throwable $e) {
                    // أصل مفقود أو تالف — نكمل الباقي ولا نُفشل الحفظ
                    $failed++;
                    Log::warning('Property watermark refresh failed', ['media_id' => $media->id, 'error' => $e->getMessage()]);
                }
            });

        return $failed;
    }

    /** استرجاع عقار من الأرشيف — يعود كما كان بصوره وروابطه */
    public function restore(Property $property): void
    {
        $property->deleted_by = null;
        $property->restore();
    }

    /**
     * شاشة الأرشيف: الأحدث أرشفةً أولاً، مع بحث بالرقم المرجعي أو الاسم أو المبنى.
     * مع تمرير المستخدم: ما يحق له استرجاعه فقط (عقاراته بلا «تعديل كل العقارات»).
     */
    public function paginateArchived(?string $search = null, ?User $user = null, int $perPage = 20): LengthAwarePaginator
    {
        return Property::onlyTrashed()
            ->when($user, fn ($q) => $q->manageableBy($user))
            ->with(['area', 'unitType', 'owner', 'status', 'deletedBy:id,name', 'media'])
            ->when(trim((string) $search), function ($query, $search) {
                $term = '%'.mb_strtolower($search).'%';

                $query->where(fn ($q) => $q->whereRaw('LOWER(reference_code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(building_name) LIKE ?', [$term]));
            })
            ->latest('deleted_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /** تغيير الحالة من الجدول — PropertyObserver يضبط/يمسح sold_at */
    public function updateStatus(Property $property, int $statusId): Property
    {
        $property->update(['status_id' => $statusId]);

        return $property->load('status');
    }

    /** توليد رقم مرجعي فريد — أرقام فقط، يكمل من آخر رقم مستخدم */
    public function generateReferenceCode(): string
    {
        // المؤرشفة تحتفظ بأرقامها (قد تُسترجع) — فلا يُعاد استخدامها
        $maxCode = Property::withTrashed()->pluck('reference_code')
            ->filter(fn ($code) => is_string($code) && ctype_digit($code))
            ->map(fn ($code) => (int) $code)
            ->max() ?? 0;

        $next = max((int) $maxCode, (int) (Property::withTrashed()->max('id') ?? 0));

        do {
            $next++;
        } while (Property::withTrashed()->where('reference_code', (string) $next)->exists());

        return (string) $next;
    }

    /**
     * ربط العقار بقنوات النشر من نوع معيّن (موقع/سوشال) مع رابط الإعلان.
     * القنوات من النوع الآخر لا تُمسّ.
     *
     * @param  array<int|string, array{on?: mixed, url?: string|null}>  $rows  مفهرسة بمعرّف القناة
     */
    public function syncChannels(Property $property, string $kind, array $rows): void
    {
        $channelIds = PublishingChannel::query()->kind($kind)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $sync = [];
        foreach ($channelIds as $id) {
            $row = $rows[$id] ?? null;
            if ($row && ! empty($row['on'])) {
                $url = trim((string) ($row['url'] ?? ''));
                $sync[$id] = ['url' => $url !== '' ? $url : null];
            }
        }

        DB::transaction(function () use ($property, $channelIds, $sync) {
            $property->channels()->detach(array_diff($channelIds, array_keys($sync)));

            foreach ($sync as $id => $pivot) {
                if ($property->channels()->where('publishing_channels.id', $id)->exists()) {
                    $property->channels()->updateExistingPivot($id, $pivot);
                } else {
                    $property->channels()->attach($id, $pivot);
                }
            }
        });

        $property->unsetRelation('channels');
    }

    /** إضافة تقييم للعقار (يُدار من الداشبورد) */
    public function addReview(Property $property, array $data): void
    {
        $property->reviews()->create([
            'reviewer_name' => $data['reviewer_name'],
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
            'created_by' => auth()->id(),
        ]);
        $this->refreshRating($property);
    }

    public function refreshRating(Property $property): void
    {
        $property->update([
            'reviews_count' => $property->reviews()->count(),
            'rating' => round((float) $property->reviews()->avg('rating'), 2),
        ]);
    }
}
