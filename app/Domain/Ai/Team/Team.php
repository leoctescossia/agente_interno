<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use Illuminate\Support\Collection;

/** Uma equipe: o supervisor, os agentes de atendimento dele e o gerente acima (se houver). */
final readonly class Team
{
    /** @param Collection<string, Agent> $agents por id */
    public function __construct(public Agent $supervisor, public ?Agent $manager, public Collection $agents) {}

    public function id(): string
    {
        return $this->supervisor->id;
    }

    public function name(): string
    {
        return 'Equipe '.$this->supervisor->name;
    }

    /** O gerente conduz o fechamento do dia e a semanal; sem gerente, o próprio supervisor. */
    public function lead(string $kind): Agent
    {
        return in_array($kind, [Models\TeamMeeting::DAY_REVIEW, Models\TeamMeeting::WEEKLY], true) ? ($this->manager ?? $this->supervisor) : $this->supervisor;
    }

    /** @return list<string> */
    public function participants(string $kind): array
    {
        return array_values(array_unique([$this->lead($kind)->id, $this->supervisor->id, ...array_map(strval(...), $this->agents->keys()->all())]));
    }
}
