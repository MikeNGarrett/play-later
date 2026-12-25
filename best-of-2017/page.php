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
// 		$this->session = new SpotifyWebAPI\Session( $spotify_client_id, $spotify_client_secret, $spotify_redirect_uri );
// 		$this->api = new SpotifyWebAPI\SpotifyWebAPI();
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
    public function getTopAlbums($username, $page = 1)
    {
		$request = array('user' => $username, 'period' => '12month', 'page' => $page);
        $result = $this->userApi->getTopAlbums($request);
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

			$error = false;

			try{
				$search = $this->spotify->search($search, 'album',array('market' => 'US'));
			} catch(SpotifyWebAPI\SpotifyWebAPIException $e) {
				$error = true;
				error_log(print_r($e, true));
			}
			if($error) {
				sleep(4);
				try{
					$search = $this->spotify->search($search, 'album',array('market' => 'US'));
				} catch(SpotifyWebAPI\SpotifyWebAPIException $e) {
					$error = true;
					error_log(print_r($e, true));
					return false;
				}
			}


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

if(isset($_POST['user'])) {
	$username = filter_var($_POST['user'], FILTER_SANITIZE_STRING);
}
if(isset($_POST['page'])) {
	$page = (int) filter_var($_POST['page'], FILTER_SANITIZE_NUMBER_INT);
}


if(!empty($username)){
	$allNewReleases = array();
	$lastfm = new LastFm;
	$i = 0;
	$error = '';
	while(5 > count($allNewReleases)) {
		$i++;
		$topAlbums = $lastfm->getTopAlbums($username, $page);
		$newReleases = $lastfm->filter2017($topAlbums);
		if(false !== $newReleases) {
			$allNewReleases = array_merge($allNewReleases, $newReleases);
		} else {
			$error = 'Rate limit error';
			break;
		}
		if($i >= 15){
			$error = 'Could not find more than 4';
			break;
		}
		$page++;
	}
	if(!empty( $error)){
		echo json_encode( array('page' => $page, 'status' => 'failed', 'message' => $error));
		die;
	}
	$i = 0;
	$output = '';
	foreach($newReleases as $release){
		$i++;
		$artists = '';
		foreach($release->artists as $artist){
			$artists .= '<a href="'.$artist->uri.'">'.$artist->name.'</a> ';
		}
		$output .= '<div class="item"><a href="'.$release->uri.'"><img src="'.$release->images[0]->url.'"></a><p><a href="'.$release->uri.'">'.$release->name.'</a> by '.$artists.'</p></div>';
	}
	echo json_encode( array('page' => $page, 'status' => 'OK', 'message' => $output));

}
die;
?>
