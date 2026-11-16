<?php

namespace App\Domain\Conversation\Enums;

/** Status de processamento de uma mensagem de ENTRADA. */
enum MessageStatus: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Answered = 'answered';
    case NoReply = 'no_reply';
    case Failed = 'failed';
}
