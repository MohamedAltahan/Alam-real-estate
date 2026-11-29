<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\ClientStage;
use App\Models\ClientViewing;
use App\Services\ClientService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * تصحيح لمرة واحدة للبيانات المسجّلة قبل ربط الحالة بالمعاينات:
 * - «ربح» بلا معاينة «ربح»: عقار واحد في المعاينات (أو عقار واحد «مهتم») ⇒ «ربح» والباقي «غير مهتم»، وغير ذلك يُعرض للاختيار يدوياً.
 * - «خسارة»: كل المعاينات «غير مهتم».
 * - عميل له معاينات وحالته قبل «معاينة العقار» ⇒ ينتقل إليها.
 * بدون --apply يعرض ما سيتغيّر فقط. كل تعديل يُسجَّل في سجل العميل.
 */
class SyncClientStageViewings extends Command
{
    protected $signature = 'clients:sync-stage-viewings {--apply : تنفيذ التعديلات (بدونه عرض فقط)}';

    protected $description = 'ربط حالة الطلب بنتائج المعاينات للعملاء المسجّلين سابقاً';

    public function handle(ClientService $clients): int
    {
        $apply = (bool) $this->option('apply');
        $won = ClientStage::where('key', ClientStage::KEY_WON)->first();
        $lost = ClientStage::where('key', ClientStage::KEY_LOST)->first();

        $changes = [];
        $manual = [];

        Client::query()
            ->whereHas('viewings')
            ->with(['stage', 'viewings.property:id,reference_code'])
            ->chunkById(200, function (Collection $chunk) use ($clients, $apply, $won, $lost, &$changes, &$manual) {
                foreach ($chunk as $client) {
                    /** @var Client $client */
                    $viewings = $client->viewings;
                    $key = $client->stage?->key;

                    if ($won && $key === ClientStage::KEY_WON) {
                        if ($viewings->contains('outcome', ClientViewing::OUTCOME_WON)) {
                            continue;
                        }

                        $propertyId = $this->wonPropertyFor($viewings);

                        if (! $propertyId) {
                            $manual[] = [$client->id, $client->name, $this->references($viewings)];

                            continue;
                        }

                        $reference = $viewings->firstWhere('property_id', $propertyId)?->property?->reference_code ?? $propertyId;
                        $changes[] = [$client->id, $client->name, 'ربح', "العقار {$reference} «ربح» والباقي «غير مهتم»"];

                        if ($apply) {
                            DB::transaction(fn () => $clients->applyStageOutcomes($client, $won, $propertyId));
                        }

                        continue;
                    }

                    if ($lost && $key === ClientStage::KEY_LOST) {
                        if ($viewings->every(fn (ClientViewing $v) => $v->outcome === ClientViewing::OUTCOME_NOT_INTERESTED)) {
                            continue;
                        }

                        $changes[] = [$client->id, $client->name, 'خسارة', 'كل المعاينات «غير مهتم»'];

                        if ($apply) {
                            DB::transaction(fn () => $clients->applyStageOutcomes($client, $lost));
                        }

                        continue;
                    }

                    $target = $clients->viewingStageAfter($client->stage_id);

                    if ($target) {
                        $changes[] = [$client->id, $client->name, $client->stage?->name ?? '—', 'الحالة ⇒ '.$target->name];

                        if ($apply) {
                            $clients->advanceToViewing($client);
                        }
                    }
                }
            });

        if ($changes) {
            $this->table(['#', 'العميل', 'الحالة', 'التعديل'], $changes);
        }

        if ($manual) {
            $this->warn('عملاء «ربح» بأكثر من عقار — اختر عقار الربح يدوياً من قائمة الحالة في صفحة العميل:');
            $this->table(['#', 'العميل', 'العقارات'], $manual);
        }

        $count = count($changes);
        $this->info($apply
            ? "تم تعديل {$count} عميل."
            : "سيتم تعديل {$count} عميل — أعد التشغيل مع --apply للتنفيذ.");

        return self::SUCCESS;
    }

    /** عقار الربح المؤكد: العقار الوحيد في المعاينات، أو العقار الوحيد بنتيجة «مهتم» */
    private function wonPropertyFor(Collection $viewings): ?int
    {
        $all = $viewings->map(fn (ClientViewing $v) => (int) $v->property_id)->unique();

        if ($all->count() === 1) {
            return $all->first();
        }

        $interested = $viewings->where('outcome', ClientViewing::OUTCOME_INTERESTED)
            ->map(fn (ClientViewing $v) => (int) $v->property_id)->unique();

        return $interested->count() === 1 ? $interested->first() : null;
    }

    private function references(Collection $viewings): string
    {
        return $viewings->map(fn (ClientViewing $v) => $v->property?->reference_code ?? $v->property_id)->unique()->implode('، ');
    }
}
