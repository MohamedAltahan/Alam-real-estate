<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

class ClientStage extends Model
{
    use HasTranslations;

    /** «طلب جديد»: حالة العميل الافتراضية */
    public const KEY_NEW = 'new';

    /** «معاينة العقار»: يصلها العميل تلقائياً عند إضافة معاينة له (للأمام فقط) */
    public const KEY_VIEWING = 'viewing';

    /** «ربح»: يُختار معه العقار الذي أُغلقت عليه الصفقة */
    public const KEY_WON = 'closed_won';

    /** «خسارة»: كل معاينات العميل تصبح «غير مهتم» */
    public const KEY_LOST = 'closed_lost';

    protected $fillable = ['name', 'key', 'color', 'sort_order', 'is_final', 'is_active'];

    public array $translatable = ['name'];

    protected $casts = [
        'is_final' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class, 'stage_id');
    }
}
