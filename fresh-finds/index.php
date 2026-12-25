<?php

session_start();

define('APPPATH', dirname(__FILE__).'/');

include_once '../spotify-config.php';
$spotify = new Spotify('REDACTED', 'REDACTED', 'http://play-later.com/fresh-finds/');

require_once("../phpfastcache.php");
$cache = phpFastCache();


// Only start a session if we have an authorized account
$spotify_logged_in = false;

if (isset($_GET['code'])) {
    $spotify->session->requestAccessToken($_GET['code']);
    $access_token = $spotify->session->getAccessToken();
	$refresh_token = $spotify->session->getRefreshToken();
	$expires = $spotify->session->getTokenExpiration();
	$_SESSION['fresh_finds_spotify_token'] = $access_token;
	$_SESSION['fresh_finds_spotify_refresh_token'] = $refresh_token;
	$_SESSION['fresh_finds_spotify_expires'] = $expires;
    $spotify->api->setAccessToken($access_token);
	$spotify_logged_in = true;

	header( 'Location: http://play-later.com/fresh-finds/' );

} elseif( !empty( $_SESSION['fresh_finds_spotify_token'] ) && !empty( $_SESSION['fresh_finds_spotify_expires'] ) ) {
	if ( $_SESSION['fresh_finds_spotify_expires'] < time() ) {
		if( !empty($_SESSION['fresh_finds_spotify_refresh_token']) ) {
			$spotify->session->refreshAccessToken( $_SESSION['fresh_finds_spotify_refresh_token'] );
			$_SESSION['fresh_finds_spotify_token'] = $spotify->session->getAccessToken();
			$_SESSION['fresh_finds_spotify_refresh_token'] = $spotify->session->getRefreshToken();
			$_SESSION['fresh_finds_spotify_expires'] = $spotify->session->getTokenExpiration();

			$spotify->api->setAccessToken( $_SESSION['fresh_finds_spotify_token'] );
		} else {
			// Kill the session
			session_unset();
		}
	} else {
		$spotify->api->setAccessToken( $_SESSION['fresh_finds_spotify_token'] );
	}
	$me = $spotify->api->me();

	$spotify_logged_in = true;
} else {
    $scopes = array(
        'scope' => array(
	        'playlist-read-private',
	        'playlist-read-collaborative'
        ),
    );

    $spotify_login_url = $spotify->session->getAuthorizeUrl($scopes);
}



if( $spotify_logged_in ) {


	/*
	$xml = LastFM_Caller_CallerFactory::getDefaultCaller()->call('album.getInfo', array(
		'mbid'   => 'fe338b18-cb4d-4600-8668-b4985031e340'
	));
	print_r($xml);
	//return LastFM_Album::fromSimpleXMLElement($xml);


	die;

		$username = $user->getName();
	*/

		$page = 1;
		if( isset( $_GET['page'] ) && !empty( $_GET['page'] ) ) {
			$page = (int) $_GET['page'];
		}
	if( $cache->isExisting("playlists".$me->id) ) {
		$playlists = $cache->get("playlists".$me->id);
	} else {

		$playlists = get_playlists( $spotify->api );
		$playlist_options = array();

		$cache->set("playlists".$me->id, $playlists, 60*60); // Cache for 1 hour
	}

	foreach( $playlists as $playlist ) {
		$playlist_name_encoded = urlencode($playlist->name);
		$playlist_uid = $playlist_name_encoded.$playlist->id;
		$playlist_options[$playlist_uid] = '<option value="'.$playlist->id.'">'.$playlist->name.'</option>';
	}
	ksort($playlist_options);
	$playlist_options = implode('', $playlist_options);

	$selected_playlist = false;
	if( isset( $_GET['playlist'] ) && !empty( $_GET['playlist'] ) ) {
		$selected_playlist = $_GET['playlist'];
	} elseif( isset( $_GET['other'] ) && !empty( $_GET['other'] ) ) {
		// elseif because we always want other to override.
		$selected_playlist = $_GET['other'];
	}

	if( $selected_playlist ) {
		if( $cache->isExisting("processed_tracks".$me->id.$selected_playlist) ) {
			$processed_tracks = $cache->get("processed_tracks".$me->id.$selected_playlist);
		} else {

			$processed_tracks = get_playlist_tracks( $spotify->api, $selected_playlist, $me->id );
			$cache->set("processed_tracks".$me->id.$selected_playlist, $processed_tracks, 60*60); // Cache for 1 hour

		}

		$rendered_tracks = array();
		foreach( $processed_tracks as $processed_track ) {
			$content = '<a href="'.$processed_track['data']->album->uri.'"><img src="'.$processed_track['data']->album->images[0]->url.'"></a>';
			$artist_display = '';
			foreach( $processed_track['data']->artists as $artist ) {
				$artist_display .= '<a href="'.$artist->uri.'">'.$artist->name.'</a>, ';
			}
			$artist_display = rtrim($artist_display, ', ');

			$content .= '<p><a href="'.$processed_track['data']->album->uri.'">'.$processed_track['data']->album->name.'</a> by '.$artist_display.'</p>';
			$avg_pop = array_sum($processed_track['pop']) / count($processed_track['pop']);
			$content .= '<p>Average popularity: '.$avg_pop.'</p>';

			$rendered_tracks[] = array( 'avg_pop' => $avg_pop, 'content' => $content );

		}
		usort($rendered_tracks, 'pop_sort');

		$content = '';
		foreach( $rendered_tracks as $rendered_track ) {
			$content .= $rendered_track['content'];
		}
	/*
		$test = $spotify->api->getUserPlaylist( $me->id, $selected_playlist,
			array(
				'fields' => 'tracks(total,items(track(popularity,artists,album(id,images,name),id,uri)))',
				'limit' => 250,
				'offset' => 0
			)
		);
		$total = $test->tracks->total;
		$all_playlist_tracks = array();
		foreach( $test->tracks->items as $track ) {

		}
	*/
	}

	/*


		$user_albums = LastFM_User::getTopAlbums( $username, '12month', $page );

		$user_albums_info = array();
		$content = '';
		foreach( $user_albums as $user_album ) {
			$user_album_name = $user_album->getName();
			$user_album_artist = $user_album->getArtist();

			if( is_object( $user_album_artist ) ) {
				$user_album_artist = $user_album_artist->getName();
			}

			$search = $spotify->api->search('album:'.$user_album_name.' artist:'.$user_album_artist.' year:2015', 'album');

			foreach( $search->albums->items as $item ) {
				if( in_array('US', $item->available_markets) ) {
					//		$album = $spotify->api->getAlbum($item->id);

					$content .= '<a href="'.$item->uri.'"><img src="'.$item->images[0]->url.'"></a><p><a href="'.$item->uri.'">'.$item->name.'</a> by '.$user_album_artist.'</p>';
					break;
				}
			}
		//		$user_albums_info[] = LastFM_Album::getInfo( $user_album_artist, $user_album_name );

		}
	*/
}
function get_playlists( $api, $offset = 0, &$playlists = array()) {
	$all_playlists = $api->getMyPlaylists( array( 'offset' => $offset ) );
	$total = $all_playlists->total;
	foreach( $all_playlists->items as $playlist ) {
		$playlists[$playlist->id] = $playlist;
	}

	if( $offset + 20 <= $total ) {
		return get_playlists( $api, $offset + 20, $playlists );
	} else {
		return $playlists;
	}
}
function get_playlist_tracks( $api, $selected_playlist, $me, $offset = 0, &$tracks = array() ) {
	$playlist_tracks = $api->getUserPlaylist( $me, $selected_playlist,
		array(
			'fields' => 'tracks(total,items(track(popularity,artists,album(id,images,name,uri),id,uri)))',
			'limit' => 250,
			'offset' => $offset
		)
	);

	$total = $playlist_tracks->tracks->total;

	foreach( $playlist_tracks->tracks->items as $t ) {
		$track = $t->track;
		if( $track->popularity < 25 ) {
			$tracks[$track->album->id]['data'] = $track;
			$tracks[$track->album->id]['pop'][] = $track->popularity;
		}
	}

	if( $offset + 250 <= $total ) {
		return get_playlist_tracks( $api, $selected_playlist, $me, $offset + 250, $tracks );
	} else {
		return $tracks;
	}

}
function pop_sort($a,$b) {
	return $a['avg_pop']>$b['avg_pop'];
}

?>
<!DOCTYPE html>
<html>
	<head>
		<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
		<title>Fresh Finds in Spotify Playlists</title>
	</head>
	<body>
		<h1>Fresh Finds in Spotify Playlists</h1>
		<p>Grab the least popular tracks from a given playlist to help you find underplayed awesome artists.</p>
		<?php
		if( !$spotify_logged_in ) {
		      echo '<p>Last.fm Authorized. Next: <a href="'.$spotify_login_url.'" class="button">Authorize <b>Spotify</b></a></p>';
		} else { ?>
		  <p>Start by selecting a playlist or entering a playlist url.</p>
		  <form action="index.php" method="get">
			<select id="playlist" name="playlist">
				<?php echo $playlist_options; ?>
			</select>
			<!--<input id="other" name="other" type="text">-->
			<button type="submit">Submit</button>
		  </form>
			<h2>Hello, <?php echo $me->display_name; ?>.</h2>
			<?php echo $content; ?>
				<!--<a href="?page=<?php echo $page + 1; ?>" class="button">Next Page</a>-->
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
