<?php

namespace App\Enums;

/**
 * Ciclo di vita di un'opportunità.
 *
 *   proposta_sistema → approvata_staff | scartata
 *   approvata_staff  → inviata_cliente | scartata
 *   inviata_cliente  → accettata | rifiutata
 *
 * **Il cliente vede solo da `inviata_cliente` in poi, e nessun invio è
 * automatico.** Un bando proposto male costa credibilità, e il matcher lavora
 * su punteggi, non su certezze: fra il punteggio e il cliente ci va sempre una
 * persona che ha letto il bando.
 */
enum OpportunityStatus: string
{
    case PropostaSistema = 'proposta_sistema';
    case ApprovataStaff = 'approvata_staff';
    case Scartata = 'scartata';
    case InviataCliente = 'inviata_cliente';
    case Accettata = 'accettata';
    case Rifiutata = 'rifiutata';

    public function label(): string
    {
        return match ($this) {
            self::PropostaSistema => 'Proposta dal sistema',
            self::ApprovataStaff => 'Approvata dallo studio',
            self::Scartata => 'Scartata',
            self::InviataCliente => 'Inviata al cliente',
            self::Accettata => 'Accettata dal cliente',
            self::Rifiutata => 'Rifiutata dal cliente',
        };
    }

    /**
     * Visibile al cliente.
     *
     * `approvata_staff` NON lo è: è approvata internamente ma non ancora
     * comunicata, e mostrarla sarebbe un invio automatico mascherato.
     */
    public function isVisibleToClient(): bool
    {
        return in_array($this, [
            self::InviataCliente,
            self::Accettata,
            self::Rifiutata,
        ], true);
    }

    /**
     * Stati raggiungibili.
     *
     * @return array<int, self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::PropostaSistema => [self::ApprovataStaff, self::Scartata],
            self::ApprovataStaff => [self::InviataCliente, self::Scartata],
            self::InviataCliente => [self::Accettata, self::Rifiutata],
            // Un'opportunità rifiutata può essere riproposta più avanti: i
            // bisogni dell'azienda cambiano.
            self::Rifiutata => [self::ApprovataStaff],
            self::Scartata => [self::ApprovataStaff],
            self::Accettata => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedNext(), true);
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PropostaSistema => 'bg-gray-100 text-gray-700 ring-gray-200',
            self::ApprovataStaff => 'bg-sky-50 text-sky-700 ring-sky-200',
            self::InviataCliente => 'bg-indigo-50 text-indigo-700 ring-indigo-200',
            self::Accettata => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            self::Rifiutata, self::Scartata => 'bg-rose-50 text-rose-700 ring-rose-200',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
