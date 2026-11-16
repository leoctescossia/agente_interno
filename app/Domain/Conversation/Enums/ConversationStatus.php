<?php

namespace App\Domain\Conversation\Enums;

enum ConversationStatus: string
{
    case EmAndamento = 'em_andamento';
    case AguardandoCliente = 'aguardando_cliente';
    case Humano = 'humano';
    case Encerrada = 'encerrada';
    case Erro = 'erro';
}
