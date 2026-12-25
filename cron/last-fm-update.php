<?php
define('APPPATH', dirname(__FILE__).'/');

echo '-------------------';
echo date('Y-m-d').PHP_EOL;

include_once '../config.php';
$database = new Database();

require_once dirname(__FILE__).'/../last-fm/lastfm.api.php';

$api_key = 'REDACTED';
$api_secret = 'REDACTED';
$logged_in = false;

LastFM_Caller_CallerFactory::getDefaultCaller()->setApiKey('REDACTED');
LastFM_Caller_CallerFactory::getDefaultCaller()->setApiSecret('REDACTED');

//Installing cache (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setCache(new LastFM_Cache_DiskCache(dirname(__FILE__).'/last-fm-cron'));

//Using rate limiter (optional)
LastFM_Caller_CallerFactory::getDefaultCaller()->setRateLimit(300);

$time_three_fridays_ago = strtotime('last friday') - ( 21 * 24 * 60 * 60 );
$three_fridays_ago = date( 'Y-m-d', $time_three_fridays_ago );

// Temporary for getting everything in the db
$query = $database->prepare('SELECT artists, name, popularity, id, genres FROM albums WHERE (artists IS NOT NULL) AND (mbid IS NULL) ORDER BY popularity DESC'); //(release_date>=:release_date)
//$query->bindParam(':release_date',  $three_fridays_ago, PDO::PARAM_STR);
$query->execute();
$i = 0;
$updated = array();

$database->beginTransaction();
while ($row = $query->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_NEXT)) {
	// We don't have an artist, so continue
	if( !is_serialized( $row[0] ) )
		continue;

	// artists
	$raw_artists = unserialize( $row[0] );

	// having intermittent issues with is_serialized not catching a culprit.
	if( !is_array( $raw_artists ) )
		continue;

	// we only need one
	$artist_name = $raw_artists[0]->name;
	// album name
	$album_name = $row[1];
	// popularity
	$popularity = $row[2];
	// album id
	$id = $row[3];
	if( !isset( $id ) || empty( $id ) )
		continue;

	// genres
	$genres = false;
	if( isset( $row[4] ) && !empty( $row[4] ) && is_serialized( $row[4] ) ) {
		$genres = unserialize( $row[4] );
	}

	$fail = 0;
	try {
		$album_xml = LastFM_Caller_CallerFactory::getDefaultCaller()->call('album.getInfo', array(
			'artist' => $artist_name,
			'album'  => $album_name,
			'mbid'   => null,
			'lang'   => null,
			'autocorrect' => 1
		));
	} catch(LastFM_Error $e) {
		$fail = 1;
		if( $e->getCode() == 29 ) {
			echo 'Processed '.$i.PHP_EOL;
			echo 'Rate limit exceeded. Stopping requests.'.PHP_EOL;
			break;
		}
		if( is_int( $e->getCode() ) && $e->getCode() > 0 ) {
			echo 'Fail with code: '.$e->getCode();
			break;
		}
//		echo 'Cannot find album: '.$album_name.' by '.$artist_name.PHP_EOL;

		$mbid1_query = $database->prepare('UPDATE albums SET mbid=:mbid WHERE id=:id');
		$mbid1 = "-";
		$mbid1_query->bindParam(':mbid', $mbid1, PDO::PARAM_STR);
		$mbid1_query->bindParam(':id', $id, PDO::PARAM_STR);
		$mbid1_query->execute();

	}
	if( !$fail ) {
		// The original query requires this to be present. Otherwise, popularity will get out of hand.
		if( !isset( $album_xml->mbid ) || empty( $album_xml->mbid ) ) {
			$mbid_query = $database->prepare('UPDATE albums SET mbid=:mbid WHERE id=:id');
			$mbid = "-";
			$mbid_query->bindParam(':mbid', $mbid, PDO::PARAM_STR);
			$mbid_query->bindParam(':id', $id, PDO::PARAM_STR);
			$mbid_query->execute();

			$updated['unofficial'][] =  'Unofficial match found: '.$album_name.' by '.$artist_name;

			continue;
		}

		$mbid = ( $album_xml->mbid && trim( $album_xml->mbid ) ) ? strval( $album_xml->mbid ) : '';
		$mbid_query = $database->prepare('UPDATE albums SET mbid=:mbid WHERE id=:id');
		$mbid_query->bindParam(':mbid', $mbid, PDO::PARAM_STR);
		$mbid_query->bindParam(':id', $id, PDO::PARAM_STR);
		$mbid_query->execute();

		$updated[] =  'MBID: '.$album_name.' by '.$artist_name.' - '.$mbid;

		if( isset( $album_xml->playcount ) && $album_xml->playcount > 0 && isset( $album_xml->listeners ) && $album_xml->listeners > 0 ) {
			$new_pop = $popularity + round( $album_xml->playcount / $album_xml->listeners );
			$updated[] = 'Popularity: '.$album_name.' by '.$artist_name. ' - from '.$popularity.' to '.$new_pop;
			$popularity_query = $database->prepare('UPDATE albums SET popularity=:popularity WHERE id=:id');
			$popularity_query->bindParam(':popularity', $new_pop, PDO::PARAM_STR);
			$popularity_query->bindParam(':id', $id, PDO::PARAM_STR);
			$popularity_query->execute();
		}

		if( isset( $album_xml->tags->tag ) && !empty( $album_xml->tags->tag ) && count( $album_xml->tags->tag ) > 0 ) {
			$last_tags = array();
			foreach( $album_xml->tags->tag as $last_tag ) {
				$last_tags[] = ( $last_tag->name && trim( $last_tag->name ) ) ? strval( $last_tag->name ) : '';

				$all_genre_query = $database->prepare('INSERT IGNORE INTO genres SET name=:name');
				$all_genre_query->bindParam(':name', $last_tag, PDO::PARAM_STR);
				$all_genre_query->execute();
			}

			if( $genres ) {
				if( !is_array( $genres ) ) {
					$genres = array();
				}
				if( !is_array( $last_tags ) ) {
					$last_tags = array();
				}

				$genres = array_merge( $genres, $last_tags );
				$s_genres = serialize( $genres );

				if( preg_match('/a:1:{i:0;a:/', $s_genres) > 0) {
					echo 'Genre array problem '.print_r($genres, true);
				} else {
					$genre_query = $database->prepare('UPDATE albums SET genres=:genres WHERE id=:id');
					$genre_query->bindParam(':genres', $s_genres, PDO::PARAM_LOB);
					$genre_query->bindParam(':id', $id, PDO::PARAM_STR);
					$genre_query->execute();
				}
				$updated[] =  'Genres: '.$album_name.' by '.$artist_name.' - '.implode(', ', $last_tags);
			}
		}
		$i++;
	}
}
echo 'Updated '.$i.' albums from last.fm'.PHP_EOL;
foreach ( $updated as $key => $u ) {
	if( $key == 'unofficial') {
		// This is an array of albums that were found, but didn't have an mbid... mostly useless information
//		print_r( $u );
	} else {
		echo $u.PHP_EOL;
	}
}
try {
	$database->commit();
}
catch (PDOException $e) {
    echo 'Mysql connection error: '.$e->getMessage().PHP_EOL;
}

	//    $artists = LastFM_Artist::getInfo('Duke Cummings Band', 5);
// Later: add in artist images to show on hover of album covers, add popularity boost from artist
/*
	try {
			$artist_xml = LastFM_Caller_CallerFactory::getDefaultCaller()->call('artist.getInfo', array(
				'artist' => 'Night Beats',
				'mbid'   => null,
				'lang'   => null,
				'autocorrect' => 1
			));

	} catch(LastFM_Error $e) {
	    echo $e;
	    $fail = 1;
	}
	if(!$fail) {
		// add artist popularity to popularity total
		$artist_xml->stats->listeners;
		$artist_xml->stats->playcount;
		$artist_xml->image;
	}

}
*/
/*
$xml = LastFM_Caller_CallerFactory::getDefaultCaller()->call('album.getInfo', array(
	'mbid'   => 'fe338b18-cb4d-4600-8668-b4985031e340'
));
print_r($xml);
//return LastFM_Album::fromSimpleXMLElement($xml);


die;
*/

/*
	$username = $user->getName();

	$page = 1;
	if( isset( $_GET['page'] ) && !empty( $_GET['page'] ) ) {
		$page = (int) $_GET['page'];
	}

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
}
*/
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