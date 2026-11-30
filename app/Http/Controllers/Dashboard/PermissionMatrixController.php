<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionMatrixController extends Controller
{
    public function __construct(private ActivityLogger $activity) {}

    /** الوحدات (اللي لها شاشات فقط) وأفعالها */
    public const MODULES = [
        'dashboard' => 'لوحة التحكم',
        'notifications' => 'الإشعارات',
        'clients' => 'إدارة العملاء',
        'tasks' => 'المهام',
        'property_owners' => 'إدارة الملّاك',
        'field_owners' => 'الميداني',
        'contact_requests' => 'طلبات التواصل',
        'marketing_sources' => 'التسويق',
        'website' => 'الموقع الإلكتروني',
        'properties' => 'العقارات',
        'areas' => 'إدارة المناطق',
        'unit_types' => 'أنواع العقارات',
        'publishing_channels' => 'المواقع والسوشال ميديا',
        'whatsapp' => 'واتساب',
        'roles' => 'الأدوار',
        'permissions' => 'الصلاحيات',
        'supervisors' => 'المشرفين',
        'reports' => 'التقارير',
        'activity' => 'سجل النشاط',
        'watermark' => 'واتر مارك',
    ];

    public const ACTIONS = [
        'view' => 'عرض',
        'create' => 'إضافة',
        'edit' => 'تعديل',
        'delete' => 'حذف',
        'export' => 'تصدير',
    ];

    /** الإجراءات الفعلية للوحدات التي لا تستخدم كل أعمدة المصفوفة. */
    public const MODULE_ACTIONS = [
        'dashboard' => ['view'],
        'notifications' => ['view', 'edit'],
        'clients' => ['view', 'create', 'edit', 'delete'],
        'tasks' => ['view', 'create', 'edit', 'delete'],
        'property_owners' => ['view', 'create', 'edit', 'delete'],
        'field_owners' => ['view', 'create', 'edit', 'delete'],
        'contact_requests' => ['view', 'edit', 'delete'],
        'marketing_sources' => ['view', 'create', 'edit', 'delete'],
        'website' => ['view', 'edit'],
        'properties' => ['view', 'create', 'edit', 'delete'],
        'areas' => ['view', 'create', 'edit', 'delete'],
        'unit_types' => ['view', 'create', 'edit', 'delete'],
        'publishing_channels' => ['view', 'create', 'edit', 'delete'],
        'whatsapp' => ['view', 'edit'],
        'roles' => ['view', 'create', 'edit', 'delete'],
        'permissions' => ['view', 'edit'],
        'supervisors' => ['view', 'create', 'edit', 'delete'],
        'reports' => ['view'],
        'activity' => ['view'],
        'watermark' => ['view', 'edit'],
    ];

    /**
     * صلاحيات تفصيلية داخل الوحدات (تظهر تحت المصفوفة) — لسحب أجزاء بعينها من دور مثل مندوب المبيعات.
     * base: الصلاحية التي كانت تكفي قبل إضافتها، فتُمنح تلقائياً لمن يملكها (لا يتغيّر السلوك حتى تُلغى).
     * null: تُمنح لكل الأدوار · false: لا تُمنح تلقائياً لأي دور (مدير النظام يملكها دائماً).
     */
    public const EXTRAS = [
        User::CHANGE_PASSWORD => [
            'module' => 'account',
            'label' => 'تغيير كلمة المرور',
            'hint' => 'بدونها لا يستطيع المستخدم تغيير كلمة مروره: لا من إعدادات الحساب ولا عبر «نسيت كلمة المرور» — يغيّرها له المدير من شاشة المشرفين.',
            // null: تُمنح لكل الأدوار — كان متاحاً للجميع قبل إضافتها
            'base' => null,
        ],
        'clients.view_all' => [
            'module' => 'clients',
            'label' => 'عرض كل العملاء',
            'hint' => 'بدونها يرى المستخدم عملاءه فقط: المسجَّلين باسمه كمندوب مبيعات أو الذين أضافهم بنفسه — في القائمة والمعاينات والإشعارات ولوحة التحكم.',
            'base' => 'clients.view',
        ],
        'clients.assign' => [
            'module' => 'clients',
            'label' => 'تغيير مندوب المبيعات للعميل',
            'hint' => 'بدونها لا يستطيع اختيار أو تغيير مندوب العميل؛ والعميل الذي يضيفه مندوب المبيعات يُسجَّل باسمه تلقائياً.',
            'base' => 'clients.edit',
        ],
        'clients.edit_all' => [
            'module' => 'clients',
            'label' => 'تعديل كل العملاء',
            'hint' => 'بدونها يعدّل المستخدم عملاءه فقط (المسجَّلين باسمه كمندوب مبيعات أو الذين أضافهم): البيانات والحالة وسجل التواصل والمعاينات ورسائل واتساب والحذف — وعملاء غيره للعرض فقط (مع «عرض كل العملاء»).',
            'base' => 'clients.edit',
        ],
        'properties.view_commission' => [
            'module' => 'properties',
            'label' => 'عرض نسبة عمولة المالك',
            'hint' => 'بدونها تُخفى نسبة العمولة من قائمة العقارات وفلترها وتفاصيل العقار وفورمه.',
            'base' => 'properties.view',
        ],
        'properties.edit_all' => [
            'module' => 'properties',
            'label' => 'تعديل كل العقارات',
            'hint' => 'بدونها يعدّل المستخدم العقارات المسجّلة باسمه كمندوب مبيعات فقط: التعديل وتغيير الحالة وقنوات النشر والتقييمات والأرشفة والاسترجاع.',
            'base' => 'properties.edit',
        ],
        'properties.assign' => [
            'module' => 'properties',
            'label' => 'تغيير مندوب المبيعات للعقار',
            'hint' => 'بدونها لا يستطيع اختيار أو تغيير مندوب العقار؛ والعقار الذي يضيفه مندوب المبيعات يُسجَّل باسمه تلقائياً.',
            'base' => 'properties.edit',
        ],
        'properties.change_status' => [
            'module' => 'properties',
            'label' => 'تغيير حالة العقار',
            'hint' => 'بدونها يُضاف العقار الجديد بحالة «قيد التدقيق» تلقائياً، ولا يغيّر المستخدم حالة أي عقار (متاح/مباع...) — يبقى تعديل باقي بيانات العقار حسب صلاحية التعديل.',
            'base' => 'properties.edit',
        ],
        'properties.view_owner' => [
            'module' => 'properties',
            'label' => 'عرض مالك العقار',
            'hint' => 'بدونها يُخفى اسم المالك أينما ظهر العقار: القائمة وفلترها وتفاصيل العقار وفورمه والأرشيف واختيار العقار في المهام والمعاينات ونافذة رسائل واتساب، ولا يُبحث باسمه.',
            'base' => 'properties.view',
        ],
        'field_owners.view_all' => [
            'module' => 'field_owners',
            'label' => 'عرض كل الزيارات الميدانية',
            'hint' => 'بدونها يرى المستخدم الزيارات التي سجّلها بنفسه فقط — في القائمة والتفاصيل والتعديل والتحويل لمالك أو عقار.',
            'base' => 'field_owners.view',
        ],
        'tasks.view_all' => [
            'module' => 'tasks',
            'label' => 'عرض كل المهام',
            'hint' => 'بها يرى المستخدم كل مهام النظام ويتابعها (ويعدّلها مع صلاحية التعديل)؛ وبدونها يرى المسندة له أو التي أسندها فقط.',
            'base' => false,
        ],
    ];

    /** مجموعات الصلاحيات التفصيلية التي ليست وحدة في المصفوفة */
    public const EXTRA_GROUPS = ['account' => 'الحساب'];

    /** «العقارات: تعديل · العملاء: حذف» — لسجل النشاط */
    public static function describePermissions(array $names): string
    {
        return collect($names)->map(function (string $name) {
            if (isset(self::EXTRAS[$name])) {
                $group = self::EXTRAS[$name]['module'];

                return (self::MODULES[$group] ?? self::EXTRA_GROUPS[$group] ?? $group).': '.self::EXTRAS[$name]['label'];
            }

            [$module, $action] = array_pad(explode('.', $name, 2), 2, '');

            return (self::MODULES[$module] ?? $module).': '.(self::ACTIONS[$action] ?? $action);
        })->implode(' · ');
    }

    /** @return array<int, string> */
    public static function actionsFor(string $module): array
    {
        return self::MODULE_ACTIONS[$module] ?? array_keys(self::ACTIONS);
    }

    public function index(Request $request): View
    {
        $roles = Role::orderBy('id')->get();
        $current = $roles->firstWhere('id', $request->integer('role')) ?? $roles->first();

        return view('dashboard.permissions.index', [
            'roles' => $roles,
            'current' => $current,
            'assigned' => $current ? $current->permissions->pluck('name')->flip() : collect(),
            'modules' => self::MODULES,
            'actions' => self::ACTIONS,
            'extras' => self::EXTRAS,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('permissions.edit'), 403);

        $data = $request->validate([
            'role_id' => ['required', 'exists:roles,id'],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
        ]);

        $role = Role::findOrFail($data['role_id']);

        // نقبل فقط الصلاحيات ضمن الوحدات والأفعال المعرّفة
        $valid = [];
        foreach (array_keys(self::MODULES) as $m) {
            foreach (self::actionsFor($m) as $a) {
                $valid[] = "{$m}.{$a}";
            }
        }
        $valid = array_merge($valid, array_keys(self::EXTRAS));
        $selected = array_values(array_intersect($data['permissions'] ?? [], $valid));

        // نتأكد أن الصلاحيات موجودة ثم نزامنها
        foreach ($selected as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        $previous = $role->permissions->pluck('name')->all();
        $role->syncPermissions($selected);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // سجل النشاط: ما أُضيف وما أُزيل بأسمائه العربية «الوحدة: الفعل»
        $added = array_values(array_diff($selected, $previous));
        $removed = array_values(array_diff($previous, $selected));

        $this->activity->updated($role, [], array_filter([
            'permissions_added' => $added ? ['old' => null, 'new' => self::describePermissions($added)] : null,
            'permissions_removed' => $removed ? ['old' => self::describePermissions($removed), 'new' => null] : null,
        ]));

        return redirect()
            ->route('dashboard.permissions.index', ['role' => $role->id])
            ->with('success', 'تم حفظ صلاحيات الدور «'.($role->description ?: $role->name).'».');
    }
}
