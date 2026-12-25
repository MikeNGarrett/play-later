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
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

final class DateArchiveAction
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

    /**
     * @param array{day: string, mon: string, year: string} $args
     */
    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $day = (int) $args['day'];
        $mon = (int) $args['mon'];
        $year = (int) $args['year'];

        if (!checkdate($mon, $day, $year)) {
            throw new HttpNotFoundException($request);
        }

        $date = (new \DateTimeImmutable('now', new \DateTimeZone('America/New_York')))
            ->setDate($year, $mon, $day)
            ->setTime(0, 0);

        $friday = FridayWindow::fridayOnOrBefore($date);

        // Canonicalize non-Friday dates to the Friday that starts their release week.
        if ($friday->format('Y-m-d') !== $date->format('Y-m-d')) {
            $location = sprintf(
                '/date/%s/%s/%s/',
                $friday->format('d'),
                $friday->format('m'),
                $friday->format('Y'),
            );

            return $response->withStatus(301)->withHeader('Location', $location);
        }

        $today = $this->today();
        $epoch = new \DateTimeImmutable(FridayWindow::ARCHIVE_EPOCH, new \DateTimeZone('America/New_York'));

        if ($friday < $epoch || $friday > $today) {
            throw new HttpNotFoundException($request);
        }

        $window = FridayWindow::weekOf($friday);
        $queryParams = $request->getQueryParams();
        $offset = $this->parseOffset($queryParams);

        // Legacy date.php filtered only type='album', never track count.
        $albums = $this->albums->findReleasedBetween($window['from'], $window['to'], $offset, self::PAGE_LIMIT + 1, restrictTracks: false);
        $page = $this->pageSlice($albums, self::PAGE_LIMIT);
        $pagination = $this->buildPagination($queryParams, $offset, self::PAGE_LIMIT, $page['has_next']);

        return $this->twig->render($response, 'date.twig', $this->buildContext($request, $this->auth, $this->csrf) + [
            'page_title' => sprintf('Play Later: Save New Music Releases for Later (Date %s)', $friday->format('Y-m-d')),
            'albums' => $page['items'],
            'in_playlist' => $this->inPlaylistSet($this->auth, $this->playlists, $this->logger),
            'pagination' => $pagination,
            'date_filter' => null,
            'week' => $window,
            'release_weeks' => $this->releaseWeeks($this->albums->findPopulatedReleaseWeeks($today)),
            'empty_results_message' => sprintf('No releases were saved for the week of %s.', $friday->format('F j, Y')),
        ]);
    }
}
