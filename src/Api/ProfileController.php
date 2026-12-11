<?php

namespace ErnestDefoe\Renown\Api;

use Carbon\Carbon;
use ErnestDefoe\Renown\Ledger;
use ErnestDefoe\Renown\Prestige;
use ErnestDefoe\Renown\Refusal;
use ErnestDefoe\Renown\XpSources;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /api/renown/users/{id}: the Renown tab. Where the member stands, XP
 * this week, their place on the board, the emblems they've earned and where
 * their XP came from in the last 30 days. Four indexed queries.
 */
class ProfileController extends Handler
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly XpSources $xpSources,
        private readonly Presenter $presenter,
        TranslatorInterface $translator,
    ) {
        parent::__construct($translator);
    }

    protected function respond(ServerRequestInterface $request, User $actor): ResponseInterface
    {
        $user = User::query()->whereVisibleTo($actor)->find((int) self::route($request, 'id'));
        if (! $user) {
            throw new Refusal('renown_not_found', 404);
        }

        $id = (int) $user->id;
        $prestige = (int) $user->getAttribute('renown_prestige');
        $xp = (int) $user->getAttribute('renown_xp');

        $week = (int) $this->db->table(Ledger::TABLE)->where('user_id', $id)->whereNull('revoked_at')->where('created_at', '>=', Carbon::now()->subDays(7))->sum('xp');

        // Counted among the members the viewer can see, like the board itself.
        $position = $user->getAttribute('renown_hidden') || ! $user->getAttribute('renown_lifetime_xp') ? null : 1 + User::query()->whereVisibleTo($actor)
            ->where('renown_hidden', false)
            ->where('renown_lifetime_xp', '>', 0)
            ->where(fn ($q) => $q->where('renown_prestige', '>', $prestige)
                ->orWhere(fn ($q) => $q->where('renown_prestige', $prestige)->where('renown_xp', '>', $xp))
                ->orWhere(fn ($q) => $q->where('renown_prestige', $prestige)->where('renown_xp', $xp)->where('id', '>', $id)))
            ->count();

        $emblems = $this->db->table('renown_prestiges')->where('user_id', $id)->orderBy('tier')->get(['tier', 'reached_at'])
            ->map(fn ($row) => ['tier' => (int) $row->tier, 'reachedAt' => Carbon::parse($row->reached_at)->toIso8601String()])->all();

        $sources = $this->db->table(Ledger::TABLE)->where('user_id', $id)->whereNull('revoked_at')->where('created_at', '>=', Carbon::now()->subDays(30))
            ->groupBy('source')->selectRaw('source, SUM(xp) as xp')->orderByDesc('xp')->pluck('xp', 'source')
            ->map(fn ($xp) => (int) $xp)->filter(fn ($xp) => $xp > 0)->all();

        $self = (int) $actor->id === $id;

        return new JsonResponse(['data' => $this->presenter->user($user) + [
            'week' => $week,
            'position' => $position,
            'emblems' => $emblems,
            'sources' => $sources,
            'labels' => $this->labels(array_keys($sources)),
            'canPrestige' => $self && Prestige::canTake($user),
            'hidden' => $self ? (bool) $user->getAttribute('renown_hidden') : null,
            'canAdjust' => $actor->can('renown.adjust'),
        ]]);
    }

    /**
     * Labels for XP sources other extensions added (Extend\XpSource): Renown's
     * own are in its forum locale. One whose extension is gone reads as "Other".
     *
     * @param list<string> $sources
     * @return array<string, string>
     */
    private function labels(array $sources): array
    {
        $labels = [];
        foreach ($sources as $source) {
            if (XpSources::valid($source)) {
                $labels[$source] = $this->translator->trans($this->xpSources->label($source) ?? 'ernestdefoe-renown.lib.source_other');
            }
        }

        return $labels;
    }
}
