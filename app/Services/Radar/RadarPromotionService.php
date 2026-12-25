<?php

namespace App\Services\Radar;

use App\Enums\AuditAction;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use App\Enums\NeedCategory;
use App\Models\GrantProgram;
use App\Models\RadarFollow;
use App\Models\RadarItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\GrantCatalogueService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Da voce del radar a bozza di bando nel catalogo, e lo scarto.
 *
 * La bozza nasce come ogni bando: `da_validare` (GrantCatalogueService), e
 * in più **spenta** (`is_active = false`). Spenta perché il matcher abbina ai
 * clienti solo i bandi attivi: un avviso letto da una pagina web, con date e
 * importi estratti da un'espressione regolare o da un modello, non deve
 * arrivare in un'opportunità prima che qualcuno l'abbia letto sull'Avviso.
 * Si accende dalla scheda del bando.
 */
class RadarPromotionService
{
    /**
     * I temi del radar nelle categorie di bisogno dei clienti: è la
     * coincidenza delle chiavi che fa funzionare l'abbinamento (NeedCategory).
     */
    public const THEME_TO_NEEDS = [
        'impianti-macchinari' => [NeedCategory::Macchinari],
        'industria-40-50' => [NeedCategory::Macchinari, NeedCategory::Digitalizzazione],
        'digitale' => [NeedCategory::Digitalizzazione],
        'ai' => [NeedCategory::Digitalizzazione, NeedCategory::Innovazione],
        'cybersecurity' => [NeedCategory::Cybersecurity],
        'internazionalizz' => [NeedCategory::Internazionalizzazione],
        'energia' => [NeedCategory::EfficienzaEnergetica],
        'ambiente-esg' => [NeedCategory::EconomiaCircolare, NeedCategory::Certificazioni],
        'rs-innovazione' => [NeedCategory::Innovazione],
        'formazione-lavoro' => [NeedCategory::Formazione, NeedCategory::Assunzioni],
    ];

    public function __construct(
        private readonly GrantCatalogueService $catalogue,
        private readonly AuditLogger $audit,
    ) {}

    public function promote(RadarItem $item, User $actor, bool $confirmDuplicate = false): GrantProgram
    {
        if ($item->cataloguedProgram()->exists()) {
            throw new RuntimeException('Questa voce è già nel catalogo.');
        }

        return DB::transaction(function () use ($item, $actor, $confirmDuplicate): GrantProgram {
            $program = $this->catalogue->create(
                ['radar_item_id' => $item->id] + $this->draft($item),
                $actor,
                $confirmDuplicate
            );

            $item->forceFill([
                'status' => RadarItem::STATUS_PROMOTED,
                'grant_program_id' => $program->id,
                'reviewed_by' => $actor->id,
                'reviewed_at' => Carbon::now(),
                'discard_reason' => null,
            ])->save();

            $this->audit->log(
                action: AuditAction::RadarItemPromoted,
                subject: $program,
                meta: ['radar_item_id' => $item->id, 'source' => $item->source_key, 'url' => $item->url],
                actor: $actor,
            );

            return $program;
        });
    }

    public function discard(RadarItem $item, User $actor, ?string $reason = null): void
    {
        if ($item->cataloguedProgram()->exists()) {
            throw new RuntimeException('Questa voce è già nel catalogo: il bando si gestisce dalla sua scheda.');
        }

        $item->forceFill([
            'status' => RadarItem::STATUS_DISCARDED,
            'discard_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            'reviewed_by' => $actor->id,
            'reviewed_at' => Carbon::now(),
        ])->save();

        $this->audit->log(
            action: AuditAction::RadarItemDiscarded,
            subject: $item,
            meta: ['title' => $item->title, 'reason' => $item->discard_reason],
            actor: $actor,
        );

        $this->mark($item, RadarFollow::DISCARDED, $item->discard_reason, $actor);
    }

    /**
     * «Segui»: conserva l'avviso per la riunione. È solo un segno: non crea il
     * bando, né cartelle, né scarica file.
     */
    public function follow(RadarItem $item, string $stage, ?string $note, User $actor): void
    {
        if ($item->cataloguedProgram()->exists()) {
            throw new RuntimeException('Questa voce è già nel catalogo: il bando si gestisce dalla sua scheda.');
        }

        if ($item->status === RadarItem::STATUS_DISCARDED) {
            $this->restore($item, $actor);
        }

        $this->mark($item, $stage, $note, $actor);
    }

    public function unfollow(RadarItem $item): void
    {
        $item->follow()->delete();
    }

    private function mark(RadarItem $item, string $stage, ?string $note, User $actor): void
    {
        RadarFollow::query()->updateOrCreate(
            ['radar_item_id' => $item->id],
            ['stage' => $stage, 'note' => filled($note) ? trim((string) $note) : null, 'decided_by' => $actor->id],
        );
    }

    /**
     * Rimette in coda una voce scartata per errore.
     */
    public function restore(RadarItem $item, User $actor): void
    {
        if ($item->status !== RadarItem::STATUS_DISCARDED) {
            throw new RuntimeException('Si rimette in coda solo una voce scartata.');
        }

        $item->forceFill([
            'status' => RadarItem::STATUS_SEEN,
            'discard_reason' => null,
            'reviewed_by' => $actor->id,
            'reviewed_at' => Carbon::now(),
        ])->save();

        $item->follow()->where('stage', RadarFollow::DISCARDED)->delete();
    }

    public function markSeen(RadarItem $item): void
    {
        if (in_array($item->status, [RadarItem::STATUS_NEW, RadarItem::STATUS_UPDATED], true)) {
            $item->forceFill(['status' => RadarItem::STATUS_SEEN])->save();
        }
    }

    /**
     * I dati della bozza.
     *
     * Dalla scheda del modello si prende solo quello che serve a
     * riconoscere il bando (ente, oggetto, territorio, date); importi,
     * intensità e spese restano nelle note, da riportare a mano leggendo
     * l'Avviso. Il catalogo regge abbinamenti e rendicontazione: un
     * massimale sbagliato lì costa più di un campo vuoto.
     *
     * @return array<string, mixed>
     */
    public function draft(RadarItem $item): array
    {
        $sheet = is_array($item->sheet) && ! isset($item->sheet['errore']) ? $item->sheet : [];

        $opens = $this->isoDate($sheet['apertura'] ?? null);
        $closes = $item->deadline_on?->toDateString() ?? $this->isoDate($sheet['scadenza'] ?? null);

        $needs = [];
        foreach ((array) $item->themes as $theme) {
            foreach (self::THEME_TO_NEEDS[$theme] ?? [] as $need) {
                $needs[$need->value] = true;
            }
        }

        return [
            'name' => mb_substr($item->title, 0, 255),
            'funding_entity' => $this->text($sheet['ente_erogatore'] ?? null) ?? $item->source_name,
            'territory' => $this->text($sheet['territorio'] ?? null),
            'description' => $this->text($sheet['oggetto'] ?? null) ?? $item->summary,
            'official_url' => mb_substr($item->url, 0, 2048),
            'window_opens_at' => $opens,
            'window_closes_at' => $closes,
            'deadline_type' => match (true) {
                $item->deadline_type === GrantDeadlineType::UntilExhausted => GrantDeadlineType::UntilExhausted->value,
                $closes !== null => GrantDeadlineType::Fixed->value,
                default => GrantDeadlineType::Unknown->value,
            },
            'window_source' => mb_substr($item->url, 0, 2048),
            'status' => $this->status($item, $opens)->value,
            'need_categories' => array_keys($needs),
            'is_active' => false,
            'notes' => $this->notes($item, $sheet),
        ];
    }

    private function status(RadarItem $item, ?string $opens): GrantProgramStatus
    {
        $read = $item->programStatus();

        if ($read === GrantProgramStatus::Closed || $read === GrantProgramStatus::Suspended) {
            return $read;
        }

        if ($opens !== null && $opens > Carbon::today()->toDateString()) {
            return GrantProgramStatus::Upcoming;
        }

        // Una scadenza futura fa pensare a uno sportello aperto. Senza nemmeno
        // quella non si sa, e «Aperto» sarebbe un'invenzione.
        return $read ?? ($item->deadline_on !== null || $opens !== null
            ? GrantProgramStatus::Open
            : GrantProgramStatus::ToVerify);
    }

    /**
     * @param  array<string, mixed>  $sheet
     */
    private function notes(RadarItem $item, array $sheet): string
    {
        $lines = [
            'Bozza creata dal radar bandi il '.Carbon::now()->format('d/m/Y').'.',
            'Fonte: '.($item->source_name ?? $item->source_key).' — '.$item->url,
            sprintf('Punteggio radar: %.1f/10. Temi: %s.', $item->score, implode(', ', array_map(
                fn (string $t): string => RadarScoring::THEME_LABELS[$t] ?? $t,
                (array) $item->themes
            )) ?: '—'),
        ];

        if ($item->notice_status !== null) {
            $lines[] = 'Stato letto sulla pagina: '.$item->notice_status.'.';
        }

        if ($sheet !== []) {
            $lines[] = '';
            $lines[] = 'Dalla scheda del modello (confidenza '.($sheet['confidenza'] ?? '?').') — DA VERIFICARE SULL\'AVVISO prima di riportarli nei campi:';

            $fields = [
                'beneficiari' => 'Beneficiari',
                'dimensione_impresa' => 'Dimensione impresa',
                'settori_ammessi' => 'Settori ammessi',
                'dotazione_finanziaria' => 'Dotazione',
                'contributo_min' => 'Contributo minimo',
                'contributo_max' => 'Contributo massimo',
                'intensita_aiuto' => 'Intensità di aiuto',
                'forma_agevolazione' => 'Forma di agevolazione',
                'regime_aiuto' => 'Regime di aiuto',
                'modalita' => 'Modalità',
                'piattaforma_presentazione' => 'Piattaforma',
                'cumulabilita' => 'Cumulabilità',
                'note_operative' => 'Note operative',
            ];

            foreach ($fields as $key => $label) {
                if (($value = $this->text($sheet[$key] ?? null)) !== null) {
                    $lines[] = "- {$label}: {$value}";
                }
            }

            foreach (['spese_ammissibili' => 'Spese ammissibili', 'spese_escluse' => 'Spese escluse', 'documenti_richiesti' => 'Documenti richiesti'] as $key => $label) {
                $list = array_values(array_filter(array_map(fn ($v) => $this->text($v), (array) ($sheet[$key] ?? []))));
                if ($list !== []) {
                    $lines[] = "- {$label}: ".implode('; ', $list);
                }
            }
        }

        return implode("\n", $lines);
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' || strtolower($value) === 'null' ? null : $value;
    }

    private function isoDate(mixed $value): ?string
    {
        $value = $this->text($value);

        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
            ? $value
            : null;
    }
}
