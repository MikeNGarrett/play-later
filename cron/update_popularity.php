<?php
error_reporting(E_ALL);

echo '-------------------';
echo date('Y-m-d H:i').PHP_EOL;

// Only use for autoload.
include_once '../spotify-config.php';
$session = new SpotifyWebAPI\Session(
		'REDACTED',
		'REDACTED'
);

$spotify = new SpotifyWebAPI\SpotifyWebAPI();

$session->requestCredentialsToken();
$accessToken = $session->getAccessToken();

// Set the code on the API wrapper
$spotify->setAccessToken($accessToken);

include_once '../config.php';
$database = new Database();

$time_three_fridays_ago = strtotime('last friday') - ( 21 * 24 * 60 * 60 );
$three_fridays_ago = date( 'Y-m-d', $time_three_fridays_ago );
$time_yesterday = time() - (24 * 60 * 60);
$yesterday = date( 'Y-m-d H:i:s', $time_yesterday );
$query = $database->prepare('SELECT id FROM albums WHERE release_date>=:release_date AND ( last_update<:yesterday OR last_update IS NULL ) ');
$query->bindParam(':release_date',  $three_fridays_ago, PDO::PARAM_STR);
$query->bindParam(':yesterday',  $yesterday, PDO::PARAM_STR);
$query->execute();

$album_ids = array();
$i = 0;

$database->beginTransaction();
while ($row = $query->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_NEXT)) {
	if( isset( $row[0] ) && !empty( $row[0] ) ) {
		$album_ids[] = $row[0];
	}
	if( count($album_ids) >= 20) {
		try {
			$albums = $spotify->getAlbums($album_ids);
		} catch( SpotifyWebAPI\SpotifyWebAPIException $e ) {
			// This is usually thrown due to an API rate limit error, so just break
			// and save what we have.
			echo $e->getMessage() . PHP_EOL;
			$albums = array();
			break;
		}

		if ( ! empty( $albums ) ) {
			foreach( $albums->albums as $album ) {
				if( isset( $album->popularity ) && $album->popularity > 0 ) {
					$popularity_query = $database->prepare('UPDATE albums SET popularity=:popularity, mbid=NULL, last_update=NOW() WHERE id=:id');
					$popularity_query->bindParam(':popularity', $album->popularity, PDO::PARAM_STR);
					$popularity_query->bindParam(':id', $album->id, PDO::PARAM_STR);
					$test = $popularity_query->execute();
					if( $test ) {
						$i++;
					}
				}
			}
			$album_ids = array();
			$albums = '';
		}
	}
}
echo 'Updated '.$i.' popularity'.PHP_EOL;
try {
	$database->commit();
}
catch (PDOException $e) {
		echo 'Mysql connection error: '.$e->getMessage().PHP_EOL;
}
