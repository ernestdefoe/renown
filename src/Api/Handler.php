<?php

namespace ErnestDefoe\Renown\Api;

use ErnestDefoe\Renown\Refusal;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every Renown endpoint: the forum first (a forum closed to guests shows
 * guests nothing), then the controller. A Refusal answers with its code.
 */
abstract class Handler implements RequestHandlerInterface
{
    public function __construct(protected readonly TranslatorInterface $translator)
    {
    }

    abstract protected function respond(ServerRequestInterface $request, User $actor): ResponseInterface;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');

        try {
            return $this->respond($request, $actor);
        } catch (Refusal $refusal) {
            // The sentence too, for screens that show the API's message as it is (the admin page).
            $key = 'ernestdefoe-renown.forum.errors.'.$refusal->reason;
            $detail = $this->translator->trans($key);

            return Errors::make($refusal->status, $refusal->reason, $detail !== $key ? $detail : null);
        }
    }

    /** @return array<string, mixed> */
    protected static function body(ServerRequestInterface $request): array
    {
        return (array) ($request->getParsedBody() ?? []);
    }

    protected static function query(ServerRequestInterface $request, string $key): string
    {
        $value = $request->getQueryParams()[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    protected static function route(ServerRequestInterface $request, string $key): string
    {
        return (string) ($request->getAttribute('routeParameters')[$key] ?? '');
    }
}
