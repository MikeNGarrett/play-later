<?php
include_once 'config.php';
$database = new Database();

$query = $database->prepare("SELECT id,genres FROM albums WHERE genres IS NOT NULL");
//$query->bindParam(':limit', $limit, PDO::PARAM_INT);
$query->execute();

$albums = $query->fetchAll();

$genre_query = $database->prepare("SELECT name FROM genres");
//$query->bindParam(':limit', $limit, PDO::PARAM_INT);
$genre_query->execute();

$all_genres = $genre_query->fetchAll();

$genres = array();
foreach( $all_genres as $genre ) {
	if( isset( $genre['name'] ) && !empty( $genre['name'] ) ) {
		$genres[$genre['name']] = '';
	}
}
$album_genres = array();
foreach( $albums as $album ) {
	if( is_serialized($album['genres']) ) {
		$test = unserialize( $album['genres'] );
	} else {
		error_log( 'Crazy fucking playlists not serialized: '.print_r( $album['genres'], true ) );
	}
	$album_genres[$album['id']] = $test;
}

foreach( $genres as $genre => $count) {
	$album_genre_ids = recursive_array_search( $genre, $album_genres );
	if( $album_genre_ids ) {
		foreach( $album_genre_ids as $album_genre_id ) {
			foreach( $album_genres[$album_genre_id] as $album_genre ) {
				if($album_genre != $genre) {
					if( empty( $genre ) ) {
						continue;
					}
					if( isset( $genres[$genre][$album_genre] ) && $genres[$genre][$album_genre] > 0 ) {
						$genres[$genre][$album_genre]++;
					} else {
						$genres[$genre][$album_genre] = 1;
					}
				}
			}
		}
	}
}

foreach( $genres as $genre => $related_genres) {
	if( empty( $related_genres ) ) {
		continue;
	}

	$low = array();
	$medium = array();
	$large = array();
	$mega = array();
	foreach( $related_genres as $related => $count ) {
		if( empty( $related ) ) {
			continue;
		}
		// Low
		if( $count <= 2 ) {
			$low[] = $related;
		}
		// Medium
		if( $count > 2 && $count <= 5 ) {
			$medium[] = $related;
		}
		// Large
		if( $count > 5 && $count <= 15 ) {
			$large[] = $related;
		}
		// Mega
		if( $count > 15 ) {
			$mega[] = $related;
		}
	}

	$database->beginTransaction();
	if( !empty( $low ) ) {
		$relations = serialize( $low );
		$insert_low_genre_query = $database->prepare('UPDATE genres SET low_relation=:relations WHERE name=:name');
		$insert_low_genre_query->bindParam(':relations', $relations, PDO::PARAM_STR);
		$insert_low_genre_query->bindParam(':name', $genre, PDO::PARAM_STR);
		$insert_low_genre_query->execute();
	}
	if( !empty( $medium ) ) {
		$relations = serialize( $medium );
		$insert_medium_genre_query = $database->prepare('UPDATE genres SET medium_relation=:relations WHERE name=:name');
		$insert_medium_genre_query->bindParam(':relations', $relations, PDO::PARAM_STR);
		$insert_medium_genre_query->bindParam(':name', $genre, PDO::PARAM_STR);
		$insert_medium_genre_query->execute();
	}
	if( !empty( $large ) ) {
		$relations = serialize( $large );
		$insert_large_genre_query = $database->prepare('UPDATE genres SET large_relation=:relations WHERE name=:name');
		$insert_large_genre_query->bindParam(':relations', $relations, PDO::PARAM_STR);
		$insert_large_genre_query->bindParam(':name', $genre, PDO::PARAM_STR);
		$insert_large_genre_query->execute();
	}
	if( !empty( $mega ) ) {
		$relations = serialize( $mega );
		$insert_mega_genre_query = $database->prepare('UPDATE genres SET mega_relation=:relations WHERE name=:name');
		$insert_mega_genre_query->bindParam(':relations', $relations, PDO::PARAM_STR);
		$insert_mega_genre_query->bindParam(':name', $genre, PDO::PARAM_STR);
		$insert_mega_genre_query->execute();
	}
	$database->commit();
}

function recursive_array_search($needle,$haystack) {
	$keys = array();
	foreach ($haystack as $key => $value) {
		if ( $needle === $value || ( is_array( $value ) && recursive_array_search( $needle, $value ) !== FALSE) ) {
			$keys[] = $key;
		}
	}
	if (!empty($keys)) {
		return $keys;
	}

	return FALSE;
}
function is_serialized($value, &$result = null)
{
	// Bit of a give away this one
	if (!is_string($value))
	{
		return false;
	}

	// Serialized false, return true. unserialize() returns false on an
	// invalid string or it could return false if the string is serialized
	// false, eliminate that possibility.
	if ($value === 'b:0;')
	{
		$result = false;
		return true;
	}

	$length	= strlen($value);
	$end	= '';

	switch ($value[0])
	{
		case 's':
			if ($value[$length - 2] !== '"')
			{
				return false;
			}
		case 'b':
		case 'i':
		case 'd':
			// This looks odd but it is quicker than isset()ing
			$end .= ';';
		case 'a':
		case 'O':
			$end .= '}';

			if ($value[1] !== ':')
			{
				return false;
			}

			switch ($value[2])
			{
				case 0:
				case 1:
				case 2:
				case 3:
				case 4:
				case 5:
				case 6:
				case 7:
				case 8:
				case 9:
				break;

				default:
					return false;
			}
		case 'N':
			$end .= ';';

			if ($value[$length - 1] !== $end[0])
			{
				return false;
			}
		break;

		default:
			return false;
	}

	if (($result = @unserialize($value)) === false)
	{
		$result = null;
		return false;
	}
	return true;
}