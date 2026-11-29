<?php

use App\Models\PageSection;
use Illuminate\Database\Migrations\Migration;

/**
 * بانر «عروض مميزة» صار سلايدر: صورة الخلفية الحالية (إن وُجدت) تصبح أول صورة فيه.
 * لا يُحذف أي ملف — فقط يتغيّر اسم مجموعة الصورة ويُضاف بندها في المحتوى.
 */
return new class extends Migration
{
    private const COLLECTION = 'slide-legacy';

    public function up(): void
    {
        PageSection::where('key', 'featured')->get()->each(function (PageSection $section) {
            $moved = $section->media()->where('collection_name', 'background')
                ->update(['collection_name' => self::COLLECTION]);

            if (! $moved) {
                return;
            }

            foreach ($section->getTranslatedLocales('content') as $locale) {
                $content = $section->getTranslation('content', $locale, false) ?: [];

                if (empty($content['slides'])) {
                    $content['slides'] = [['collection' => self::COLLECTION, 'link' => null]];
                    $section->setTranslation('content', $locale, $content);
                }
            }

            $section->save();
        });
    }

    public function down(): void
    {
        PageSection::where('key', 'featured')->get()->each(function (PageSection $section) {
            $section->media()->where('collection_name', self::COLLECTION)
                ->update(['collection_name' => 'background']);

            foreach ($section->getTranslatedLocales('content') as $locale) {
                $content = $section->getTranslation('content', $locale, false) ?: [];

                if (isset($content['slides'])) {
                    $content['slides'] = array_values(array_filter(
                        (array) $content['slides'],
                        fn ($slide) => ($slide['collection'] ?? null) !== self::COLLECTION
                    ));
                    $section->setTranslation('content', $locale, $content);
                }
            }

            $section->save();
        });
    }
};
