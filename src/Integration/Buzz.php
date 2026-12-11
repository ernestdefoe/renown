<?php

namespace ErnestDefoe\Renown\Integration;

use ErnestDefoe\Renown\Curve;
use ErnestDefoe\Renown\Event\LevelChanged;
use ErnestDefoe\Renown\Event\PrestigeTaken;
use ErnestDefoe\Renown\Ranks;
use Flarum\Http\SlugManager;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;

/**
 * ernestdefoe/buzz: "Ana reached Veteran" (a new rank, off by default: it's
 * frequent) and "Ana took Prestige: Flare" (on). Quiet level changes (the
 * replay, a take-back) never broadcast.
 */
class Buzz
{
    // Only made inside extend.php's whenExtensionEnabled('ernestdefoe-buzz'), so Buzz's Recorder exists.
    public function __construct(
        private readonly Ranks $ranks,
        private readonly TranslatorInterface $translator,
        private readonly \ErnestDefoe\Buzz\Recorder $recorder,
        private readonly SlugManager $slugs,
    ) {
    }

    public function level(LevelChanged $event): void
    {
        $rank = Curve::rank($event->to);
        if ($event->quiet || $rank <= Curve::rank($event->from)) {
            return;
        }

        $this->recorder->record('renown.rank', $event->user, ['rank' => $this->name('ranks', $rank)], [
            'route' => ['name' => 'user.renown', 'params' => ['username' => $this->slug($event->user)]],
        ]);
    }

    public function prestige(PrestigeTaken $event): void
    {
        $this->recorder->record('renown.prestige', $event->user, ['tier' => $this->name('tiers', $event->tier)], [
            'route' => ['name' => 'user.renown', 'params' => ['username' => $this->slug($event->user)]],
        ]);
    }

    private function slug(User $user): string
    {
        return $this->slugs->forResource(User::class)->toSlug($user);
    }

    private function name(string $kind, int $step): string
    {
        $list = $kind === 'ranks' ? $this->ranks->ranks() : $this->ranks->tiers();

        return $list[$step - 1]['name'] ?: $this->translator->trans('ernestdefoe-renown.lib.'.$kind.'.'.$step);
    }
}
