<?php
// TODO: update to have separate archives for music bin and the main content

// day/month/year
// November 11th, 2015 == 1447218000
// week in seconds == 604800
error_reporting(E_ALL);
session_start();

if(!isset($day) || empty($day) ) {
    $day = 11;
}

if(!isset($mon) || empty($mon) ) {
    $mon = 11;
}

if(!isset($year) || empty($year) ) {
    $year = 2015;
}

require_once dirname(__FILE__).'/spotify-config.php';
$spotify = new Spotify();

require_once dirname(__FILE__).'/config.php';
$database = new Database();

require_once dirname(__FILE__).'/phpfastcache.php';
$cache = phpFastCache();

// Only start a session if we have an authorized account
$logged_in = false;

if(!empty($_SESSION['spotify_token']) && !empty($_SESSION['spotify_expires']) ) {
    if ($_SESSION['spotify_expires'] < time() ) {
        if(!empty($_SESSION['spotify_refresh_token']) ) {
            $spotify->session->refreshAccessToken($_SESSION['spotify_refresh_token']);
            $_SESSION['spotify_token'] = $spotify->session->getAccessToken();
            $_SESSION['spotify_refresh_token'] = $spotify->session->getRefreshToken();
            $_SESSION['spotify_expires'] = $spotify->session->getTokenExpiration();

            $spotify->api->setAccessToken($_SESSION['spotify_token']);
        } else {
            // Kill the session
            session_unset();
        }
    } else {
        $spotify->api->setAccessToken($_SESSION['spotify_token']);
    }
    $me = $spotify->api->me();
    if(!isset($_SESSION['playlist']) && !$cache->isExisting($me->id.'play-later-list') ) {
        $test = get_playlist($me, $spotify->api);
        if(!is_array($test) || empty($test['all']) ) {
            //error_log( "Did not find Play Later. count:". count($all_user_playlists).PHP_EOL );
            $play_later = $spotify->api->createPlaylist(array( 'name' => 'Play Later', 'public' => true ));
        } else {
            if(count($test['all']) > 1 ) {
                $final_form = array();
                $track_record = 0;
                foreach( $test['all'] as $user_playlist ) {
                    if($user_playlist->tracks->total > $track_record ) {
                        $final_form = $user_playlist;
                    }
                }
                $play_later = $final_form;
            } else {
                if(isset($test['all'][0]) ) {
                    $play_later = $test['all'][0];
                } else {
                    //error_log( "Did not find Play Later. count:". count($all_user_playlists).PHP_EOL );
                    $play_later = $spotify->api->createPlaylist(array( 'name' => 'Play Later', 'public' => true ));
                }
            }
        }
        $_SESSION['playlist'] = $play_later;
        $cache->set($me->id.'play-later-list', $play_later, 60*60*24*7); // Cache for 7 days
    } else {
        $_SESSION['playlist'] = $cache->get($me->id.'play-later-list');
    }

    $play_later = $_SESSION['playlist'];
    $logged_in = true;

    $playlist_limits = $spotify->api->getPlaylist($play_later->id, array( 'fields' => 'tracks(total)' ));

    $playlist_tracks_cursor = 0;
    $playlist_tracks_total = $playlist_limits->tracks->total;

    $i = 0;
    $all_albums = array();
    while( $playlist_tracks_cursor <= $playlist_tracks_total ) {
        $i++;

        $playlist = $spotify->api->getPlaylistTracks($play_later->id, array( 'fields' => 'items(track(album(id))),limit,offset', 'limit' => 100, 'offset' => $playlist_tracks_cursor ));
        $playlist_tracks_cursor = $playlist->offset + $playlist->limit;

        foreach( $playlist->items as $album ) {
            $all_albums[$album->track->album->id] = $album->track->album->id;
        }
        if($i > 50) {
            // Kill runaway processes, limited to 5000 track playlists.
            break;
        }
    }
}
function get_playlist( $me, $api, $offset = 0 )
{
    $new_all_user_playlists = array();
    $all_user_playlists_playlists = $api->getUserPlaylists($me->id, array( 'offset' => $offset ));
    $total = $all_user_playlists_playlists->total;
    $total_pages = $total / 20;
    for($i=0;$i<=$total_pages;$i++) {
        $offset = $i*20;
        $all_user_playlists_playlists = $api->getUserPlaylists($me->id, array( 'offset' => $offset ));

        foreach( $all_user_playlists_playlists->items as $playlist ) {
            if($playlist->name == 'Play Later' ) {
                $new_all_user_playlists[] = $playlist;
            }
        }
    }
    return array( 'success' => false, 'count' => $offset.' / '.$total, 'offset' => $offset, 'all' => $new_all_user_playlists );
}

function xe($s)
{
    static $u = array('&', '"', '<', '>');
    static $e = array('&#38;', '&#34;', '&#60;', '&#62;');
    return str_replace($u, $e, $s);
}

$limit = 100;
$list_offset = 0;
// Required for is_numeric, that jerk
if(isset($_GET['offset']) ) {
    $temp_offset = $_GET['offset'];
    if(is_numeric($temp_offset) ) {
        if($temp_offset >= 0 && $temp_offset < 25000 ) {
            $list_offset = intval($temp_offset);
        }
    }
}

$wis = 604800;
$epoch = 1447131600;

$today = date('U');
$this_week = $year.'-'.$mon.'-'.$day;
$the_date = strtotime($this_week);
if($the_date <= $epoch || $the_date >= $today ) {
    die('Date is out of range. Select a date between Nov 11, 2015 and today.');
}

$next_week = date('Y-m-d', $the_date + $wis);
$query = $database->prepare("SELECT DISTINCT * FROM albums WHERE ( release_date BETWEEN :lastfriday AND :thisfriday ) AND type='album' GROUP BY id,artists ORDER BY popularity DESC LIMIT :offset, :limit");
//if( !isset( $_GET['genres'] ) ) {
$query->bindParam(':lastfriday', $this_week, PDO::PARAM_STR);
$query->bindParam(':thisfriday', $next_week, PDO::PARAM_STR);
//}
$query->bindParam(':offset', $list_offset, PDO::PARAM_INT);
$query->bindParam(':limit', $limit, PDO::PARAM_INT);
$query->execute();

// Only returns 100
// TODO: grab all rows or something and actually show an accurate count
//$album_count = $query->rowCount();
$albums = $query->fetchAll();
foreach( $albums as $key => &$album ) {
    $get_artists = maybe_unserialize($album['artists']);

    if(!is_array($get_artists) ) {
        continue;
    } else {
        $album['artists'] = $get_artists;
    }
}
?>
<!DOCTYPE HTML>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="title" content="Play Later: Save New Music Releases for Later (Date <?php echo $this_week; ?>)">
    <meta name="description" content="All new album releases published on Spotify presented similar to Rdio's new albums list, updated every New Music Friday. Never miss another new album.">
    <link rel="canonical" href="https://play-later.com/date/" />

    <meta property="og:url" content="https://play-later.com/date/"/>
    <meta property="og:title" content="Play Later: Save New Music Releases for Later."/>
    <meta property="og:description" content="All new album releases published on Spotify presented similar to Rdio's new albums list, updated every New Music Friday. Never miss another new album."/>

    <title>Play Later: Save New Music Releases for Later (Date <?php echo $this_week; ?>)</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css?family=Open+Sans:400,700,600,600italic,800&amp;display=optional" rel="stylesheet" type="text/css">
    <link type="text/css" href="/css/select2.min.css" rel="stylesheet" />
    <link type="text/css" href="/css/site.css" rel="stylesheet" />
  </head>

  <body>
    <header>
      <h1><a href="https://play-later.com/">Play Later: by date</a></h1>
      <h2>Browse newly released albums and save them for later</h2>
      <h3>Showing the most popular released albums on <a href="https://spotify.com/" target="_blank">Spotify</a>.</h3>
    <h4>Current limits: Releases since <?php echo $this_week; ?>, no singles, no compilations.</h4>
      <p>
          Want to remove the filters? Browse the full, unfiltered list on <a href="https://play-later.com/music-bin/">The Music Bin</a>.
      </p>
      <p>Once you log in to Spotify, The Play Later buttons add the selected album to a new (or existing) playlist called &ldquo;Play Later&rdquo;</p>
      <div class="log-in-wrap">
          <?php if(!$logged_in ) { ?>
            <a href="/spotify/" class="button log-in-button">Log In to Spotify</a>
          <?php } else { ?>
            <a href="?destroy=1" class="button log-in-button">Logout</a>
          <?php } ?>
      </div>
    </header>

    <section>
      <ol class="albums">
        <?php foreach ($albums as $album_index => $album): ?>
            <?php
            /*
            $album_genres = array();
            if( isset($album['genres']) ) {
            $album_genres = maybe_unserialize( $album['genres'] );
            }
            if( isset( $_GET['genres'] ) && !empty( $_GET['genres'] ) ) {
            $passed_genres = $_GET['genres'];
            if( empty( $album['genres'] ) || empty( array_intersect( $passed_genres, $album_genres ) ) ) {
                    continue;
            }
            }
            */
            ?>
          <li class="album <?php echo $album['availability']; ?>">
              <p>
                  <a class="album-cover" href="spotify:album:<?php echo $album['id']; ?>">
                      <?php $album_image = str_replace('ab67616d0000b273', 'ab67616d00001e02', $album['image']); ?>
                      <img src="<?php echo htmlspecialchars($album_image, ENT_QUOTES, 'UTF-8'); ?>" width="300" height="300" decoding="async"<?php echo $album_index === 0 ? ' fetchpriority="high"' : ($album_index > 3 ? ' loading="lazy"' : ''); ?> alt="<?php echo htmlspecialchars($album['name'], ENT_QUOTES, 'UTF-8'); ?>"/>
                </a>
            </p>
            <?php /* <p class="no"><?php echo $no+1?></p> */ ?>
            <?php if($logged_in ) { ?>
                <?php if(!array_search($album['id'], $all_albums) ) { ?>
                <a href="/spotify/add-tracks/<?php echo $album['id']; ?>/" data-album="<?php echo $album['id']; ?>" class="button play-later" target="_blank">Play Later</a>
                <?php } else { ?>
                    <p class="status">Album already in playlist</p>
                <?php } ?>
            <?php } ?>
            <h3>
              <a class="name" href="spotify:album:<?php echo $album['id']; ?>" title="Album Availability: <?php echo $album['availability']; ?>">
                  <?php echo $album['name']; ?>
              </a>
            </h3>
            <h4>
            <?php
            $buf=array();
            if(isset($album['artists']) && !empty($album['artists']) && !is_serialized($album['artists']) ) {
                foreach ($album['artists'] as $artist) {
                    $buf[] = '<a class="artist" href="'.$artist->uri.'">'.$artist->name.'</a>';
                }
                echo implode(', ', $buf);
            } else {
                echo '<p class="artist">No Artist Data Available</p>';
            }
            ?>
            </h4>
            <?php
            if(isset($album['genres']) && isset($album_genres) && is_array($album_genres) && !empty($album_genres) ) {
                echo '<p class="genre"><strong>Genres:</strong> ';
                echo implode(", ", $album_genres);
                echo '</p>';
            }
            ?>
            <?php if(isset($album['tracks']) && $album['tracks'] ) {
                echo '<p class="track-count">'.$album['tracks'].' tracks</p>';
            } ?>
            <?php if(isset($album['release_date']) && $album['release_date'] ) {
                echo '<p class="release-date"><strong>Release date:</strong> '. date('M j, Y', strtotime($album['release_date'])) .'</p>';
            } ?>
            <p><small><a href="https://play-later.com/album/<?php echo $album['id']; ?>/" target="_blank"><?php echo $album['name']; ?> details</a></small></p>

            <?php // add in ability to follow artist from here ?>
          </li>
        <?php endforeach; ?>
      <?php
        $query_args = '';
        if (!empty($_GET) ) {
            foreach ($_GET as $parameter => $value) {
                if($parameter == 'offset' || $parameter == 'q' ) { continue;
                }
                if(is_array($value) ) {
                    foreach( $value as $v ) {
                        $query_args .= "&" . $parameter . "%5B%5D=" . urlencode($v);
                    }
                } else {
                       $query_args .= "&" . $parameter . "=" . urlencode($value);
                }
            }
        }

        if(( $list_offset - $limit ) >= 0 ) { ?>
          <a href="?offset=<?php echo $list_offset - $limit; echo $query_args; ?>" class="button offset prev">Previous <?php echo $limit; ?></a>

        <?php } elseif ($list_offset !== 0 ) { ?>
          <a href="?offset=0" class="button offset prev">Back to the Start</a>
        <?php } ?>
      <?php // I would have an upward bound here, but who cares? ?>
          <span class="page-number">Page <?php echo ( $list_offset / $limit ) + 1; ?></span>
          <a href="?offset=<?php echo $list_offset + $limit; echo $query_args; ?>" class="button offset next">Next <?php echo $limit; ?></a>
    </section>
    <section class="release-weeks clearfix">
        <?php
        if(!$cache->isExisting('all-dates') ) {
            $output = '<ul class="all-releases">';
            for( $i = $epoch; $i < $today; $i = $i + $wis ) {
                $output .= '<li><a href="/date/'.date('d', $i).'/'.date('m', $i).'/'.date('Y', $i).'/">'.date('F j, Y', $i).'</a></li>';
            }
            $output .= '</ul>';
            $cache->set('all-dates', $output, 60*60*24*7); // Cache for 7 days

        } else {
            $output = $cache->get('all-dates');
        }
        echo $output;
        ?>
    </section>
    <footer>

      <h2>Built on the open <a href="https://developer.spotify.com/web-api/">Spotify metadata API</a> and the <a href="https://www.last.fm/api">Last.fm API</a></h2>
      <p>
        DEBUG:
        <?php
        if(isset($me) ) {
            echo 'Logged in as <a href="'.$me->href.'">'.$me->display_name.'</a>, ';
        }
        if(isset($all_user_playlists_albums) ) {
            echo 'Ingested '.count($all_user_playlists_albums).' albums from <a href="'.$play_later->uri.'">Play Later</a>, ';
        }
        if(isset($_SESSION['spotify_expires']) ) {
            echo 'Token Expires: '.date('Y-m-d h:m:s', $_SESSION['spotify_expires']).', ';
        }

        ?>
      </p>
      <p><strong>Fork and contribute: <a href="https://github.com/MikeNGarrett/Play-Later">Play Later on Github</a></strong></p>
      <p>
    This is a simple hack built on top of the open
    <a href="https://developer.spotify.com/technologies/web-api/">Spotify metadata API</a>.
    Based on the wonderful work on <a href="https://spotifyreleases.com/">SpotifyReleases.com</a>.
      </p>
      <p>
          Other sources: <a href="https://everynoise.com/spotify_new_releases.html">EveryNoise New Releases</a> and <a href="https://swarm.fm/">Swarm.fm</a>.
      </p>
      <p>
          <a href="https://everynoise.com/engenremap.html">List of all Spotify genres</a>
      </p>
      <p><a href="/?date=last-week">Last Week</a> and <a href="/?date=two-weeks">Two Weeks Ago</a></p>
      <h2>Proudly built in Richmond, VA by <a href="https://mikengarrett.com/">Mike N Garrett</a>.</h2>
    </footer>
    <script type="text/javascript" src="https://code.jquery.com/jquery-2.1.4.min.js"></script>
    <script type="text/javascript" src="/js/select2.min.js"></script>
    <script type="text/javascript" src="/js/site.js"></script>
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
