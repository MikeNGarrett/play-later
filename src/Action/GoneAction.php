<?php

declare(strict_types=1);

namespace PlayLater\Action;

use PlayLater\Spotify\AuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;

final class GoneAction
{
    use PageContext;

    public function __construct(
        private readonly Twig $twig,
        private readonly AuthService $auth,
        private readonly Guard $csrf,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response = $this->twig->render($response, 'retired.twig', $this->buildContext($request, $this->auth, $this->csrf));

        return $response->withStatus(410);
    }
}
