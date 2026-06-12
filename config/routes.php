<?php

declare(strict_types=1);

use PlayLater\Action\AlbumAction;
use PlayLater\Action\Auth\LogoutAction;
use PlayLater\Action\Auth\SpotifyAction;
use PlayLater\Action\DateArchiveAction;
use PlayLater\Action\GoneAction;
use PlayLater\Action\HomeAction;
use PlayLater\Action\LocalBinAction;
use PlayLater\Action\MusicBinAction;
use PlayLater\Action\Playlist\AddAlbumAction;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;

return static function (App $app): void {
    // Core pages (canonical URLs preserved from the legacy site).
    $app->get('/', HomeAction::class)->setName('home');
    $app->get('/music-bin/', MusicBinAction::class)->setName('music-bin');
    $app->get('/album/{id:[0-9A-Za-z]{22}}[/]', AlbumAction::class)->setName('album');
    $app->get('/date/{day:[0-9]{1,2}}/{mon:[0-9]{1,2}}/{year:[0-9]{4}}[/]', DateArchiveAction::class)->setName('date');

    // Spotify OAuth: same path is both the authorize-start and the registered redirect URI.
    $app->get('/spotify/', SpotifyAction::class)->setName('spotify-auth');

    // Mutations are POST-only (CSRF-protected by middleware).
    $app->post('/playlist/add', AddAlbumAction::class)->setName('playlist-add');
    $app->post('/logout', LogoutAction::class)->setName('logout');

    // Anonymous local bin (localStorage-backed; server renders a shell).
    $app->get('/bin/', LocalBinAction::class)->setName('local-bin');

    // Retired sections -> 410 Gone with a friendly page.
    foreach (['/2016/spotify', '/best-of-2016', '/best-of-2017', '/fresh-finds'] as $retired) {
        $app->any($retired . '[/{path:.*}]', GoneAction::class);
    }

    // Legacy state-changing GET endpoint -> 410. (Not a static closure —
    // Slim's CallableResolver rebinds route callables with Closure::bindTo().)
    $app->get('/spotify/add-tracks[/{path:.*}]', function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
        $response->getBody()->write('This endpoint has moved. Reload the page and use the Play Later button.');

        return $response->withStatus(410)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    });

    // NOTE: /2016/ itself is a static HTML snapshot served by nginx (public/2016/index.html),
    // so no route is defined for it here. Everything unmatched falls through to the 404
    // handler in Slim's ErrorMiddleware with a REAL 404 status (legacy bug returned 200).
};
