<?php
echo '-------------------';
echo date('Y-m-d H:i') . PHP_EOL;
/*

Cron is intended to process the xml feed of new releases from Spotify and get the data into the database.
This should take care of all the heavy lifting and scheduled processing, so index.php only has to work on display.

*/
$debug = false;
if ($debug ) {
    error_reporting(E_ALL);
}

require_once '../config.php';
$database = new Database();

// Only use this for autoload.
require_once '../spotify-config.php';

$session = new SpotifyWebAPI\Session(
    'REDACTED',
    'REDACTED'
);

$spotify = new SpotifyWebAPI\SpotifyWebAPI();

$session->requestCredentialsToken();
$accessToken = $session->getAccessToken();

// Set the code on the API wrapper
$spotify->setAccessToken($accessToken);


$baseDir          = dirname(realpath('./'));
$spotifyCountries = loadCountryCodesMap($baseDir . '/ISO-3166-1-alpha-2-country-codes-spotify.tsv');

function spotifyCountriesFilter( $v )
{
    global $spotifyCountries;
    return isset($spotifyCountries[ strtoupper($v) ]);
}

$date = date('Y-m-d');

$cachePath = check_dir($baseDir . '/cache/');
if (! $cachePath ) {
    echo 'Could not create cache directory' . PHP_EOL;
    die;
}

$cachePath .= $date;

$albums         = array();
$vaAlbums       = array();
$fetchPageLimit = 5;
$totalResults   = $startIndex = $itemsPerPage = 0;

function loadCountryCodesMap( $path )
{
    $map = array();
    $buf = file_get_contents($path);
    $buf = explode("\n", $buf);
    foreach ( $buf as $line ) {
        $line = explode("\t", $line);
        if (count($line) > 1 && strlen($line[0]) === 2 ) {
            $map[ $line[0] ] = $line[1];
        }
    }
    return $map;
}

$allCountries         = loadCountryCodesMap($baseDir . '/ISO-3166-1-alpha-2-country-codes.tsv');
$spotifyCountriesList = array_keys($spotifyCountries);

/*
function countryCodeToName($xx) {
    global $allCountries;
    return isset($allCountries[$xx]) ? $allCountries[$xx] : $xx;
}
*/

$totalPages = 1;
$i          = 0;

// Go get all the pages in the xml feed
// Note: $totalPages is calculated after the first page is fetched and processed inside the for statement
for ( $pageNo = 0; $pageNo <= $totalPages; $pageNo++ ) {
    //echo 'Page: '.$pageNo.' of '.$totalPages.PHP_EOL;
    $database->beginTransaction();
    $startIndex = $itemsPerPage = 0; // reset

    try {
        $result = $spotify->search(
            'tag:new',
            'album',
            array(
            'limit'  => 50,
            'offset' => $pageNo * 50,
            )
        );
    } catch ( SpotifyWebAPI\SpotifyWebAPIException $e ) {
        echo 'Search error: ' . $e->getMessage() . PHP_EOL;
        echo 'Parameters: offset - ' . $pageNo * 50 . PHP_EOL;
        $database->commit();
        if ($e->getMessage() === 'Not found.') {
            break;
        }
        continue;
    }

    if (! $result ) {
        if ($debug ) {
            print_r($result); 
        }
        error_log('Spotify API failed.' . PHP_EOL);
        $database->commit();
        continue;
    }

    // Old curl method was rendered obsolete when search required auth.
    // $get = array('q' => 'tag:new', 'type' => 'album', 'limit' => 50, 'offset' => $pageNo*50);
    // $url = 'https://api.spotify.com/v1/search';
    // $options = array();
    // $defaults = array(
    //     CURLOPT_URL => $url. (strpos($url, '?') === FALSE ? '?' : ''). http_build_query($get),
    //     CURLOPT_HEADER => 0,
    //     CURLOPT_RETURNTRANSFER => TRUE,
    //     CURLOPT_TIMEOUT => 10,
    //     CURLOPT_FAILONERROR => TRUE
    // );
    //
    //   $ch = curl_init();
    //   curl_setopt_array($ch, ($options + $defaults));
    //   if( ! $result = curl_exec($ch)) {
    //     if( $debug ) { print_r($ch); }
    //     // Instead of killing the process and throwing an error, let's commit what we have and continue.
    //       error_log(curl_error($ch));
    //       // Must commit or the next transaction will abort due to active transaction.
    //     $database->commit();
    //     continue;
    //   }
    //   curl_close($ch);
    //   $jsonresult = json_decode( $result );

    $totalPages = floor($result->albums->total / $result->albums->limit);
    if ($totalPages >= 200 ) {
        $totalPages = 200;
    }

    $items = $result->albums->items;

    foreach ( $items as $album ) {
        if (! isset($album->id) || empty($album->id) ) {
            continue;
        }
        $query = $database->prepare('INSERT IGNORE INTO albums (id, name, release_date, availability, popularity, tracks, image, artists, genres, type, mbid, last_update) VALUES (:id, :name, :release_date, :availability, :popularity, :tracks, :image, :artists, :genres, :type, :mbid, :last_update)');
        if ($debug ) {
            echo 'id: ' . $album->id . PHP_EOL;  
        }
        $query->bindParam(':id', $album->id, PDO::PARAM_STR);
        if ($debug ) {
            echo 'name: ' . $album->name . PHP_EOL;  
        }
        $query->bindParam(':name', $album->name, PDO::PARAM_STR);

        //$release_date = date('Y-m-d');
        if ($debug ) {
            echo 'release date: ' . $album->release_date . PHP_EOL;  
        }
        $query->bindParam(':release_date', $album->release_date, PDO::PARAM_STR);

        $availability = $album->available_markets ? 'ANY' : implode(' ', $album->available_markets);
        if ($debug ) {
            echo 'availability: ' . $availability . PHP_EOL;  
        }
        $query->bindParam(':availability', $availability, PDO::PARAM_STR);

        $null = null;
        $zero = 0;
        if ($debug ) {
            echo 'pop: ' . $zero . PHP_EOL;  
        }
        $query->bindParam(':popularity', $zero, PDO::PARAM_STR);
        if ($debug ) {
            echo 'tracks: ' . $null . PHP_EOL;  
        }
        $query->bindParam(':tracks', $null, PDO::PARAM_NULL);

        // Assume this is the big image.
        $image = $null;
        if (isset($album->images[0]) ) {
            $image = $album->images[0]->url;
        }
        if ($debug ) {
            echo 'image: ' . $image . PHP_EOL;  
        }
        $query->bindParam(':image', $image, PDO::PARAM_STR);

        if ($debug ) {
            echo 'artists: ' . $null . PHP_EOL;  
        }
        $query->bindParam(':artists', $null, PDO::PARAM_NULL);
        if ($debug ) {
            echo 'genres: ' . $null . PHP_EOL;  
        }
        $query->bindParam(':genres', $null, PDO::PARAM_NULL);

        if ($debug ) {
            echo 'type: ' . $album->album_type . PHP_EOL;  
        }
        $query->bindParam(':type', $album->album_type, PDO::PARAM_STR);

        $query->bindParam(':mbid', $null, PDO::PARAM_NULL);
        $query->bindParam(':last_update', $null, PDO::PARAM_STR);

        $test = $query->execute();
        if ($test ) {
            $i++;
        }
    }
    try {
        $database->commit();
    } catch ( PDOException $e ) {
        echo 'Mysql connection error: ' . $e->getMessage() . PHP_EOL;
    }
}
echo 'Processed ' . $i . ' new albums' . PHP_EOL;

$database->beginTransaction();
$query2 = $database->prepare('SELECT id FROM albums WHERE artists IS NULL');
$query2->execute();
$album_ids = array();
$i         = 0;
while ( $row = $query2->fetch(PDO::FETCH_NUM, PDO::FETCH_ORI_NEXT) ) {
    if (isset($row[0]) && ! empty($row[0]) ) {
        $album_ids[] = $row[0];
    }
    if (count($album_ids) >= 20 ) {
        if ($debug ) {
            print_r($album_ids); 
        }
        try {
            $albums = $spotify->getAlbums($album_ids);
        } catch ( SpotifyWebAPI\SpotifyWebAPIException $e ) {
            // This is usually thrown due to an API rate limit error, so just break
            // and save what we have.
            echo 'Find Albums error: ' . $e->getMessage();
            $albums = array();
            break;
        }

        foreach ( $albums->albums as $album ) {
            if (isset($album->artists) && count($album->artists) > 0 ) {
                $artist_query    = $database->prepare('UPDATE albums SET artists=:artists WHERE id=:id');
                $release_artists = serialize(array_slice($album->artists, 0, 5));
                if (strlen($release_artists) > 4000 ) {
                    print 'Artist content too long' . PHP_EOL;
                    $release_artists = serialize(array());
                }
                $artist_query->bindParam(':artists', $release_artists, PDO::PARAM_LOB);
                $artist_query->bindParam(':id', $album->id, PDO::PARAM_STR);
                $test = $artist_query->execute();
                if ($test ) {
                    $i++;
                }
            }
        }
        $album_ids = array();
    }
    if ($debug ) {
        echo 'Artists: ' . $i . PHP_EOL;  
    }
}
echo 'Found ' . $i . ' artists' . PHP_EOL;
try {
    $database->commit();
} catch ( PDOException $e ) {
    echo 'Mysql connection error: ' . $e->getMessage() . PHP_EOL;
}
