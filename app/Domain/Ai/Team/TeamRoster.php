<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;

/** Monta as equipes do tenant a partir da configuração publicada de supervisores e gerentes. */
final class TeamRoster
{
    /** @return list<Team> em ordem alfabética do supervisor (a ordem em que se reúnem) */
    public function teams(): array
    {
        $agents = Agent::query()->active()->whereNotNull('published_version_id')->with(['publishedVersion', 'model'])->orderBy('name')->get()->keyBy('id');
        $settings = $agents->where('kind', Agent::KIND_SUPERVISION)->map(fn (Agent $a) => Agent::supervisionSettings($a->publishedVersion->settings ?? []));

        $managerOf = [];
        foreach ($settings as $id => $s) {
            foreach ($s['nivel'] === Agent::LEVEL_MANAGER ? $s['supervisiona'] : [] as $supervisorId) {
                $managerOf[$supervisorId] ??= $id;
            }
        }

        $teams = [];
        foreach ($settings as $id => $s) {
            if ($s['nivel'] === Agent::LEVEL_SUPERVISOR) {
                $teams[] = new Team($agents[$id], isset($managerOf[$id]) ? $agents[$managerOf[$id]] : null,
                    $agents->where('kind', Agent::KIND_SERVICE)->only($s['supervisiona'])->keyBy('id'));
            }
        }

        return $teams;
    }

    public function find(string $supervisorId): ?Team
    {
        foreach ($this->teams() as $team) {
            if ($team->id() === $supervisorId) {
                return $team;
            }
        }

        return null;
    }
}
