<?php

namespace App\Services\Mandates;

use App\Models\Mandate;
use App\Models\User;
use App\Services\Documents\LetterheadService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

/**
 * Il mandato in PDF, sulla stessa carta intestata di tutto il resto.
 *
 * Riusa `LetterheadService`: è la ragione per cui esiste. Il mandato, il piano
 * investimenti e il report di profilazione arrivano allo stesso cliente, e se
 * ognuno disegnasse la propria intestazione prima o poi tre documenti
 * porterebbero tre indirizzi diversi.
 *
 * Gli scaglioni si leggono dal **mandato**, non dal listino: sono la copia
 * congelata alla creazione, e stampare quelli del listino significherebbe far
 * firmare condizioni diverse da quelle salvate.
 */
class MandateExporter
{
    public function __construct(
        private readonly FeeCalculator $fees,
        private readonly LetterheadService $letterhead,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(Mandate $mandate, ?User $actor = null): array
    {
        $mandate->loadMissing(['client:id,company_name,vat_number', 'program:id,name']);

        $intestazione = $this->letterhead->toArray();

        return [
            'mandate' => [
                'code' => $mandate->code,
                'scope' => $mandate->scope,
                'scope_label' => $mandate->scopeLabel(),
                'status_label' => $mandate->statusLabel(),
                'program_name' => $mandate->program->name ?? null,
                'valid_from' => $mandate->valid_from?->format('d/m/Y'),
                'valid_until' => $mandate->valid_until?->format('d/m/Y'),
                'signed_at' => $mandate->signed_at?->format('d/m/Y'),
                'signed_by_name' => $mandate->signed_by_name,
                'conditions_note' => $mandate->conditions_note,
                'success_fee_minimum_formatted' => $mandate->success_fee_minimum > 0
                    ? $this->euro((float) $mandate->success_fee_minimum)
                    : null,
                'brackets' => $this->describeBrackets($mandate),
            ],
            'client' => [
                'company_name' => $mandate->client->company_name ?? '',
                'vat_number' => $mandate->client->vat_number ?? null,
            ],
            'studio' => [
                'name' => $intestazione['name'],
                'admin_name' => $intestazione['admin_name'],
            ],
            'economics' => $this->fees->forMandate($mandate),
            'generatedAt' => Carbon::now()->format('d/m/Y H:i'),
            'generatedBy' => $actor?->name,
        ];
    }

    public function pdf(Mandate $mandate, ?User $actor = null): string
    {
        $chroot = str_replace('\\', '/', (string) realpath(base_path('..')));

        return Pdf::loadView('pdf.mandate', $this->payload($mandate, $actor))
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('chroot', $chroot ?: base_path())
            ->output();
    }

    public function filename(Mandate $mandate): string
    {
        return sprintf('mandato-%s.pdf', mb_strtolower($mandate->code));
    }

    /**
     * Gli scaglioni in parole: «fino a 50.000 €: 5%».
     *
     * @return array<int, string>
     */
    private function describeBrackets(Mandate $mandate): array
    {
        $righe = [];

        foreach ($mandate->brackets ?? [] as $bracket) {
            $da = (float) ($bracket['from'] ?? 0);
            $a = $bracket['to'] ?? null;
            $percentuale = (float) ($bracket['percent'] ?? 0);

            $righe[] = match (true) {
                $a === null && $da <= 0 => sprintf('%s%%', $this->percent($percentuale)),
                $a === null => sprintf('oltre %s: %s%%', $this->euro($da), $this->percent($percentuale)),
                $da <= 0 => sprintf('fino a %s: %s%%', $this->euro((float) $a), $this->percent($percentuale)),
                default => sprintf(
                    'da %s a %s: %s%%',
                    $this->euro($da),
                    $this->euro((float) $a),
                    $this->percent($percentuale)
                ),
            };
        }

        return $righe;
    }

    private function euro(float $value): string
    {
        return number_format($value, 2, ',', '.').' €';
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
