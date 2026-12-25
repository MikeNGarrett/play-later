<?php
function spotify_autoloader( $class_name )
{
    $class = str_replace('\\', '/', $class_name);
    if (file_exists(dirname(__FILE__) . '/' . $class . '.php') ) {
        include_once dirname(__FILE__) . '/' . $class . '.php';
        return true;
    }
    return false;
}
spl_autoload_register('spotify_autoloader');

class Spotify
{

    public $callback_url;
    public $session;
    public $api;

    public function __construct( $spotify_client_id = '', $spotify_client_secret = '', $spotify_redirect_uri = 'https://play-later.com/spotify/', $callback_url = 'https://play-later.com/' )
    {
        // Spotify credentials
        $this->callback_url = $callback_url;

        // Set up Spotify session and API
        $this->session = new SpotifyWebAPI\Session($spotify_client_id, $spotify_client_secret, $spotify_redirect_uri);
        $this->api     = new SpotifyWebAPI\SpotifyWebAPI();
    }
}
