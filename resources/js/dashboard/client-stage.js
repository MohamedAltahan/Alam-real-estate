/**
 * حالة الطلب في صفحة العميل: «ربح» يفتح ديالوج اختيار العقار من المعاينات،
 * «خسارة» يفتح تأكيد تحويل كل العقارات إلى «غير مهتم»، وأي حالة أخرى تُحفظ فوراً.
 * الإلغاء يعيد القائمة إلى الحالة المحفوظة.
 *
 * الاستخدام: <form x-data="clientStage({ current, won, lost, stages, properties })">
 */
import { withAlpine } from './alpine';

withAlpine((Alpine) => {
    Alpine.data('clientStage', (opts = {}) => ({
        current: String(opts.current ?? ''),
        selected: String(opts.current ?? ''),
        stages: opts.stages ?? [],           // [{ id, name, key, color }]
        properties: opts.properties ?? [],   // [{ id, reference, title, cover, meta }]
        wonProperty: '',
        dialog: null,                        // 'won' | 'lost' | null

        get stage() {
            return this.stages.find((s) => s.id === this.selected) ?? null;
        },

        get color() {
            return this.stage?.color ?? '#6B7280';
        },

        change() {
            const key = this.stage?.key;
            this.wonProperty = '';

            // بلا معاينات لا يوجد ما يُختار أو يُحوَّل — تُحفظ الحالة مباشرة
            if (this.properties.length && (key === opts.won || key === opts.lost)) {
                this.dialog = key === opts.won ? 'won' : 'lost';

                return;
            }

            this.submit();
        },

        cancel() {
            this.dialog = null;
            this.selected = this.current;
        },

        submit() {
            this.$nextTick(() => this.$refs.form.requestSubmit());
        },
    }));

    /**
     * اختيار الحالة داخل فورم العميل وتسجيل التواصل — نفس قواعد قائمة الحالة:
     * التغيير إلى «ربح» يُظهر اختيار العقار من المعاينات، و«خسارة» تنبيهاً بأن كلها ستصبح «غير مهتم».
     * العقارات ثابتة (تسجيل التواصل) أو تأتي من أسطر المعاينات في الفورم عبر حدث viewing-rows.
     *
     * الاستخدام: <section x-data="stagePicker({ current, selected, keys, won, lost, properties?, wonProperty? })"
     *                     @viewing-rows="setRows($event.detail)">
     */
    Alpine.data('stagePicker', (opts = {}) => ({
        current: String(opts.current ?? ''),
        stageId: String(opts.selected ?? opts.current ?? ''),
        keys: opts.keys ?? {},               // { stageId: key }
        properties: opts.properties ?? [],   // [{ id, label }]
        wonProperty: String(opts.wonProperty ?? ''),

        init() {
            this.autoPick();
        },

        get key() {
            return this.keys[this.stageId] ?? null;
        },

        get changed() {
            return this.stageId !== '' && this.stageId !== this.current;
        },

        get pickingWon() {
            return this.changed && this.key === opts.won && this.properties.length > 0;
        },

        get warningLost() {
            return this.changed && this.key === opts.lost && this.properties.length > 0;
        },

        setRows(rows) {
            const seen = new Map();

            (rows ?? []).forEach((row) => {
                const id = String(row.property_id ?? '');

                if (id && ! seen.has(id)) {
                    seen.set(id, { id, label: row.property_label || id });
                }
            });

            this.properties = [...seen.values()];

            if (this.wonProperty && ! seen.has(this.wonProperty)) {
                this.wonProperty = '';
            }

            this.autoPick();
        },

        // عقار واحد فقط ⇒ هو عقار الربح
        autoPick() {
            if (! this.wonProperty && this.properties.length === 1) {
                this.wonProperty = this.properties[0].id;
            }
        },
    }));
});
