<?php

namespace App\Domain\Conversation\Turn;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Collection;

final readonly class TurnContext
{
    /**
     * @param  Collection<int, Message>  $messages  mensagens de entrada do turno, em ordem de seq
     */
    public function __construct(
        public Tenant $tenant,
        public Conversation $conversation,
        public Turn $turn,
        public Collection $messages,
    ) {}
}
