<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Models\Message;

final readonly class IngestResult
{
    public function __construct(public Message $message, public bool $created) {}
}
