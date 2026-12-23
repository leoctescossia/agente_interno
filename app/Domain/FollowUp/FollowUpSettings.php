<?php

namespace App\Domain\FollowUp;

use Illuminate\Support\Carbon;

/** Configuração do follow-up de uma equipe (coluna `follow_up` do webhook). Desligado por padrão. */
final readonly class FollowUpSettings
{
    /** Cinco contatos em quinze dias, contados da última mensagem do cliente. */
    public const DEFAULT_DAYS = [1, 3, 6, 10, 15];

    /** Etapas de quem não é mais lead. */
    public const DEFAULT_SKIP = ['concluido', 'encerrado', 'grupo_a'];

    /**
     * @param  list<int>  $days
     * @param  list<string>  $skipStages
     * @param  list<string>  $templates  modelo aprovado na Meta para cada contato (vazio = só dentro das 24 h)
     */
    private function __construct(
        public bool $enabled,
        public ?string $agentId,
        public array $days,
        public int $startHour,
        public int $endHour,
        public array $skipStages,
        public string $offer,
        public array $templates,
        public string $templateLanguage,
        public bool $templateVariable,
        public int $lookbackDays,
    ) {}

    /** @param array<string, mixed>|null $data */
    public static function from(?array $data): self
    {
        $days = array_values(array_map(intval(...), (array) ($data['days'] ?? self::DEFAULT_DAYS)));

        return new self(
            (bool) ($data['enabled'] ?? false),
            isset($data['agent_id']) ? (string) $data['agent_id'] : null,
            $days !== [] ? $days : self::DEFAULT_DAYS,
            (int) ($data['start_hour'] ?? 9),
            (int) ($data['end_hour'] ?? 18),
            array_values(array_map(strval(...), (array) ($data['skip_stages'] ?? self::DEFAULT_SKIP))),
            (string) ($data['offer'] ?? ''),
            array_values(array_map(strval(...), (array) ($data['templates'] ?? []))),
            (string) ($data['template_language'] ?? 'pt_BR'),
            (bool) ($data['template_variable'] ?? false),
            (int) ($data['lookback_days'] ?? 15),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['enabled' => $this->enabled, 'agent_id' => $this->agentId, 'days' => $this->days, 'start_hour' => $this->startHour, 'end_hour' => $this->endHour,
            'skip_stages' => $this->skipStages, 'offer' => $this->offer, 'templates' => $this->templates, 'template_language' => $this->templateLanguage,
            'template_variable' => $this->templateVariable, 'lookback_days' => $this->lookbackDays];
    }

    /** Horário comercial, de segunda a sábado, no fuso de quem recebe. */
    public function isOpen(Carbon $now): bool
    {
        $local = $now->copy()->setTimezone((string) config('ane.follow_up.timezone'));

        return ! $local->isSunday() && $local->hour >= $this->startHour && $local->hour < $this->endHour;
    }

    /** Quando vence o contato de número `$step` (0 = primeiro): conta do último contato de qualquer um dos lados. */
    public function dueAt(int $step, Carbon $lastInbound, ?Carbon $lastContact): Carbon
    {
        $gap = $step === 0 ? $this->days[0] : max(1, ($this->days[$step] ?? 0) - ($this->days[$step - 1] ?? 0));
        $from = $lastContact !== null && $lastContact->gt($lastInbound) ? $lastContact : $lastInbound;

        return $from->copy()->addDays($gap);
    }
}
