<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\LogInteractionRequest;
use App\Http\Requests\StoreClientRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Models\Area;
use App\Models\City;
use App\Models\Client;
use App\Models\ClientStage;
use App\Models\UnitType;
use App\Models\User;
use App\Services\ClientService;
use App\Support\ClientAuditPresenter;
use App\Support\ClientFields;
use App\Support\ClientFormData;
use App\Support\PropertyLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClientController extends Controller
{
    public function __construct(private ClientService $clients) {}

    public function index(Request $request): View
    {
        $filters = $request->only(ClientService::FILTER_KEYS);

        return view('dashboard.clients.index', [
            'clients' => $this->clients->paginate($filters),
            'stageCounts' => $this->clients->stageCounts($filters),
            'stages' => $this->clients->stages(),
            'agents' => $this->agents(),
            'cities' => City::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'areas' => Area::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'city_id']),
            'unitTypes' => UnitType::where('is_active', true)->orderBy('sort_order')->get(),
            'nationalities' => Client::query()->whereNotNull('nationality')->distinct()->orderBy('nationality')->pluck('nationality'),
            // فلتر «مصدر العميل»: كل المصادر حتى المتوقفة
            'sourceOptions' => ClientFormData::sources(null, all: true),
            'filters' => $filters,
            'form' => ClientFormData::for(null),
        ]);
    }

    public function store(StoreClientRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // بدون «تغيير مندوب المبيعات للعميل»: العميل الجديد باسم مندوب المبيعات الذي أضافه (أو بلا مندوب)
        if (! $request->user()->can('clients.assign')) {
            $data['agent_id'] = $request->user()->is_agent ? $request->user()->id : null;
        }

        $this->clients->create($data, $request);

        return back()->with('success', 'تم إضافة العميل بنجاح.');
    }

    public function show(Client $client): View
    {
        $client = $this->clients->load($client);

        return view('dashboard.clients.show', [
            'client' => $client,
            'stages' => $this->clients->stages(),
            'agents' => $this->agents(),
            'auditLogs' => ClientAuditPresenter::present($client->auditLogs),
            'form' => ClientFormData::for($client),
        ]);
    }

    /** نافذة «العقارات المستهدفة» في القائمة: معاينات العميل مع تغيير النتيجة وعلامات واتساب */
    public function viewingsPanel(Client $client): View
    {
        $client->load([
            'needs.city', 'needs.area', 'needs.unitType', 'agent',
            'viewings.property.area', 'viewings.property.media',
            'viewings.property.responsibles', 'viewings.property.agent', 'viewings.property.owner',
        ]);

        // العميل نفسه هو صاحب كل معاينة — نضبط العلاقة بدل استعلام لكل سطر
        $client->viewings->each(fn ($viewing) => $viewing->setRelation('client', $client));

        return view('dashboard.clients._targets', ['client' => $client]);
    }

    public function update(UpdateClientRequest $request, Client $client): RedirectResponse
    {
        $data = $request->validated();

        // بدون «تغيير مندوب المبيعات للعميل»: المندوب يبقى كما هو
        if (! $request->user()->can('clients.assign')) {
            unset($data['agent_id']);
        }

        $this->clients->update($client, $data, $request);

        return back()->with('success', 'تم تحديث بيانات العميل.');
    }

    public function destroy(Client $client): RedirectResponse
    {
        // عميله فقط ما لم يملك «تعديل كل العملاء»
        abort_unless(auth()->user()->can('clients.delete') && $client->managedBy(auth()->user()), 403);

        $this->clients->delete($client);

        return redirect()
            ->route('dashboard.clients.index')
            ->with('success', 'تم حذف العميل.');
    }

    public function logInteraction(LogInteractionRequest $request, Client $client): RedirectResponse
    {
        $this->clients->logInteraction($client, $request->validated());

        return back()->with('success', 'تم تسجيل التواصل وتحديث الحالة.');
    }

    /** قائمة «حالة الطلب» في صفحة العميل — «ربح» يحمل العقار المختار من المعاينات */
    public function updateStage(Request $request, Client $client): RedirectResponse
    {
        abort_unless($request->user()->can('manage-client', $client), 403);

        $data = $request->validate([
            'stage_id' => ['required', Rule::exists('client_stages', 'id')->where('is_active', true)],
            'won_property_id' => ['nullable', 'integer'],
        ], [], ['stage_id' => 'حالة الطلب', 'won_property_id' => 'العقار']);

        $stage = ClientStage::findOrFail($data['stage_id']);
        $this->clients->changeStage($client, $stage, isset($data['won_property_id']) ? (int) $data['won_property_id'] : null);

        $message = match ($stage->key) {
            ClientStage::KEY_WON => ' — العقار المختار «ربح» وباقي العقارات «غير مهتم».',
            ClientStage::KEY_LOST => ' — كل العقارات «غير مهتم».',
            default => '.',
        };

        return back()->with('success', 'تم تغيير حالة الطلب إلى «'.$stage->name.'»'.$message);
    }

    /** بحث العقارات لحقل المعاينة (بالرقم المرجعي أو العنوان) — JSON لأعلى 20 نتيجة */
    public function propertyLookup(Request $request): JsonResponse
    {
        return response()->json(PropertyLookup::search((string) $request->query('q', '')));
    }

    private function agents()
    {
        return User::where('is_agent', true)->orderBy('name')->get(['id', 'name']);
    }

    /** يُستخدم في الواجهة لتسميات القيم الثابتة */
    public static function labels(): array
    {
        return [
            'contact' => ClientFields::CONTACT_METHODS,
            'social' => ClientFields::SOCIAL_STATUSES,
            'outcomes' => ClientFields::OUTCOMES,
        ];
    }
}
