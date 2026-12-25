<?php
if(!defined('CHECK') ) {
    header('Location: https://play-later.com/');
}

error_reporting(E_ALL);
if(!isset($id) || empty($id) ) {
    echo '<h1>No album specified</h1>';
    die;
}
$back_url = 'https://play-later.com';
if(isset($_SERVER["HTTP_REFERER"]) && preg_match('/^http:\/\/(www\.)?play-later.com(.*)?$/', $_SERVER["HTTP_REFERER"]) > 0 ) {
    $back_url = $_SERVER["HTTP_REFERER"];
}


require_once dirname(__FILE__).'/config.php';
$database = new Database();

require_once dirname(__FILE__).'/phpfastcache.php';
$cache = phpFastCache();

if($cache->isExisting($id."_single_album") ) {
    $album = $cache->get($id."_single_album");
} else {
    $query = $database->prepare("SELECT * FROM albums WHERE id=:album_id");
    $query->bindParam(':album_id', $id, PDO::PARAM_STR);
    $query->execute();
    $albums = $query->fetchAll();

    $album = $albums[0];
    $cache->get($id."_single_album", $album, 60*60*24); // Cache for a day
}
$l_artists = '';
$s_artists = '';
if(isset($album['artists']) && is_serialized($album['artists']) ) {
    $artists = unserialize($album['artists']);
    foreach( $artists as $artist ) {
        $l_artists .= '<a class="artist" href="'.$artist->uri.'">'.$artist->name.'</a>, ';
        $s_artists .= $artist->name.', ';
    }
    $l_artists = rtrim($l_artists, ', ');
    $s_artists = rtrim($s_artists, ', ');
}
$s_genres = '';
if(isset($album['genres']) && is_serialized($album['genres']) ) {
    $genres = unserialize($album['genres']);
    foreach( $genres as $genre ) {
        if(is_array($genre) ) {
            foreach( $genre as $g ) {
                $s_genres .= $g.', ';
            }
        } else {
            $s_genres .= $genre.', ';
        }
    }
    $s_genres = rtrim($s_genres, ', ');
}
if(empty($album) ) {
    $album['name'] = $s_artists = 'unknown';
}
$esc_title = addslashes($album['name'].' by '.$s_artists);
?>
<!DOCTYPE HTML>
<html lang="en">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
    <meta name="title" content="Play Later New Release: <?php echo $album['name'].' by '.$s_artists; ?>">
    <meta name="description" content="Get the details of the new release: <?php echo $album['name'].' by '.$s_artists; ?>.">

    <meta property="og:title" content="Play Later New Release: <?php echo $album['name'].' by '.$s_artists; ?>"/>
    <meta property="og:description" content="Get the details of the new release: <?php echo $album['name'].' by '.$s_artists; ?>."/>

    <title>Play Later New Release: <?php echo $album['name'].' by '.$s_artists; ?></title>
    <link href='https://fonts.googleapis.com/css?family=Open+Sans:400,700,600,600italic,800' rel='stylesheet' type='text/css'>
    <link type="text/css" href="/css/select2.min.css" rel="stylesheet" />
    <link type="text/css" href="/css/site.css" rel="stylesheet" />
  </head>

  <body class="single-album">
    <header>
      <h2><a href="https://play-later.com/">PLAY LATER</a></h2>
      <h1>New Album Release - <?php echo $album['name'].' by '.$s_artists; ?></h1>
    </header>
    <a href="<?php echo $back_url; ?>" class="button">&laquo; Back to Play Later</a>
    <section class="clearfix">
      <?php if(!empty($album) ) { ?>
            <?php if(!empty($album['image']) ) { ?> <a class="album-cover" href="spotify:album:<?php echo $album['id']; ?>"><img class="single-album-cover" src="<?php echo $album['image']; ?>" alt="Album cover for <?php echo $album['name'].' by '.$s_artists; ?>" width="640" height="640"></a> <?php 
            } ?>
          <ul class="album-details clearfix">
            <li><strong>Artist(s):</strong> <?php echo $l_artists; ?></li>
            <li><strong>Album:</strong> <a class="name" href="spotify:album:<?php echo $album['id']; ?>"><?php echo $album['name']; ?></a></li>
            <?php if(!empty($album['release_date']) ) { ?><li><strong>Release Date:</strong> <?php echo $album['release_date']; ?></li><?php 
            } ?>
            <?php if(!empty($s_genres) ) { ?><li><strong>Genres:</strong> <?php echo $s_genres; ?></li><?php 
            } ?>
            <?php if(!empty($album['availability']) ) { ?><li><strong>Availability:</strong> <?php echo $album['availability']; ?></li><?php 
            } ?>
            <?php if(!empty($album['popularity']) ) { ?><li><strong>Popularity:</strong> <?php echo $album['popularity'].'%'; ?></li><?php 
            } ?>
            <?php if(!empty($album['tracks']) ) { ?><li><strong>Number of Tracks:</strong> <?php echo $album['tracks']; ?></li><?php 
            } ?>
            <?php if(!empty($album['type']) ) { ?><li><strong>Release Type:</strong> <?php echo $album['type']; ?></li><?php 
            } ?>
          </ul>
          <h3>Leave a Review</h3>
          <div id="disqus_thread"></div>
          <script>
          var disqus_config = function () {
              this.page.url = 'https://play-later.com/album/<?php echo $album['id']; ?>';
              this.page.identifier = '<?php echo $album['id']; ?>';
              this.page.title = 'Play Later New Release: <?php echo $esc_title ?>';
          };
          (function() { // DON'T EDIT BELOW THIS LINE
              var d = document, s = d.createElement('script');

              s.src = '//playlater.disqus.com/embed.js';

              s.setAttribute('data-timestamp', +new Date());
              (d.head || d.body).appendChild(s);
          })();
          </script>
          <noscript>Please enable JavaScript to view the <a href="https://disqus.com/?ref_noscript" rel="nofollow">comments powered by Disqus.</a></noscript>
      <?php } else { ?>
            <h2>Unknown album</h2>
            <p>Unsure how you got here? Go back to the <a href="<?php echo $back_url; ?>">full album list</a>.</p>
      <?php } ?>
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
            echo 'Ingested '.count($all_user_playlists_albums).' albums from Play Later, ';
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
      <h2>Proudly built in Richmond, VA by <a href="https://mikengarrett.com/">Mike N Garrett</a>.</h2>
    </footer>
    <script>
    (function(i,s,o,g,r,a,m){i['GoogleAnalyticsObject']=r;i[r]=i[r]||function(){
    (i[r].q=i[r].q||[]).push(arguments)},i[r].l=1*new Date();a=s.createElement(o),
    m=s.getElementsByTagName(o)[0];a.async=1;a.src=g;m.parentNode.insertBefore(a,m)
    })(window,document,'script','//www.google-analytics.com/analytics.js','ga');

    ga('create', 'UA-71716026-1', 'auto');
    ga('send', 'pageview');

    </script>
    <script id="dsq-count-scr" src="//playlater.disqus.com/count.js" async></script>
  </body>
</html>
