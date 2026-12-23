<?php

namespace Tests\Feature\Drive;

use App\Services\Drive\GoogleDriveContext;
use App\Services\Drive\GoogleDriveUploader;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use Tests\TestCase;

/**
 * Il dialogo con Google per una copia, con risposte già scritte: la rete non
 * viene mai toccata.
 */
class DriveUploadOnceTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    private function uploader(Response ...$responses): GoogleDriveUploader
    {
        config(['services.google_drive.shared_drive_id' => 'drive-1']);
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $client = new GoogleClient;
        $client->setHttpClient(new Client(['handler' => $stack]));

        return new class(app(GoogleDriveContext::class), new Drive($client)) extends GoogleDriveUploader
        {
            public function __construct(GoogleDriveContext $context, private readonly Drive $fake)
            {
                parent::__construct($context);
            }

            protected function buildDriveClient(string $scope = Drive::DRIVE_FILE): Drive
            {
                return $this->fake;
            }
        };
    }

    private function reply(array $body, array $headers = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', ...$headers], (string) json_encode($body));
    }

    public function test_un_file_gia_caricato_si_ritrova_e_non_si_ricarica(): void
    {
        $id = $this->uploader($this->reply(['files' => [['id' => 'gia-la']]]))
            ->uploadOnce('cartella', 'a.pdf', 'contenuto', 'application/pdf');

        $this->assertSame('gia-la', $id);
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString(hash('sha256', 'contenuto'), urldecode((string) $this->sent[0]['request']->getUri()));
    }

    public function test_un_file_nuovo_porta_la_sua_impronta(): void
    {
        $id = $this->uploader($this->reply(['files' => []]), $this->reply(['id' => 'nuovo']))
            ->uploadOnce('cartella', 'a.pdf', 'contenuto', 'application/pdf');

        $this->assertSame('nuovo', $id);
        $body = (string) $this->sent[1]['request']->getBody();
        $this->assertStringContainsString(hash('sha256', 'contenuto'), $body);
        $this->assertStringContainsString('cartella', $body);
    }

    public function test_un_file_grande_si_manda_a_pezzi(): void
    {
        $id = $this->uploader(
            $this->reply(['files' => []]),
            new Response(200, ['Location' => 'https://upload.test/sessione']),
            new Response(308, ['Range' => 'bytes=0-5242879']),
            $this->reply(['id' => 'grande']),
        )->uploadOnce('cartella', 'a.pdf', str_repeat('x', 6 * 1024 * 1024), 'application/pdf');

        $this->assertSame('grande', $id);
        $this->assertCount(4, $this->sent);
    }

    public function test_un_rifiuto_di_google_diventa_un_motivo_leggibile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Accesso negato');

        $this->uploader(new Response(403, [], '{"error":{"message":"no"}}'))
            ->uploadOnce('cartella', 'a.pdf', 'contenuto', 'application/pdf');
    }
}
