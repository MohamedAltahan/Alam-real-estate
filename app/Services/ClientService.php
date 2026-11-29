<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientInteraction;
use App\Models\ClientPropertyNeed;
use App\Models\ClientStage;
use App\Models\ClientType;
use App\Models\ClientViewing;
use App\Support\FullTextQuery;
use App\Support\PhoneCountries;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * منطق العملاء المشترك — يخدم الداشبورد (Blade) والـ API معاً (API-first).
 */
class ClientService
{
    /** مفاتيح فلاتر القائمة */
    public const FILTER_KEYS = [
        'search', 'stage_id', 'agent_id', 'city_id', 'area_id', 'unit_type_id', 'category', 'area_from', 'area_to', 'rooms',
        'nationality', 'social_status', 'preferred_contact', 'from', 'to', 'notes_q', 'property_q', 'price_from', 'price_to',
        'source_id', 'in_person',
    ];

    /** فلاتر احتياج العقار — تُطبَّق معاً على سطر الاحتياج نفسه */
    private const NEED_FILTER_KEYS = ['city_id', 'area_id', 'unit_type_id', 'category', 'area_from', 'area_to', 'rooms'];

    /** فلاتر تبويب «الطلبات المميزة» في شاشة طلبات التواصل — الأساسية فقط */
    public const FEATURED_FILTER_KEYS = ['search', 'stage_id', 'agent_id'];

    public function __construct(private ClientAuditLogger $audit, private ViewingService $viewings) {}

    /** استعلام العملاء بعد تطبيق الفلاتر — يخدم القائمة وعدّادات المراحل معاً */
    private function filtered(array $filters = []): Builder
    {
        return Client::query()
            // بدون «عرض كل العملاء»: عملاء المستخدم فقط
            ->visibleTo(auth()->user())
            ->when($filters['search'] ?? null, fn (Builder $q, $search) => $this->applySearch($q, (string) $search))
            ->when($filters['stage_id'] ?? null, fn (Builder $q, $v) => $q->where('stage_id', $v))
            ->when($filters['agent_id'] ?? null, fn (Builder $q, $v) => $q->where('agent_id', $v))
            ->when($this->needFilters($filters), fn (Builder $q, array $need) => $q->whereHas('needs', fn (Builder $n) => $this->applyNeedFilters($n, $need)))
            ->when($filters['nationality'] ?? null, fn (Builder $q, $v) => $q->whereRaw('LOWER(nationality) LIKE ?', ['%'.mb_strtolower(trim((string) $v)).'%']))
            ->when($filters['social_status'] ?? null, fn (Builder $q, $v) => $q->where('social_status', $v))
            ->when($filters['preferred_contact'] ?? null, fn (Builder $q, $v) => $q->where('preferred_contact', $v))
            ->when($filters['source_id'] ?? null, fn (Builder $q, $v) => $q->where('source_id', $v))
            // حضوري: «نعم» = للعميل معاينة حضورية واحدة على الأقل · «لا» = لا توجد له معاينة حضورية
            ->when(in_array((string) ($filters['in_person'] ?? ''), ['0', '1'], true), fn (Builder $q) => $filters['in_person'] === '1'
                ? $q->whereHas('viewings', fn (Builder $v) => $v->where('in_person', true))
                : $q->whereDoesntHave('viewings', fn (Builder $v) => $v->where('in_person', true)))
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->where('created_at', '>=', Carbon::parse($v)->startOfDay()))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->where('created_at', '<=', Carbon::parse($v)->endOfDay()))
            ->when($this->notesTerm($filters), fn (Builder $q, $term) => $this->applyNotesSearch($q, $term))
            ->when($this->linkedPropertyFilters($filters), fn (Builder $q, array $f) => $this->applyLinkedProperty($q, $f));
    }

    /** @return array{term: string, from: ?float, to: ?float}|null فلاتر العقار المرتبط المعبّأة فقط */
    private function linkedPropertyFilters(array $filters): ?array
    {
        $term = trim((string) ($filters['property_q'] ?? ''));
        $from = is_numeric($filters['price_from'] ?? null) ? (float) $filters['price_from'] : null;
        $to = is_numeric($filters['price_to'] ?? null) ? (float) $filters['price_to'] : null;

        return ($term !== '' || $from !== null || $to !== null) ? ['term' => $term, 'from' => $from, 'to' => $to] : null;
    }

    /**
     * العقار المرتبط بالعميل (عقاراته أو معايناته): الاسم أو اسم المبنى أو الرقم المرجعي، ونطاق سعره.
     * الشروط كلها على العقار نفسه — «برج الحمرا» + 500–800 يعني عقاراً في البرج بهذا السعر.
     */
    private function applyLinkedProperty(Builder $query, array $f): void
    {
        $term = '%'.mb_strtolower($f['term']).'%';
        $match = fn (Builder $p) => $p
            ->when($f['term'] !== '', fn (Builder $p) => $p->where(fn (Builder $w) => $w
                ->whereRaw('LOWER(properties.title) LIKE ?', [$term])
                ->orWhereRaw('LOWER(properties.building_name) LIKE ?', [$term])
                ->orWhereRaw('LOWER(properties.reference_code) LIKE ?', [$term])))
            ->when($f['from'] !== null, fn (Builder $p) => $p->where('properties.price', '>=', $f['from']))
            ->when($f['to'] !== null, fn (Builder $p) => $p->where('properties.price', '<=', $f['to']));

        $query->where(fn (Builder $q) => $q->whereHas('properties', $match)->orWhereHas('viewings.property', $match));
    }

    /** @return array<string, string> فلاتر الاحتياج المعبّأة فقط */
    private function needFilters(array $filters): array
    {
        return collect($filters)->only(self::NEED_FILTER_KEYS)
            ->filter(fn ($v) => $v !== null && $v !== '')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    /** كل الشروط على سطر الاحتياج نفسه: محافظة/منطقة/نوع وحدة/نوع عقار/نطاق مساحة/عدد غرف */
    private function applyNeedFilters(Builder $query, array $need): void
    {
        $query
            ->when($need['city_id'] ?? null, fn (Builder $n, $v) => $n->where('city_id', $v))
            ->when($need['area_id'] ?? null, fn (Builder $n, $v) => $n->where('area_id', $v))
            ->when($need['unit_type_id'] ?? null, fn (Builder $n, $v) => $n->where('unit_type_id', $v))
            ->when($need['category'] ?? null, fn (Builder $n, $v) => $n->where('category', $v))
            ->when(is_numeric($need['area_from'] ?? null), fn (Builder $n) => $n->where('area_size', '>=', (float) $need['area_from']))
            ->when(is_numeric($need['area_to'] ?? null), fn (Builder $n) => $n->where('area_size', '<=', (float) $need['area_to']))
            ->when(is_numeric($need['rooms'] ?? null), fn (Builder $n) => $n->where('rooms', (int) $need['rooms']));
    }

    /** بحث عام: الاسم والبريد (بدون حساسية لحالة الأحرف) والهاتف بالأرقام فقط */
    private function applySearch(Builder $query, string $search): void
    {
        $term = '%'.mb_strtolower(trim($search)).'%';
        $digits = preg_replace('/\D+/', '', $search) ?? '';

        $query->where(function (Builder $q) use ($term, $digits, $search) {
            $q->whereRaw('LOWER(name) LIKE ?', [$term])
                ->orWhereRaw('LOWER(email) LIKE ?', [$term]);

            if ($digits === '') {
                return;
            }

            $q->orWhere('phone', 'like', "%{$digits}%");

            // لو كُتب الرقم بمفتاح الدولة (+965…) نبحث أيضاً بالرقم المحلي فقط
            $withCode = str_starts_with(trim($search), '+')
                || str_starts_with($digits, '00')
                || (strlen($digits) === 11 && str_starts_with($digits, '965'));

            if ($withCode) {
                $national = PhoneNumber::split($search)['national'];

                if ($national !== '' && $national !== $digits) {
                    $q->orWhere('phone', 'like', "%{$national}%");
                }
            }
        });
    }

    /** نص البحث في الملاحظات بعد التحقق من الحد الأدنى للطول */
    private function notesTerm(array $filters): ?string
    {
        $term = trim((string) ($filters['notes_q'] ?? ''));

        return mb_strlen($term) >= (int) config('clients.notes_min_length', 3) ? $term : null;
    }

    /**
     * البحث في الملاحظات: فهرس FULLTEXT على MariaDB/MySQL، وإلا LIKE.
     * يشمل أيضاً ملاحظات سجل التواصل (نصوص قصيرة، LIKE يكفيها).
     */
    private function applyNotesSearch(Builder $query, string $term): void
    {
        $like = '%'.mb_strtolower($term).'%';
        $driver = $query->getConnection()->getDriverName();
        $boolean = in_array($driver, ['mysql', 'mariadb'], true) && config('clients.notes_fulltext', true)
            ? FullTextQuery::boolean($term)
            : '';

        $query->where(function (Builder $q) use ($like, $boolean) {
            if ($boolean !== '') {
                $q->whereFullText(['notes'], $boolean, ['mode' => 'boolean']);
            } else {
                $q->whereRaw('LOWER(notes) LIKE ?', [$like]);
            }

            $q->orWhereExists(function ($sub) use ($like) {
                $sub->select(DB::raw(1))
                    ->from('client_interactions')
                    ->whereColumn('client_interactions.client_id', 'clients.id')
                    ->whereRaw('LOWER(client_interactions.notes) LIKE ?', [$like]);
            });
        });
    }

    /** قائمة العملاء مع بحث وفلاتر و pagination */
    public function paginate(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->filtered($filters)
            ->with([
                'stage', 'agent', 'recordedBy',
                'needs.city', 'needs.area', 'needs.unitType',
                'viewings.property.media', 'viewings.property.area', 'viewings.property.owner',
                'interactions.user', 'interactions.stage',
            ])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /** الطلبات المميزة: العملاء المعلَّمون «طلب مميز» — بنفس البحث والفلاتر الأساسية */
    public function paginateFeatured(array $filters = [], int $perPage = 12): LengthAwarePaginator
    {
        return $this->filtered(array_intersect_key($filters, array_flip(self::FEATURED_FILTER_KEYS)))
            ->featured()
            ->with(['stage', 'agent', 'needs.city', 'needs.area', 'needs.unitType'])
            ->latest()
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * عدد العملاء في كل مرحلة (لأزرار الفلتر) — بنفس الفلاتر الأخرى المفعّلة
     * لكن بدون فلتر المرحلة نفسه، حتى تظل كل الأزرار تعرض أعدادها.
     *
     * @return array{total:int, stages:array<int,int>}
     */
    public function stageCounts(array $filters = []): array
    {
        $base = $this->filtered(array_diff_key($filters, ['stage_id' => null]));

        return [
            'total' => (clone $base)->count(),
            'stages' => (clone $base)
                ->selectRaw('stage_id, COUNT(*) as aggregate')
                ->groupBy('stage_id')
                ->pluck('aggregate', 'stage_id')
                ->all(),
        ];
    }

    /** تفاصيل عميل مع كل ما يخصّه (لشاشة العميل الواحدة) */
    public function load(Client $client): Client
    {
        return $client->load([
            'stage', 'type', 'agent', 'source', 'recordedBy',
            'needs.city', 'needs.area', 'needs.unitType',
            'viewings.property.status', 'viewings.property.media', 'viewings.createdBy',
            'viewings.property.responsibles', 'viewings.property.agent', 'viewings.property.area', 'viewings.property.owner',
            'interactions.user', 'interactions.stage',
            'properties.status', 'properties.area', 'properties.unitType', 'properties.media',
            'auditLogs' => fn ($q) => $q->with('user')->limit(50),
        ]);
    }

    public function create(array $data, ?Request $request = null): Client
    {
        return DB::transaction(function () use ($data, $request) {
            $wonPropertyId = filled($data['won_property_id'] ?? null) ? (int) $data['won_property_id'] : null;
            [$needs, $viewings, $data] = $this->extractRows($data);

            $data['stage_id'] = $data['stage_id'] ?? ClientStage::where('key', ClientStage::KEY_NEW)->value('id');
            $data['type_id'] = $data['type_id'] ?? $this->tenantTypeId();
            $data['phone_code'] = $data['phone_code'] ?? PhoneCountries::DEFAULT;
            $data['recorded_by'] = auth()->id();

            // عميل جديد بمعاينات ⇒ يبدأ في «معاينة العقار» (لو حالته المختارة قبلها)
            if (! empty($viewings) && ($viewingStage = $this->viewingStageAfter($data['stage_id']))) {
                $data['stage_id'] = $viewingStage->id;
            }

            $client = Client::create($data);

            $this->syncNeeds($client, $needs);
            $this->syncViewings($client, $viewings);
            $this->syncFiles($client, $request);

            // عميل جديد بحالة «ربح/خسارة»: نتائج معايناته تتبع الحالة كما في قائمة الحالة
            $stage = ClientStage::find($client->stage_id);
            if ($stage && $this->settlesViewings($stage)) {
                $this->applyStageOutcomes($client, $stage, $wonPropertyId);
            }

            return $client;
        });
    }

    public function update(Client $client, array $data, ?Request $request = null): Client
    {
        return DB::transaction(function () use ($client, $data, $request) {
            $wonPropertyId = filled($data['won_property_id'] ?? null) ? (int) $data['won_property_id'] : null;
            [$needs, $viewings, $data] = $this->extractRows($data);

            // الخيار الفارغ في فورم التعديل = بدون تغيير
            $stageId = filled($data['stage_id'] ?? null) ? (int) $data['stage_id'] : null;
            unset($data['stage_id']);
            $stage = $stageId && $stageId !== (int) $client->stage_id ? ClientStage::findOrFail($stageId) : null;

            // ربح/خسارة تُطبَّق بعد مزامنة المعاينات عبر changeStage (تضبط نتائج المعاينات)،
            // وغيرهما يُحفظ مع باقي البيانات — مع التقدّم إلى «معاينة العقار» لو أُضيفت معاينة
            if (! $stage || ! $this->settlesViewings($stage)) {
                $targetId = $stage?->id ?? $client->stage_id;
                $adding = collect($viewings ?? [])->contains(fn ($row) => empty($row['id']));

                if ($adding && ($viewingStage = $this->viewingStageAfter($targetId))) {
                    $targetId = $viewingStage->id;
                }

                if ((int) $targetId !== (int) $client->stage_id) {
                    $data['stage_id'] = $targetId;
                }
            }

            $client->update($data);

            $this->syncNeeds($client, $needs);
            $this->syncViewings($client, $viewings);
            $this->syncFiles($client, $request);

            if ($stage && $this->settlesViewings($stage)) {
                $this->changeStage($client, $stage, $wonPropertyId);
            }

            return $client;
        });
    }

    /** ربح/خسارة: الحالتان اللتان تفرضان نتائج المعاينات */
    private function settlesViewings(ClientStage $stage): bool
    {
        return in_array($stage->key, [ClientStage::KEY_WON, ClientStage::KEY_LOST], true);
    }

    /** ملفات العميل: حذف المحدد للحذف ثم إضافة الملفات الجديدة — كل ملف يُسجَّل في سجل التعديلات */
    private function syncFiles(Client $client, ?Request $request): void
    {
        if (! $request) {
            return;
        }

        foreach ((array) $request->input('files_removed', []) as $id) {
            $media = $client->media()->where('id', (int) $id)->first();

            if ($media) {
                $this->audit->record($client, 'file_removed', null, ['file' => ['old' => $media->file_name, 'new' => null]]);
                $media->delete();
            }
        }

        foreach ((array) $request->file('files', []) as $file) {
            if ($file) {
                $media = $client->addMedia($file)->toMediaCollection(Client::FILES);
                $this->audit->record($client, 'file_added', null, ['file' => ['old' => null, 'new' => $media->file_name]]);
            }
        }
    }

    public function delete(Client $client): void
    {
        DB::transaction(function () use ($client) {
            $this->audit->record($client, 'deleted', null, $this->audit->snapshot($client, ['name', 'phone_code', 'phone', 'email'], removed: true));

            $client->delete();
        });
    }

    /**
     * تسجيل تفاعل (مكالمة/مقابلة) — ولو معاه مرحلة جديدة، يغيّر حالة العميل عبر changeStage
     * (ربح ⇒ العقار المختار «ربح» والباقي «غير مهتم»، خسارة ⇒ كل المعاينات «غير مهتم»).
     */
    public function logInteraction(Client $client, array $data): ClientInteraction
    {
        return DB::transaction(function () use ($client, $data) {
            $stageId = filled($data['stage_id'] ?? null) ? (int) $data['stage_id'] : null;

            $interaction = $client->interactions()->create([
                'user_id' => $data['user_id'] ?? auth()->id(),
                'type' => $data['type'],
                'notes' => $data['notes'] ?? null,
                'stage_id' => $stageId,
                'occurred_at' => $data['occurred_at'] ?? now(),
            ]);

            $this->audit->record($client, 'interaction_logged', $interaction, $this->audit->snapshot($interaction, ['type', 'notes', 'stage_id']));

            if ($stageId && $stageId !== (int) $client->stage_id) {
                $wonPropertyId = filled($data['won_property_id'] ?? null) ? (int) $data['won_property_id'] : null;
                $this->changeStage($client, ClientStage::findOrFail($stageId), $wonPropertyId);
            }

            return $interaction;
        });
    }

    /**
     * تغيير حالة الطلب — الطريق الوحيد لتغييرها (قائمة الحالة، فورم العميل، تسجيل التواصل).
     * «ربح»: العقار المختار من معاينات العميل نتيجته «ربح» وباقي المعاينات «غير مهتم».
     * «خسارة»: كل المعاينات «غير مهتم». غير ذلك: الحالة وحدها. كل تغيير يُسجَّل في سجل العميل.
     */
    public function changeStage(Client $client, ClientStage $stage, ?int $wonPropertyId = null): Client
    {
        return DB::transaction(function () use ($client, $stage, $wonPropertyId) {
            $this->applyStageOutcomes($client, $stage, $wonPropertyId);

            // ClientObserver يسجّل تغيير الحالة ويضبط won_at
            if ((int) $client->stage_id !== (int) $stage->id) {
                $client->update(['stage_id' => $stage->id]);
            }

            return $client;
        });
    }

    /** نتائج المعاينات التي تفرضها الحالة: ربح/خسارة فقط، وباقي الحالات لا تلمس المعاينات */
    public function applyStageOutcomes(Client $client, ClientStage $stage, ?int $wonPropertyId = null): void
    {
        $viewings = $client->viewings()->get();

        $outcomeFor = match ($stage->key) {
            ClientStage::KEY_WON => $this->wonOutcomes($viewings, $wonPropertyId),
            ClientStage::KEY_LOST => fn (ClientViewing $v) => ClientViewing::OUTCOME_NOT_INTERESTED,
            default => null,
        };

        if (! $outcomeFor) {
            return;
        }

        foreach ($viewings as $viewing) {
            $outcome = $outcomeFor($viewing);

            if ($viewing->outcome !== $outcome) {
                $this->viewings->updateOutcome($viewing->setRelation('client', $client), $outcome);
            }
        }
    }

    /**
     * معاينة جديدة تنقل العميل إلى «معاينة العقار» — للأمام فقط:
     * لا تمس حالة نهائية (ربح/خسارة) ولا حالة ترتيبها بعد «معاينة العقار».
     */
    public function advanceToViewing(Client $client): bool
    {
        $viewingStage = $this->viewingStageAfter($client->stage_id);

        if (! $viewingStage) {
            return false;
        }

        // ClientObserver يسجّل تغيير الحالة في سجل العميل
        $client->update(['stage_id' => $viewingStage->id]);

        return true;
    }

    /** مرحلة «معاينة العقار» لو كانت الحالة المعطاة قبلها (وإلا null) */
    public function viewingStageAfter(int|string|null $stageId): ?ClientStage
    {
        $viewingStage = ClientStage::where('key', ClientStage::KEY_VIEWING)->where('is_active', true)->first();

        if (! $viewingStage || (int) $stageId === (int) $viewingStage->id) {
            return null;
        }

        $current = $stageId ? ClientStage::find($stageId) : null;

        if ($current && ($current->is_final
            || in_array($current->key, [ClientStage::KEY_WON, ClientStage::KEY_LOST], true)
            || (int) $current->sort_order >= (int) $viewingStage->sort_order)) {
            return null;
        }

        return $viewingStage;
    }

    /**
     * @return Closure(ClientViewing): string نتيجة كل معاينة عند «ربح»
     *
     * بلا اختيار وللعميل عقار واحد فقط في معايناته ⇒ هو عقار الربح.
     */
    private function wonOutcomes(Collection $viewings, ?int $wonPropertyId): Closure
    {
        $propertyIds = $viewings->map(fn (ClientViewing $v) => (int) $v->property_id)->unique()->values();
        $wonPropertyId ??= $propertyIds->count() === 1 ? $propertyIds->first() : null;

        if ($viewings->isNotEmpty() && ! $propertyIds->contains((int) $wonPropertyId)) {
            throw ValidationException::withMessages(['won_property_id' => 'اختر العقار الذي تم الربح عليه من معاينات العميل.']);
        }

        return fn (ClientViewing $v) => (int) $v->property_id === (int) $wonPropertyId
            ? ClientViewing::OUTCOME_WON
            : ClientViewing::OUTCOME_NOT_INTERESTED;
    }

    /** معرّف نوع «مستأجر» — كل العملاء الجدد يُسجَّلون به */
    public function tenantTypeId(): ?int
    {
        $id = ClientType::where('key', 'tenant')->value('id');

        return $id ? (int) $id : null;
    }

    /** مراحل الـ Pipeline للاستخدام في الفلاتر والفورمات */
    public function stages()
    {
        return ClientStage::where('is_active', true)->orderBy('sort_order')->get();
    }

    // ===== الأسطر المتعددة: الاحتياجات والمعاينات =====

    /**
     * فصل أسطر الاحتياجات والمعاينات عن بيانات العميل.
     * غياب المفتاح = لا تلمس الأسطر الحالية (مفيد للـ API)، ووجوده = مزامنة كاملة.
     *
     * @return array{0: ?array, 1: ?array, 2: array}
     */
    private function extractRows(array $data): array
    {
        $needs = array_key_exists('needs', $data) ? (array) $data['needs'] : null;
        $viewings = array_key_exists('viewings', $data) ? (array) $data['viewings'] : null;

        unset($data['needs'], $data['viewings'], $data['files'], $data['files_removed'], $data['won_property_id']);

        return [$needs, $viewings, $data];
    }

    private function syncNeeds(Client $client, ?array $rows): void
    {
        if ($rows === null) {
            return;
        }

        $existing = $client->needs()->get()->keyBy('id');
        $kept = [];
        $fields = ['category', 'unit_type_id', 'city_id', 'area_id', 'area_size', 'rooms'];

        foreach (array_values($rows) as $index => $row) {
            $attributes = [
                'category' => ($row['category'] ?? null) ?: null,
                'unit_type_id' => ($row['unit_type_id'] ?? null) ?: null,
                'city_id' => ($row['city_id'] ?? null) ?: null,
                'area_id' => ($row['area_id'] ?? null) ?: null,
                'area_size' => is_numeric($row['area_size'] ?? null) ? round((float) $row['area_size'], 2) : null,
                'rooms' => is_numeric($row['rooms'] ?? null) ? (int) $row['rooms'] : null,
                'sort_order' => $index,
            ];

            $need = ! empty($row['id']) ? $existing->get((int) $row['id']) : null;

            if ($need) {
                $need->fill($attributes);
                $changes = $this->audit->changes($need, $need->getDirty(), ['sort_order', 'created_at', 'updated_at']);

                if ($need->isDirty()) {
                    $need->save();
                }

                if ($changes) {
                    $this->audit->record($client, 'need_updated', $need, $changes);
                }
            } else {
                $need = $client->needs()->create($attributes);
                $this->audit->record($client, 'need_added', $need, $this->audit->snapshot($need, $fields));
            }

            $kept[] = $need->id;
        }

        foreach ($existing->except($kept) as $need) {
            /** @var ClientPropertyNeed $need */
            $this->audit->record($client, 'need_removed', $need, $this->audit->snapshot($need, $fields, removed: true));
            $need->delete();
        }

        $client->unsetRelation('needs');
    }

    private function syncViewings(Client $client, ?array $rows): void
    {
        if ($rows === null) {
            return;
        }

        $existing = $client->viewings()->get()->keyBy('id');
        $kept = [];
        $fields = ['property_id', 'scheduled_at', 'in_person', 'outcome', 'notes'];

        foreach (array_values($rows) as $index => $row) {
            $propertyId = (int) $row['property_id'];
            $outcome = in_array($row['outcome'] ?? null, ClientViewing::OUTCOMES, true) ? $row['outcome'] : ClientViewing::OUTCOME_PENDING;

            $attributes = [
                'property_id' => $propertyId,
                'scheduled_at' => $row['scheduled_at'],
                'in_person' => array_key_exists('in_person', $row) && $row['in_person'] !== null ? (bool) $row['in_person'] : true,
                'outcome' => $outcome,
                'notes' => $row['notes'] ?? null,
            ];

            // أي عقار قابل للمعاينة مهما كانت حالته (مباع/قيد التدقيق) — الحالة للعلم فقط
            $viewing = ! empty($row['id']) ? $existing->get((int) $row['id']) : null;

            if ($viewing) {
                $viewing->fill($attributes);

                if ($viewing->isDirty('outcome')) {
                    $viewing->outcome_at = $outcome === ClientViewing::OUTCOME_PENDING ? null : now();
                }

                // تغيّر الموعد إلى المستقبل يعيد تفعيل التذكير
                if ($viewing->isDirty('scheduled_at') && $viewing->scheduled_at?->isFuture()) {
                    $viewing->reminded_at = null;
                }

                $changes = $this->audit->changes($viewing, $viewing->getDirty(), ['outcome_at', 'reminded_at', 'created_at', 'updated_at']);

                if ($viewing->isDirty()) {
                    $viewing->save();
                }

                if ($changes) {
                    $this->audit->record($client, 'viewing_updated', $viewing, $changes);
                }
            } else {
                $viewing = $client->viewings()->create($attributes + [
                    'created_by' => auth()->id(),
                    'outcome_at' => $outcome === ClientViewing::OUTCOME_PENDING ? null : now(),
                ]);

                $this->audit->record($client, 'viewing_added', $viewing, $this->audit->snapshot($viewing, $fields));
            }

            $kept[] = $viewing->id;
        }

        foreach ($existing->except($kept) as $viewing) {
            /** @var ClientViewing $viewing */
            $this->audit->record($client, 'viewing_removed', $viewing, $this->audit->snapshot($viewing, $fields, removed: true));
            $viewing->delete();
        }

        $client->unsetRelation('viewings');
    }
}
