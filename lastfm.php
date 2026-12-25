<?php

session_start();

define('APPPATH', dirname(__FILE__).'/');

require_once 'spotify-config.php';
$spotify = new Spotify('REDACTED', 'REDACTED', 'https://play-later.com/lastfm.php');


// Only start a session if we have an authorized account
$spotify_logged_in = false;

if (isset($_GET['code'])) {
    $spotify->session->requestAccessToken($_GET['code']);
    $access_token = $spotify->session->getAccessToken();
    $refresh_token = $spotify->session->getRefreshToken();
    $expires = $spotify->session->getTokenExpiration();
    $_SESSION['last_spotify_token'] = $access_token;
    $_SESSION['last_spotify_refresh_token'] = $refresh_token;
    $_SESSION['last_spotify_expires'] = $expires;
    $spotify->api->setAccessToken($access_token);
    $spotify_logged_in = true;

    header('Location: https://play-later.com/lastfm.php');

} elseif(!empty($_SESSION['last_spotify_token']) && !empty($_SESSION['last_spotify_expires']) ) {
    if ($_SESSION['last_spotify_expires'] < time() ) {
        if(!empty($_SESSION['last_spotify_refresh_token']) ) {
            $spotify->session->refreshAccessToken($_SESSION['last_spotify_refresh_token']);
            $_SESSION['last_spotify_token'] = $spotify->session->getAccessToken();
            $_SESSION['last_spotify_refresh_token'] = $spotify->session->getRefreshToken();
            $_SESSION['last_spotify_expires'] = $spotify->session->getTokenExpiration();

            $spotify->api->setAccessToken($_SESSION['last_spotify_token']);
        } else {
            // Kill the session
            session_unset();
        }
    } else {
        $spotify->api->setAccessToken($_SESSION['last_spotify_token']);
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


require_once dirname(__FILE__).'/last-fm/lastfm.api.php';

$api_key = 'REDACTED';
$api_secret = 'REDACTED';
$logged_in = false;

LastFM_Caller_CallerFactory::getDefaultCaller()->setApiKey('REDACTED');
LastFM_Caller_CallerFactory::getDefaultCaller()->setApiSecret('REDACTED');

//Installing cache (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setCache(new LastFM_Cache_DiskCache(dirname(__FILE__).'/cache/last-fm'));

//Using rate limiter (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setRateLimit(280);

if(isset($_GET['token']) && !empty($_GET['token']) ) {
    $logged_in = true;

    $session = LastFM_Auth::getSession($_GET['token']);
    $_SESSION['session_key'] = $session->getKey();
    $_SESSION['session_name'] = $session->getName();
    $_SESSION['session_subscriber'] = $session->isSubscriber();

    $user = LastFM_User::getInfo($session);

    header('Location: https://play-later.com/lastfm.php');

} elseif(isset($_SESSION['session_key']) && !empty($_SESSION['session_key']) ) {
    $logged_in = true;
    $session = new LastFM_Session($_SESSION['session_name'], $_SESSION['session_key'], $_SESSION['session_subscriber']);
    $user = LastFM_User::getInfo($session);
}

if($logged_in && $spotify_logged_in ) {


    /*
    $xml = LastFM_Caller_CallerFactory::getDefaultCaller()->call('album.getInfo', array(
    'mbid'   => 'fe338b18-cb4d-4600-8668-b4985031e340'
    ));
    print_r($xml);
    //return LastFM_Album::fromSimpleXMLElement($xml);


    die;
    */

    $username = $user->getName();

    $page = 1;
    if(isset($_GET['page']) && !empty($_GET['page']) ) {
        $page = (int) $_GET['page'];
    }

    $user_albums = LastFM_User::getTopAlbums($username, '12month', $page);

    $user_albums_info = array();
    $content = '';
    foreach( $user_albums as $user_album ) {
        $user_album_name = $user_album->getName();
        $user_album_artist = $user_album->getArtist();

        if(is_object($user_album_artist) ) {
            $user_album_artist = $user_album_artist->getName();
        }

        $search = $spotify->api->search('album:'.$user_album_name.' artist:'.$user_album_artist.' year:2016', 'album');

        foreach( $search->albums->items as $item ) {
            if(in_array('US', $item->available_markets) ) {
                //        $album = $spotify->api->getAlbum($item->id);

                $content .= '<a href="'.$item->uri.'"><img src="'.$item->images[0]->url.'"></a><p><a href="'.$item->uri.'">'.$item->name.'</a> by '.$user_album_artist.'</p>';
                break;
            }
        }
        //        $user_albums_info[] = LastFM_Album::getInfo( $user_album_artist, $user_album_name );

    }
}
/*
LastFM_Caller_CallerFactory::getDefaultCaller()->setApiKey('REDACTED');
LastFM_Caller_CallerFactory::getDefaultCaller()->setApiSecret('REDACTED');

//Installing cache (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setCache(new LastFM_Cache_DiskCache(dirname(__FILE__).'/cache/last-fm'));

//Using rate limiter (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setRateLimit(280);

try {
    $token = LastFM_Caller_CallerFactory::getDefaultCaller()->signedCall('auth.getToken');
} catch(LastFM_Error $e) {
    error_log($e);
}

print_r($token);
*/


//Searching for artists with the name 'radiohead' with a limit of 5
/*
try {
    $artists = LastFM_Artist::search('radiohead', 5);
} catch(LastFM_Error $e) {
    echo $e;
}
*/
?>
<!DOCTYPE html>
<html>
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
        <title>Your Last.fm Top Albums of 2016</title>
    </head>
    <body>
        <h1>Your Last.fm Top Albums of 2016</h1>
        <p>Authorize your last.fm account below and we'll pull in your top albums from 2016 along with some spotify data.</p>
        <p>Use this to create your Top Albums of 2016 playlist!</p>
    <?php if(!$logged_in ) {
        echo '<p><a href="https://www.last.fm/api/auth/?api_key='.$api_key.'&cb=https://play-later.com/lastfm.php">Authorize <b>Last.fm</b></a></p>';
    } elseif(!$spotify_logged_in ) {
          echo '<p>Last.fm Authorized. Next: <a href="'.$spotify_login_url.'" class="button">Authorize <b>Spotify</b></a></p>';
    } else { ?>
        <h2>Hello, <?php echo $user->getRealName(); ?>.</h2>
        <?php echo $content; ?>
            <a href="?page=<?php echo $page + 1; ?>" class="button">Next Page</a>
    <?php } ?>

    <h2>Proudly built in Richmond, VA by <a href="https://mikengarrett.com/">Mike N Garrett</a>.</h2>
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
