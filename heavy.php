<?php
// This was supposed to go and get a list of user's followers and then pull in their top tracks.
// Spotify doesn't support users having a followers object.

if(!defined('CHECK') ) {
    header('Location: https://play-later.com/heavy-rotation/');
}

error_reporting(E_ALL);
session_start();
if(isset($_GET['destroy']) && $_GET['destroy'] ) {
    unset($_GET['destroy']);
    session_destroy();
    header('Location: https://play-later.com/heavy-rotation/');
}

require_once dirname(__FILE__).'/spotify-config.php';
$spotify = new Spotify();

require_once dirname(__FILE__).'/config.php';
$database = new Database();

require_once dirname(__FILE__).'/phpfastcache.php';
$cache = phpFastCache();

// Only start a session if we have an authorized account
$spotify_logged_in = false;

if (isset($_GET['code'])) {
    $spotify->session->requestAccessToken($_GET['code']);
    $access_token = $spotify->session->getAccessToken();
    $refresh_token = $spotify->session->getRefreshToken();
    $expires = $spotify->session->getTokenExpiration();
    $_SESSION['heavy_spotify_token'] = $access_token;
    $_SESSION['heavy_spotify_refresh_token'] = $refresh_token;
    $_SESSION['heavy_spotify_expires'] = $expires;
    $spotify->api->setAccessToken($access_token);
    $spotify_logged_in = true;

    header('Location: https://play-later.com/lastfm.php');

} elseif(!empty($_SESSION['heavy_spotify_token']) && !empty($_SESSION['heavy_spotify_expires']) ) {
    if ($_SESSION['heavy_spotify_expires'] < time() ) {
        if(!empty($_SESSION['heavy_spotify_refresh_token']) ) {
            $spotify->session->refreshAccessToken($_SESSION['heavy_spotify_refresh_token']);
            $_SESSION['heavy_spotify_token'] = $spotify->session->getAccessToken();
            $_SESSION['heavy_spotify_refresh_token'] = $spotify->session->getRefreshToken();
            $_SESSION['heavy_spotify_expires'] = $spotify->session->getTokenExpiration();

            $spotify->api->setAccessToken($_SESSION['heavy_spotify_token']);
        } else {
            // Kill the session
            session_unset();
        }
    } else {
        $spotify->api->setAccessToken($_SESSION['heavy_spotify_token']);
    }
    $me = $spotify->api->me();

    $spotify_logged_in = true;
} else {
    $scopes = array(
        'scope' => array(
            'playlist-read-private',
            'playlist-read-collaborative',
            'playlist-modify-private',
            'playlist-modify-public',
        ),
    );

    $spotify_login_url = $spotify->session->getAuthorizeUrl($scopes);
}

if(!$spotify_logged_in ) {
    echo '<a href="'.$spotify_login_url.'" class="button log-in-button">Login to Spotify</a>';
    die;
}

//$api->getUserPlaylists( $me->id, array( 'offset' => $offset ) );

?>
<!DOCTYPE HTML>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="title" content="Play Later: Save New Music Releases for Later (Page <?php echo ( $list_offset / $limit ) + 1; ?>)">
    <meta name="description" content="All new album releases published on Spotify presented similar to Rdio's new albums list, updated every New Music Friday. Never miss another new album.">
    <link rel="canonical" href="https://play-later.com/" />

    <meta property="og:url" content="https://play-later.com/"/>
    <meta property="og:title" content="Play Later: Save New Music Releases for Later."/>
    <meta property="og:description" content="All new album releases published on Spotify presented similar to Rdio's new albums list, updated every New Music Friday. Never miss another new album."/>

    <title>Play Later: Save New Music Releases for Later (Page <?php echo ( $list_offset / $limit ) + 1; ?>)</title>
    <link href='https://fonts.googleapis.com/css?family=Open+Sans:400,700,600,600italic,800' rel='stylesheet' type='text/css'>
    <link type="text/css" href="/css/select2.min.css" rel="stylesheet" />
    <link type="text/css" href="/css/site.css" rel="stylesheet" />
  </head>

  <body>
    <header>
      <h1><a href="https://play-later.com/">Play Later</a></h1>
      <h2>Browse newly released albums and save them for later</h2>
      <h3>Showing the most popular released albums on <a href="https://spotify.com/" target="_blank">Spotify</a>.</h3>
    </header>












    <script>
      (function(i,s,o,g,r,a,m){i['GoogleAnalyticsObject']=r;i[r]=i[r]||function(){
      (i[r].q=i[r].q||[]).push(arguments)},i[r].l=1*new Date();a=s.createElement(o),
      m=s.getElementsByTagName(o)[0];a.async=1;a.src=g;m.parentNode.insertBefore(a,m)
      })(window,document,'script','//www.google-analytics.com/analytics.js','ga');

      ga('create', 'UA-71716026-1', 'auto');
      ga('send', 'pageview');

    </script>
    </body>
</html>
