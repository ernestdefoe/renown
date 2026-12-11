<?php

namespace ErnestDefoe\Renown;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\User\User;

/**
 * Model hooks. The first visit of the day: core saves `last_seen_at` on the member's row
 * every few minutes (never more), so the moment it saves on a new day is
 * the visit. Nothing runs on any other request.
 */
class RenownServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        // Other extensions' sources, added by Extend\XpSource.
        $this->container->bind('renown.xp-sources', fn () => []);
        $this->container->singleton(XpSources::class, fn ($container) => new XpSources($container->make('renown.xp-sources')));
    }

    public function boot(ExtensionManager $extensions): void
    {
        User::saved(function (User $user) {
            if ($user->wasChanged('last_seen_at') && (int) $user->getAttribute('renown_day') !== Curve::day()) {
                $this->container->make(Activity::class)->visited($user);
            }
        });

        // A discussion made private or public (FoF Byobu adding or removing recipients, or any other
        // extension): its XP goes or comes back. Byobu saves is_private after its own events fire,
        // so the save itself is the moment to look.
        Discussion::saved(function (Discussion $discussion) {
            if ($discussion->wasChanged('is_private') && ! $discussion->wasRecentlyCreated) {
                $this->container->make(Activity::class)->rescope($discussion);
            }
        });

        if ($extensions->isEnabled('ernestdefoe-kudos') && class_exists(\ErnestDefoe\Kudos\Kudos::class)) {
            \ErnestDefoe\Kudos\Kudos::deleted(fn ($kudos) => $this->container->make(Activity::class)->kudosRemoved((int) $kudos->id));
        }
    }
}
