<?php
namespace PlayLater;

use SpotifyWebAPI;

require dirname(__DIR__ .'../') . '/vendor/autoload.php';


$session = new SpotifyWebAPI\Session('REDACTED', 'REDACTED', 'http://play-later.com/2016/spotify/');
$spotify = new SpotifyWebAPI\SpotifyWebAPI();

if (isset($_GET['code'])) {
session_start();
    $session->requestAccessToken($_GET['code']);
    $access_token = $session->getAccessToken();
	$refresh_token = $session->getRefreshToken();
	$expires = $session->getTokenExpiration();
	$_SESSION['spotify_token'] = $access_token;
	$_SESSION['spotify_refresh_token'] = $refresh_token;
	$_SESSION['spotify_expires'] = $expires;
    $spotify->setAccessToken($access_token);

//    print_r($spotify->api->me());
header( 'Location: http://play-later.com/2016/');

} else {
    $scopes = array(
        'scope' => array(
	        'playlist-read-private',
	        'playlist-read-collaborative',
	        'playlist-modify-private',
	        'playlist-modify-public',
        ),
    );

    header('Location: ' . $session->getAuthorizeUrl($scopes));
}
