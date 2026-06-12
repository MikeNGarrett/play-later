<?php

declare(strict_types=1);

namespace PlayLater\Action;

use PlayLater\Domain\AlbumRepository;
use PlayLater\Spotify\AuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Csrf\Guard;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class AlbumAction
{
    use PageContext;

    public function __construct(
        private readonly Twig $twig,
        private readonly AlbumRepository $albums,
        private readonly AuthService $auth,
        private readonly Guard $csrf,
    ) {}

    /**
     * @param array{id: string} $args
     */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $album = $this->albums->findBySpotifyId($args['id']);

        if ($album === null) {
            throw new HttpNotFoundException($request);
        }

        return $this->twig->render($response, 'album.twig', $this->buildContext($request, $this->auth, $this->csrf) + [
            'album' => $album,
        ]);
    }
}
