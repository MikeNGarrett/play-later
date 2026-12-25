<?php
/**
 * Template to display all 2016 year-end playlists from Rdio Lovers.
 *
 * @package 2016
 */

namespace PlayLater;

use SpotifyWebAPI;
use phpFastCache\CacheManager;

session_start();
if (isset($_GET['destroy']) && $_GET['destroy']) {
    unset($_GET['destroy']);
    session_destroy();
    header('Location: http://play-later.com/2016/');
}

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/2016-data.php';

CacheManager::setDefaultConfig(array(
    'path' => __DIR__ . '/tmp',
));
$cache = CacheManager::getInstance('files');

$playlists = get_playlists();

class Spotify
{
    public $callback_url;
    public $session;
    public $api;

    // It's good to set default values for Spotify here.
    public function __construct(
        $spotify_client_id = '',
        $spotify_client_secret = '',
        $spotify_redirect_uri = '',
        $callback_url = ''
    ) {
        // Spotify credentials
        $this->callback_url = $callback_url;

        // Set up Spotify session and API
        $this->session = new SpotifyWebAPI\Session($spotify_client_id, $spotify_client_secret, $spotify_redirect_uri);
        $this->api = new SpotifyWebAPI\SpotifyWebAPI();
    }
}

$spotify_init = new Spotify(
    'REDACTED',
    'REDACTED',
    'http://play-later.com/2016/'
);
$spotify = $spotify_init->api;
$session = $spotify_init->session;
?>
<!DOCTYPE html>
<html>
    <head>
		<meta charset="utf-8">
	    <meta name="viewport" content="width=device-width, initial-scale=1">
	    <meta http-equiv="X-UA-Compatible" content="IE=edge,chrome=1">
        <title>Rdio Lovers Top Albums of 2016</title>
        <style type="text/css">
        body {
            font-family: Helvetica, Arial, sans-serif;
            margin: 0;
        }
        main {
            position: relative;
            max-width: 1600px;
            margin: 0 auto;
        }
        .demo {
            position: absolute;
            top: 0;
            right: 0;
            text-align: center;
        }
        article {
            margin: 20px 0 40px 0;
        }
        section {
            display: flex;
            justify-content: space-around;
            align-items: flex-start;
            align-content: flex-start;
            flex-flow: row wrap;
            margin: 30px auto;
        }
        article header,
        article footer {
            padding: 0 1%;
        }
        article header h2,
        article footer p {
            margin: 0;
        }
        .item {
            width: 18%;
            padding: 1%;
            position: relative;
            display: flex;
            align-content: center;
            align-items: center;
        }
        .item:hover .metadata,
        .item:focus .metadata {
            display: flex;
        }
        .item img {
            display: block;
            max-width: 100%;
            height: auto;
        }
        article h2 {
            font-size: 3rem;
        }
        .number {
            position: absolute;
            top: 10%;
            left: 10%;
            background: #0090CF;
            width: 15px;
            height: 15px;
            display: block;
            text-align: center;
            font-family: Arial;
            font-weight: bold;
            border-radius: 15px;
            padding: 7px;
            color: #FFF;
        }
        .metadata {
            position: absolute;
            align-self: center;
            background: rgba(255,255,255,0.8);
            padding: 10px 0;
            text-align: center;
            display: flex;
            flex-direction: column;
            width: 92%;
            display: none;
        }
        .metadata a {
            line-height: 1.2;
            padding: 4px 0;
            color: #000;
        }
        .metadata a.artist {
            font-weight: bold;
        }
        .button {
            text-decoration: none;
            font-size: 1.5rem;
            line-height: 1.5;
            font-family: Helvetica, Arial, sans-serif;
            text-align: center;
            display: inline-block;
            background: #0090CF;
            color: #FFF;
            padding: 10px 20px;
        }
        .button:hover {
            color: #FFF;
            text-decoration: none;
            background: #25ade8;
        }
        .playlists a {
            margin-right: 2rem;
        }
        svg {
          width: 25px; height: 25px;
          transform: rotate(-90deg);
          background: #003c56;
          border-radius: 50%;
          border: 2px solid #FFF;
        }
        circle {
          fill: #003c56;
          stroke: #0090CF;
          stroke-width: 32;
        }
        .popularity {
            position: absolute;
            bottom: 10%;
            right: 10%;
        }
        .more-resources {
            background: #DDD;
        }
        .more-resources .wrap {
            padding: 20px 40px;
            max-width: 640px;
            margin: 0 auto;
        }
        .left-col {
            float: left;
            width: 48%;
            margin-right: 4%;
        }
        .right-col {
            float: left;
            width: 48%;
        }
        .footer, .header
        {
            display:block;
            color:#00283C;
            background-color:#008fd5;
            margin:0;
            padding:1% 2em;
        }
        .header p {
            max-width: 640px;
        }
        .footer a:link, .footer a:visited, .footer a:active,
        .header a:link, .header a:visited, .header a:active
        {
            color:#00283C;
            background:#37BDFF;
            padding:0 .2em;
        }

        .footer h2,
        .header h1
        {
            margin:.5em 0 0;
        }
        .clearfix:after
        {
            content:"";
            display:table;
            clear:both;
        }
        @media screen and (max-width: 800px) {
            .item {
                width: 48%;
            }
            .metadata {
                width: 96%;
            }
        }
        </style>
        <script type="text/javascript" src="https://code.jquery.com/jquery-2.1.4.min.js"></script>
        <script type="text/javascript">
        (function($, $window, $document, $body, Site) {
            'use strict';
            $document.ready(function () {
                function $$(selector, context) {
                    context = context || document;
                    var elements = context.querySelectorAll(selector);
                    return Array.prototype.slice.call(elements);
                }
                $$('.pie').forEach(function(pie) {
                    var p = parseFloat(pie.textContent);
                    var NS = "http://www.w3.org/2000/svg";
                    var svg = document.createElementNS(NS, "svg");
                    var circle = document.createElementNS(NS, "circle");
                    var title = document.createElementNS(NS, "title");
                    circle.setAttribute("r", 16);
                    circle.setAttribute("cx", 16);
                    circle.setAttribute("cy", 16);
                    circle.setAttribute("stroke-dasharray", p + " 100");
                    svg.setAttribute("viewBox", "0 0 32 32");
                    title.textContent = pie.textContent + ' song popularity';
                    pie.textContent = '';
                    svg.appendChild(title);
                    svg.appendChild(circle);
                    pie.appendChild(svg);
                });
            });
        })(jQuery, jQuery(window), jQuery(document), jQuery(document.body), window.Site || {});
        </script>
    </head>
    <body>
        <header class="header">
            <h1>Rdio Lovers Top Albums of 2016</h1>
            <p>Rdio Lovers is a community of Rdio expatriates who believe music should be social. As such, we created a community of music enthusiasts on Slack to augment the lack of social interaction on streaming music platforms. It has been a year since Rdio dispersed, but we still call ourselves Rdio Lovers because of the things it implies: streaming music for the masses with an emphasis on sharing.</p>
            <p>Below you will find the top 10 new releases selected by members of our community from 2016. If you like what you see, <a href="https://rdioloversslackin.herokuapp.com/" target="_blank">join us on slack</a></p>
            <p>Enjoy,<br>&mdash;Mike Garrett, Founder of Rdio Lovers</p>
        </header>
        <?php
        // Only start a session if we have an authorized account
        $logged_in = false;

        if (!empty($_SESSION['spotify_token']) && !empty($_SESSION['spotify_expires'])) {
            if ($_SESSION['spotify_expires'] < time()) {
                if (!empty($_SESSION['spotify_refresh_token'])) {
                    $session->refreshAccessToken($_SESSION['spotify_refresh_token']);
                    $_SESSION['spotify_token'] = $session->getAccessToken();
                    $_SESSION['spotify_refresh_token'] = $session->getRefreshToken();
                    $_SESSION['spotify_expires'] = $session->getTokenExpiration();

                    $spotify->setAccessToken($_SESSION['spotify_token']);
                    $logged_in = true;
                } else {
                    // Kill the session
                    session_unset();
                }
            } else {
                $spotify->setAccessToken($_SESSION['spotify_token']);
                $logged_in = true;
            }
        }
        ?>
        <main>
            <div class="demo"><div class="pie">65%</div><div class="pie-text">shows popularity.</div></div>
            <?php
            $cached_string = $cache->getItem('list_content');
//            $cache->deleteItem('list_content');
            if (!is_null($cached_string->get())) {
				$output = 'yay';
                echo $cached_string->get();
            } else {
                ob_start();
                if ($logged_in) {
    //                $all = array();
                    foreach ($playlists as $user => $playlist) {
                        include __DIR__ . '/template.php';
                    }
                    // arsort($all);
                    // $i = 0;
                    // foreach($all as $album => $num) {
                    //     if($num < 2) {
                    //         break;
                    //     }
                    //     $i++;
                    //     echo '<a href="spotify:album:'.$album.'" class="'.$num.'">Album '.$i.'</a><br>';
                    // }
                }
                $output = ob_get_clean();

                // Save for one year.
                $cached_string->set($output)->expiresAfter(60*60*24*365);
                $cache->save($cached_string);
                echo $output;
            }
            ?>
        </main>
        <div class="more-resources">
                <div class="wrap clearfix">
                    <div class="left-col">
                    <h3>Add Your List</h3>
                    <p>Interested in adding your year-end playlist to this list? <a href="https://rdioloversslackin.herokuapp.com/">Join us on Slack</a> and go to channel #best-of-2016</p>
                    <h3>Build Your List</h3>
                    <p>A few tools we built or used to create our lists</p>
                    <ul>
                        <li><a href="http://bit.ly/lastfmyear">Last.fm Year in Review</a></li>
                        <li><a href="http://play-later.com/best-of-2016/">Find your most-listened releases from 2016, powered by last.fm</a></li>
                        <li><a href="http://play-later.com/">Play Later: find and save new releases in 2017</a></li>
                    </ul>
                </div>
                <div class="right-col">
                    <h3>Other Year-end Lists</h3>
                    <p>An imcomplete compilation of other year-end lists</p>
                    <ul>
                        <li><a href="http://thespeedofthings.com/2016/12/06/2016-musical-favorites/">The Speed of Things</a></li>
                        <li><a href="https://open.spotify.com/">Spotify Year in Music</a></li>
                        <li><a href="http://www.riot-nerd.com/kevins-top-ten-albums-2016/">Riot Nerd</a></li>
                        <li><a href="http://ftw.usatoday.com/2016/12/the-50-best-albums-of-2016">USA Today</a></li>
                        <li><a href="http://www.metalinsider.net/lists/metal-insider-contributor-brett-reistroffers-top-ten-debuts-of-2016">Metal Insider</a></li>
                        <li><a href="http://www.stereogum.com/1914718/the-40-best-metal-albums-of-2016/franchises/2016-in-review/">Stereogum</a></li>
                        <li><a href="https://frankofmetal.blogspot.com/2016/12/top-20-power-metal-of-2016.html?m=1">Frank of Metal</a></li>
                        <li><a href="https://celticfrosty.com/2016/12/14/frostys-favorites-of-2016/">Celtic Frosty</a></li>
                        <li><a href="http://blog.iso50.com/34923/the-most-refreshing-musicians-of-2016/">ISO 50</a></li>
                        <li><a href="https://thesoundnottheword.wordpress.com/2016/12/18/2016-favourites-part-ii/">The Sound, Not the Word</a></li>
                        <li><a href="http://beatoracle.net/?p=1770">Beat Oracle</a></li>
                        <li><a href="http://beatoracle.net/?p=1776">Beat Oracle</a></li>
                        <li><a href="http://20before17.redbull.com/">Red Bull</a></li>
                        <li><a href="http://mixtape.hugeinc.com/">Huge, Inc.</a></li>
                        <li><a href="http://hypem.com/zeitgeist/2016">Hype Machine</a></li>
                        <li><a href="http://kvlt.co/2016-year-end-list/">KVLT</a></li>
                        <li><a href="http://apps.npr.org/best-music-2016/list/top-songs/">NPR</a></li>
                        <li><a href="https://ninecircles.co/2016/12/28/best-of-2016-joshs-list/">Nine Circles</a></li>
                        <li><a href="https://www.youtube.com/watch?v=vUyGVPDFsyM">Dead End Hip Hop</a></li>
                        <li><a href="http://www.inhaletheheavy.com/best-of-2016-kens-long-short-list/">Inhale Heavy</a></li>
                        <li><a href="http://www.inhaletheheavy.com/best-of-2016-kens-favorites/">Inhale Heavy</a></li>
                        <li><a href="http://2016.wonder.fm/">Wonder.fm</a></li>
                        <li><a href="http://www.nashvillescene.com/music/nashville-cream/article/20847836/stream-the-creams-favorite-eps-and-singles-of-2016-extended-playz">Nashville Scene</a></li>
                        <li><a href="http://simon.duhem.fr/lab/dzr-top-10/">Deezer</a></li>
                        <li><a href="https://richreviewz.wordpress.com/2017/01/13/top-50-songs-of-2016-25-1/">Rich Reviewz</a></li>
						<li><a href="https://daily.bandcamp.com/2016/12/09/the-best-albums-of-2016-20-1/">Bandcamp</a></li>
                    </ul>
                </div>
            </div>
        </div>
        <footer class="footer">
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
        <?php
        if (!$logged_in && empty($output)) {
            echo "<p>Something is wrong.</p>";
        }
        if (isset($_GET['login'])) {
            if (!$logged_in) { ?>
              <a href="/2016/spotify/" class="button log-in-button">Log In to Spotify</a>
            <?php
            } else { ?>
              <a href="?destroy=1" class="button log-in-button">Logout</a>
            <?php
            }
        }
        ?>
    </body>
</html>
