<?php

declare(strict_types=1);

namespace PlayLater\Action;

use PlayLater\Domain\AlbumRepository;
use PlayLater\Domain\FridayWindow;
use PlayLater\Spotify\AuthService;
use PlayLater\Spotify\PlaylistService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Csrf\Guard;
use Slim\Views\Twig;

final class HomeAction
{
    use PageContext;

    private const PAGE_LIMIT = 100;

    public function __construct(
        private readonly Twig $twig,
        private readonly AlbumRepository $albums,
        private readonly AuthService $auth,
        private readonly PlaylistService $playlists,
        private readonly LoggerInterface $logger,
        private readonly Guard $csrf,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $today = $this->today();
        $queryParams = $request->getQueryParams();

        $filter = $queryParams['date'] ?? null;
        $filter = \is_string($filter) && $filter !== '' ? $filter : null;

        $window = FridayWindow::windowForFilter($filter, $today);
        $offset = $this->parseOffset($queryParams);

        $albums = $this->albums->findReleasedBetween($window['from'], $window['to'], $offset, self::PAGE_LIMIT + 1);
        $page = $this->pageSlice($albums, self::PAGE_LIMIT);
        $pagination = $this->buildPagination($queryParams, $offset, self::PAGE_LIMIT, $page['has_next']);

        return $this->twig->render($response, 'home.twig', $this->buildContext($request, $this->auth, $this->csrf) + [
            'page_title' => sprintf('Play Later: Save New Music Releases for Later (Page %d)', $pagination['page']),
            'albums' => $page['items'],
            'in_playlist' => $this->inPlaylistSet($this->auth, $this->playlists, $this->logger),
            'pagination' => $pagination,
            'date_filter' => ['current' => $filter],
            'week' => $window,
            'release_weeks' => $this->releaseWeeks($this->albums->findPopulatedReleaseWeeks($today)),
        ]);
    }
}
