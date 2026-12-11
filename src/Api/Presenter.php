<?php

namespace ErnestDefoe\Renown\Api;

use Flarum\Http\SlugManager;
use Flarum\User\User;

/** A member as Renown's pages show them: name, avatar, and where they stand. */
final class Presenter
{
    public function __construct(private readonly SlugManager $slugs)
    {
    }

    /** @return array<string, mixed> */
    public function user(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'displayName' => $user->display_name,
            'slug' => $this->slugs->forResource(User::class)->toSlug($user),
            'avatarUrl' => $user->avatar_url,
            'color' => $user->getAttribute('color'),
            'level' => (int) $user->getAttribute('renown_level'),
            'prestige' => (int) $user->getAttribute('renown_prestige'),
            'xp' => (int) $user->getAttribute('renown_xp'),
            'lifetime' => (int) $user->getAttribute('renown_lifetime_xp'),
        ];
    }
}
