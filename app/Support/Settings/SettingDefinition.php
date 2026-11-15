<?php

namespace App\Support\Settings;

/**
 * Definizione di una singola impostazione modificabile dall'interfaccia.
 *
 * È la fonte unica: da qui derivano le regole di validazione, il tipo di
 * campo nel form, il mascheramento dei segreti e il punto di configurazione
 * su cui il valore viene applicato a runtime. Aggiungere un'impostazione
 * significa aggiungere una riga al registro, non toccare controller o Vue.
 */
class SettingDefinition
{
    /**
     * @param  string  $key  Chiave in app_settings (es. 'mail.host').
     * @param  string  $group  Gruppo di appartenenza (vedi SettingsRegistry::groups()).
     * @param  string  $label  Etichetta mostrata nel form.
     * @param  string  $type  text | password | email | number | boolean | select | textarea
     * @param  array<int, string>  $rules  Regole di validazione Laravel.
     * @param  array<string, string>  $options  Opzioni per i campi select (valore => etichetta).
     * @param  string|null  $configPath  Percorso di configurazione su cui applicare il valore a runtime.
     * @param  string|null  $help  Testo di aiuto mostrato sotto il campo.
     * @param  string|null  $placeholder  Segnaposto del campo.
     * @param  bool  $secret  Se true il valore viene cifrato e mai restituito in chiaro.
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $label,
        public string $type = 'text',
        public array $rules = ['nullable', 'string', 'max:255'],
        public array $options = [],
        public ?string $configPath = null,
        public ?string $help = null,
        public ?string $placeholder = null,
        public bool $secret = false,
    ) {}

    /**
     * Valore attualmente in vigore nella configurazione (quindi .env o
     * default del file config), usato come riserva quando l'impostazione
     * non è stata salvata a database.
     */
    public function configValue(): mixed
    {
        return $this->configPath === null ? null : config($this->configPath);
    }

    public function isBoolean(): bool
    {
        return $this->type === 'boolean';
    }

    public function isNumber(): bool
    {
        return $this->type === 'number';
    }

    /**
     * Rappresentazione per il frontend: mai il valore segreto, solo il tipo
     * di campo e i metadati necessari a disegnarlo.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'group' => $this->group,
            'label' => $this->label,
            'type' => $this->type,
            'secret' => $this->secret,
            'options' => $this->options,
            'help' => $this->help,
            'placeholder' => $this->placeholder,
        ];
    }
}
