<!DOCTYPE html>
<html>
	<head>
		<meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
		<title>Your Last.fm Top Albums of 2017</title>
		<style type="text/css">
		body {
			font-family: Helvetica, Arial, sans-serif;
		}
		main {
			display: flex;
			justify-content: space-around;
			align-items: flex-start;
			align-content: flex-start;
			flex-flow: row wrap;
			margin: 30px auto;
		}
		.item {
			width: 23%;
			padding: 1%;
			position: relative;
		}
		.item img {
			display: block;
			max-width: 100%;
			height: auto;
		}
		.number {
			position: absolute;
			top: 1rem;
			left: 1rem;
			background: #6d34a7;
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
		.pager {
			text-decoration: none;
			font-size: 1.5rem;
			line-height: 1.5;
			font-family: Helvetica, Arial, sans-serif;
			text-align: center;
			display: inline-block;
			background: #6d34a7;
			color: #FFF;
			padding: 10px 20px;
		}
		.pager:hover {
			color: #FFF;
			text-decoration: none;
			background: #ac66f3;
		}
		</style>
	</head>
	<body>
		<h1>Your Last.fm Top Albums of 2017</h1>
		<p>Use this to help create your Best New Releases of 2017 playlist!</p>
		<?php
		$username = '';
		if(isset($_POST['username'])) {
			$username = filter_var( $_POST['username'], FILTER_SANITIZE_STRING );
		}
		?>
		<form action="/best-of-2017/" method="post">
			<label for="username">Enter your <a href="http://last.fm" target="_blank">Last.fm</a> username: </label>
			<input type="text" name="username" value="<?php echo $username; ?>">
			<button type="submit">Go</button>
		</form>
		<?php
		date_default_timezone_set('America/New_York');
		require __DIR__ . '/vendor/autoload.php';

		use LastFmApi\Api\AuthApi;
		use LastFmApi\Api\UserApi;
		use LastFmApi\Api\AlbumApi;

		// class Spotify
		// {
		// 	public $callback_url;
		// 	public $session;
		// 	public $api;
    //
		// 	// It's good to set default values for Spotify here.
		// 	public function __construct( $spotify_client_id = '', $spotify_client_secret = '', $spotify_redirect_uri = '', $callback_url = '')
		// 	{
		// 		// Spotify credentials
		// 		$this->callback_url = $callback_url;
    //
		// 		// Set up Spotify session and API
		// 		// $this->session = new SpotifyWebAPI\Session( $spotify_client_id, $spotify_client_secret, $spotify_redirect_uri );
		// 		// $this->api = new SpotifyWebAPI\SpotifyWebAPI();
		// 	}
		// }
		class LastFm
		{
			private $apiKey;
			private $userApi;
			private $albumApi;
			private $spotify;

				public function __construct()
				{
						$this->apiKey = 'REDACTED';
						$auth = new AuthApi('setsession', array('apiKey' => $this->apiKey));
						$this->userApi = new UserApi($auth);
						$this->albumApi = new albumApi($auth);

				// $spotify = new Spotify('REDACTED', 'REDACTED', 'http://play-later.com/best-of-2017/');
				// $this->spotify = $spotify->api;

				$session = new SpotifyWebAPI\Session(
			   'REDACTED',
			   'REDACTED'
				);

				$spotify = new SpotifyWebAPI\SpotifyWebAPI();

				$session->requestCredentialsToken();
				$accessToken = $session->getAccessToken();

				// Set the code on the API wrapper
				$spotify->setAccessToken($accessToken);
				$this->spotify = $spotify;

				}
				public function getTopAlbums($username)
				{
						$result = $this->userApi->getTopAlbums(array('user' => $username, 'period' => '12month'));
				return $result;
				}
			public function filter2017($albums)
			{
				// Assumes this came from getTopAlbums().
				$filtered_albums = array();
				foreach($albums as $album) {
					$search = 'album:'.$album['name'];
					if(isset($album['artist'])) {
						$search .= ' artist:'.$album['artist']['name'];
					}
					$search .= ' year:2017';

					$search = $this->spotify->search($search, 'album',array('market' => 'US'));

					if(0 < $search->albums->total) {
						foreach( $search->albums->items as $item ) {
							$filtered_albums[] = $item;
							// Fuck it. Just take the first one we find.
							break;
						}
					}
				}
				return $filtered_albums;
			}
		}
		?>
		<main>
		<?php
		if(!empty($username)){
			$lastfm = new LastFm;
			$topAlbums = $lastfm->getTopAlbums($username);
			$newReleases = $lastfm->filter2017($topAlbums);
			$i = 0;
			foreach($newReleases as $release){
				$i++;
				$artists = '';
				foreach($release->artists as $artist){
					$artists .= '<a href="'.$artist->uri.'">'.$artist->name.'</a> ';
				}
				// wouldn't this be nice?
				// <span class="number">'.$i.'</span>
				echo '<div class="item"><a href="'.$release->uri.'"><img src="'.$release->images[0]->url.'"></a><p><a href="'.$release->uri.'">'.$release->name.'</a> by '.$artists.'</p></div>';
			}
		}
		?>
		</main>
		<?php
		if(!empty($username)){ ?>
			<a href="#" class="pager" data-page="2">Load More</a>
		<?php } ?>
		<h2>Proudly built in Richmond, VA by <a href="https://mikengarrett.com/">Mike N Garrett</a>.</h2>
		<script type="text/javascript" src="https://code.jquery.com/jquery-2.1.4.min.js"></script>
		<script type="text/javascript">
		(function($, $window, $document, $body, Site) {
			'use strict';
			var working = false;
			$document.ready(function ( ) {
				$('.pager').click(function(event) {
					event.preventDefault();
					if( working ) {
						return;
					}
					working = true;
					var $this = $(this);

					$(this).css('color', '#CECECE').text('Loading...');

					var page = Number( $(this).data('page') );

					$.ajax({
						url: '/best-of-2017/page.php',
						type: 'POST',
						data: { page: page, user: '<?php echo $username; ?>' },
						success: function(data) {
							var result = JSON.parse(data);
							if(result.status == 'OK') {
								$('.error').remove();
								$('main').append(result.message);
							} else {
								$('main').append('<p class="error">Error</p>');
								console.log(result.message);
							}
							console.log('Page: '+page);
							if(result.page) {
								page = result.page;
							} else {
								page++;
							}
							$('.pager').data('page', page);
							$this.css('color', '#000').text('Load More');
							working = false;
						},
						error: function(data) {
							var result = JSON.parse(data);
							$('.pager').data('page', result.page);
							$this.css('color', '#000').text('Load More');
							$('main').append('<p class="error">Error: '+result.message+'</p>');
							working = false;
						}
					});
				});
			});
		})(jQuery, jQuery(window), jQuery(document), jQuery(document.body), window.Site || {});
		</script>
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
