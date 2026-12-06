<?php

namespace App\Models;

use App\Concerns\InteractsWithWebImages;
use App\Observers\ActivityObserver;
use App\Observers\PropertyObserver;
use App\Support\PhoneNumber;
use App\Support\SiteFlags;
use App\Support\Video;
use App\Support\Watermark;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Translatable\HasTranslations;

#[ObservedBy([PropertyObserver::class, ActivityObserver::class])]
class Property extends Model implements HasMedia
{
    use HasTranslations;
    use InteractsWithWebImages;
    // الحذف ينقل العقار إلى «الأرشيف» ويمكن استرجاعه — لا حذف نهائي من الشاشة
    use SoftDeletes;

    protected $table = 'properties';

    protected $fillable = [
        'reference_code', 'title', 'short_description', 'description', 'specifications',
        'area_id', 'category_id', 'unit_type_id', 'purpose', 'price', 'price_period',
        'status_id', 'owner_id', 'agent_id', 'bedrooms', 'bathrooms', 'area_size',
        'block', 'street', 'building', 'latitude', 'longitude',
        'video_url', 'is_featured', 'rating', 'reviews_count',
        'city_id', 'map_url', 'building_name', 'owner_commission_rate',
        'is_furnished', 'guard_name', 'guard_phone_code', 'guard_phone', 'watermark',
    ];

    /** صفات تعني «حارس العقار» في أرقام الزيارات الميدانية */
    public const GUARD_ROLES = ['الحارس', 'حارس', 'حارس العقار'];

    /** عدد المشاهدات داخلي للشركة فقط — لا يدخل في أي تحويل JSON/مصفوفة */
    protected $hidden = ['views_count'];

    /** حقول قابلة للترجمة AR/EN */
    public array $translatable = ['title', 'short_description', 'description', 'specifications'];

    protected $casts = [
        'price' => 'decimal:3',
        'area_size' => 'decimal:2',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'rating' => 'decimal:2',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
        'reviews_count' => 'integer',
        'views_count' => 'integer',
        'is_featured' => 'boolean',
        'is_furnished' => 'boolean',
        'watermark' => 'boolean',
        'owner_commission_rate' => 'decimal:2',
        // تاريخ البيع الفعلي — يضبطه PropertyObserver عند الانتقال إلى «مباع» (ليس fillable)
        'sold_at' => 'datetime',
    ];

    // ===== العلاقات =====

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** المحافظة */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(PropertyCategory::class, 'category_id');
    }

    public function unitType(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'unit_type_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(PropertyStatus::class, 'status_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(PropertyOwner::class, 'owner_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /** من نقل العقار إلى الأرشيف */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class, 'property_amenity');
    }

    /** تقييمات العقار (polymorphic) */
    public function reviews(): MorphMany
    {
        return $this->morphMany(Review::class, 'reviewable');
    }

    /** العملاء المرتبطين بهذا العقار */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'client_property')
            ->withPivot('relation', 'notes')
            ->withTimestamps();
    }

    /** معاينات العملاء لهذا العقار */
    public function viewings(): HasMany
    {
        return $this->hasMany(ClientViewing::class);
    }

    /** المسؤولون عن العقار: مختارون من مسؤولي المالك — إليهم (ومعهم الحارس) تُرسل رسائل المعاينة */
    public function responsibles(): BelongsToMany
    {
        return $this->belongsToMany(PropertyOwnerContact::class, 'property_responsibles', 'property_id', 'contact_id')
            ->orderBy('property_owner_contacts.sort_order')
            ->orderBy('property_owner_contacts.id');
    }

    /** قنوات النشر التي نُشر عليها العقار (مع رابط الإعلان) */
    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(PublishingChannel::class, 'property_channel', 'property_id', 'channel_id')
            ->withPivot('url')
            ->withTimestamps()
            ->orderBy('publishing_channels.sort_order');
    }

    public function websites(): BelongsToMany
    {
        return $this->channels()->where('publishing_channels.kind', PublishingChannel::KIND_WEBSITE);
    }

    public function socialChannels(): BelongsToMany
    {
        return $this->channels()->where('publishing_channels.kind', PublishingChannel::KIND_SOCIAL);
    }

    // ===== Accessors =====

    /** معرّف فيديو يوتيوب (للتشغيل داخل الموقع بدل التحويل لليوتيوب) */
    public function getVideoIdAttribute(): ?string
    {
        return Video::youtubeId($this->video_url);
    }

    /**
     * تحويلات الصور تُسجَّل على العقار نفسه (لا نسخة فارغة) ليُقرأ اختياره للعلامة المائية.
     * الصور تحمل عقارها عبر chaperone — فلا استعلام إضافي لكل رابط صورة في القوائم.
     */
    public bool $registerMediaConversionsUsingModelInstance = true;

    public function media(): MorphMany
    {
        return $this->morphMany($this->getMediaModel(), 'model')->chaperone('model');
    }

    /**
     * العلامة المائية على الغلاف والمعرض فقط — تُدار من تبويب «واتر مارك»،
     * ولكل عقار اختياره «تطبيق العلامة المائية» (الافتراضي نعم).
     */
    protected function shouldWatermark(?Media $media): bool
    {
        return ($this->watermark ?? true) !== false
            && in_array($media?->collection_name, Watermark::COLLECTIONS, true);
    }

    /** غلاف العقار (media library) */
    public function getCoverUrlAttribute(): ?string
    {
        return $this->imageUrl('cover');
    }

    /** كل صور العقار: الغلاف أولاً ثم المعرض */
    public function getGalleryUrlsAttribute(): array
    {
        $conv = self::WEB_CONVERSION;
        $url = fn ($m) => $m->hasGeneratedConversion($conv) ? $m->getUrl($conv) : $m->getUrl();

        return $this->getMedia('cover')->merge($this->getMedia('gallery'))->map($url)->values()->all();
    }

    /** صورة الفيديو من يوتيوب — أدقّ من صورة غلاف العقار في قسم الفيديوهات */
    public function getVideoThumbAttribute(): ?string
    {
        return $this->video_id ? "https://img.youtube.com/vi/{$this->video_id}/hqdefault.jpg" : null;
    }

    /**
     * «مبنى: برج السالمية · المالك: سالم» — يُعرض بجانب الرقم المرجعي أينما ظهر العقار في لوحة التحكم.
     * داخلي فقط: لا يُستخدم في الموقع ولا في رسائل العملاء (حمّل العلاقة owner مسبقاً في القوائم).
     * بدون «عرض مالك العقار» يُكتفى بالمبنى.
     */
    public function buildingLabel(): ?string
    {
        $parts = array_filter([
            filled($this->building_name) ? 'مبنى: '.$this->building_name : null,
            self::ownerVisible() && filled($this->owner?->name) ? 'المالك: '.$this->owner->name : null,
        ]);

        return $parts ? implode(' · ', $parts) : null;
    }

    /** «12 — مبنى: برج السالمية · المالك: سالم» (نص عادي للقوائم والبحث) */
    public function codeLabel(): string
    {
        return trim(($this->reference_code ?: '#'.$this->id).($this->buildingLabel() ? ' — '.$this->buildingLabel() : ''));
    }

    // ===== حارس العقار (اسم + رقم خاصان بالعقار) =====

    public function hasGuard(): bool
    {
        return filled($this->guard_phone);
    }

    public function getGuardFullPhoneAttribute(): string
    {
        return PhoneNumber::format($this->guard_phone_code, $this->guard_phone);
    }

    public function getGuardWhatsappNumberAttribute(): string
    {
        return PhoneNumber::digits($this->guard_phone_code, $this->guard_phone);
    }

    /** «حارس العقار · أبو خالد» */
    public function guardLabel(): string
    {
        return collect(['حارس العقار', $this->guard_name])->filter()->implode(' · ');
    }

    public static function isGuardRole(?string $role): bool
    {
        return in_array(trim((string) $role), self::GUARD_ROLES, true);
    }

    public function isSold(): bool
    {
        return $this->status?->key === 'sold';
    }

    /**
     * شارة الموقع العام: «مباع» — لا تظهر إلا عندما يكون الإعداد العام مفعّلاً.
     *
     * @return array{key:string, ar:string, en:string}|null
     */
    public function publicBadge(): ?array
    {
        if (! SiteFlags::busyBadgeEnabled()) {
            return null;
        }

        return $this->isSold() ? ['key' => 'sold', 'ar' => 'مباع', 'en' => 'Sold'] : null;
    }

    /** العقارات التي لها فيديو يوتيوب صالح */
    public function scopeWithVideo($query)
    {
        // ملاحظة أوراكل: النص الفارغ = NULL، لذا whereNotNull وحده يكفي
        return $query->whereNotNull('video_url');
    }

    // ===== Scopes =====

    /** ما يظهر على الموقع العام: كل العقارات عدا «قيد التدقيق» و«قيد الإنتظار» */
    public function scopeOnSite($query)
    {
        return $query->whereDoesntHave('status', fn ($s) => $s->whereIn('key', PropertyStatus::HIDDEN_FROM_SITE));
    }

    public function isOnSite(): bool
    {
        return ! in_array($this->status?->key, PropertyStatus::HIDDEN_FROM_SITE, true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    /** العقارات التي يحق للمستخدم تعديلها: الكل مع «تعديل كل العقارات»، وإلا المسجّلة باسمه كمندوب مبيعات */
    public function scopeManageableBy($query, User $user)
    {
        return $user->can('properties.edit_all') ? $query : $query->where('agent_id', $user->id);
    }

    // ===== الصلاحيات =====

    /** هل يحق للمستخدم تعديل هذا العقار بعينه (فوق صلاحية الفعل نفسه: تعديل/أرشفة) */
    public function managedBy(?User $user): bool
    {
        return $user !== null && ($user->can('properties.edit_all')
            || ($this->agent_id !== null && (int) $this->agent_id === (int) $user->id));
    }

    /** يُعرض اسم المالك للمستخدم الحالي؟ (بلا مستخدم — مهام النظام والطوابير — يُعرض) */
    public static function ownerVisible(): bool
    {
        $user = auth()->user();

        return ! $user || $user->can('properties.view_owner');
    }
}
