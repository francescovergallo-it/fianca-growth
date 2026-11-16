<?php

namespace App\Http\Resources\ClientArea;

use App\Models\ClientNotification;

/**
 * Una notifica, come la vede il cliente.
 *
 * Esce `title` e `body`, che sono già testo scritto per lui, e non esce
 * `alert_id`: il numero dell'avviso interno a cui è collegata non gli dice
 * niente e indica che esiste una lista di avvisi che non vede.
 *
 * @mixin ClientNotification
 */
class NotificationResource extends ClientAreaResource
{
    /**
     * @return array<string, mixed>
     */
    protected function allowed(): array
    {
        /** @var ClientNotification $notification */
        $notification = $this->resource;

        return [
            'id' => $notification->id,
            'type' => $notification->type->value,
            'icon' => $notification->type->icon(),
            'requires_action' => $notification->type->requiresAction(),
            'title' => $notification->title,
            'body' => $notification->body,
            'url' => $notification->actionUrl(),
            'is_unread' => $notification->isUnread(),
            'created_at' => $notification->created_at->toDateTimeString(),
        ];
    }
}
