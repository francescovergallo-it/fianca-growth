<?php

namespace Tests\Unit\Support;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

/**
 * Una regola senza traduzione fa leggere all'utente una frase in inglese: qui
 * si confrontano le chiavi di Laravel con le nostre.
 */
class ValidationTranslationsTest extends TestCase
{
    public function test_every_laravel_validation_message_exists_in_italian(): void
    {
        $english = $this->messages('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
        $italian = $this->messages('lang/it/validation.php');

        $this->assertNotEmpty($english);
        $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($italian))), 'Messaggi senza traduzione in lang/it/validation.php.');
        $this->assertSame([], array_values(array_diff(array_keys($italian), array_keys($english))), 'Chiavi che Laravel non conosce: probabile errore di battitura.');

        foreach ($english as $key => $line) {
            $this->assertNotSame('', trim($italian[$key]), "Il messaggio «{$key}» è vuoto.");
            $this->assertNotSame($line, $italian[$key], "Il messaggio «{$key}» è rimasto in inglese.");
            // Un segnaposto scritto male resterebbe nella frase così com'è.
            $this->assertSame($this->placeholders($line), $this->placeholders($italian[$key]), "Segnaposto diversi in «{$key}».");
        }
    }

    /**
     * @return array<string, string>
     */
    private function messages(string $path): array
    {
        $lines = require dirname(__DIR__, 3).'/'.$path;

        return Arr::dot(Arr::except($lines, ['custom', 'attributes', 'values']));
    }

    /**
     * @return list<string>
     */
    private function placeholders(string $line): array
    {
        preg_match_all('/:[a-z]+/', $line, $matches);

        $placeholders = array_unique($matches[0]);
        sort($placeholders);

        return $placeholders;
    }
}
