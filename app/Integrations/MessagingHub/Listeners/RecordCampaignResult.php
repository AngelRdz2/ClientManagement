<?php

namespace App\Integrations\MessagingHub\Listeners;

use App\MessagingHub\Events\MessageStatusChanged;
use App\Services\Messaging\CampaignService;

/** Actualiza el destinatario y los contadores de la campaña a la que pertenece el mensaje. */
class RecordCampaignResult
{
    public function __construct(private CampaignService $campaigns) {}

    public function handle(MessageStatusChanged $event): void
    {
        if ($event->message->campaign_id) {
            $this->campaigns->recordResult($event->message);
        }
    }
}
