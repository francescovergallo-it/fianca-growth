<?php

namespace App\Services\Grants\Documents;

use App\Enums\ClientNotice;
use Illuminate\Http\Request;

/**
 * La conferma di un'anteprima: quale, e come avvisare i clienti.
 */
final readonly class DocumentChangeApproval
{
    public function __construct(public string $token, public ClientNotice $notice = ClientNotice::None) {}

    public static function fromRequest(Request $request): ?self
    {
        $token = $request->input('documents_token');

        return is_string($token) && $token !== ''
            ? new self($token, ClientNotice::tryFrom($request->string('documents_notice')->toString()) ?? ClientNotice::None)
            : null;
    }
}
