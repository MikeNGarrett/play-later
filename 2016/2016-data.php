<?php
/**
 * Source data for all playlists.
 *
 * @package 2016
 */

date_default_timezone_set('America/New_York');

function get_playlists()
{
    $all = array(
        'arochefor' => array(
            'user' => 'arochefor',
            'playlists' => array( 'REDACTED' ),
        ),
        'mrshl' => array(
            'user' => 'mikengarrett',
            'playlists' => array( 'REDACTED' ),
            'post' => 'https://plus.google.com/u/0/collection/ExNKlB',
        ),
        'gabekangas' => array(
            'user' => 'gabek',
            'playlists' => array( 'REDACTED' ),
        ),
        'akurjata' => array(
            'user' => 'akurjata',
            'playlists' => array( 'REDACTED' ),
            'post' => 'http://andrewkurjata.ca/confluence/2016/12/31/almost-mainstream-2016/',
        ),
        'daroross' => array(
            'user' => '1222929727',
            'playlists' => array( 'REDACTED' ),
        ),
        'mindy' => array(
            'user' => 'minderz',
            'playlists' => array( 'REDACTED' ),
        ),
        'rubenmiranda' => array(
            'user' => 'rubenmiranda10',
            'playlists' => array( 'REDACTED' ),
        ),
        'coelho' => array(
            'user' => 'coelho_bhz',
            'playlists' => array( 'REDACTED' ),
        ),
        'arochefor' => array(
            'user' => 'arochefor',
            'playlists' => array( 'REDACTED', 'REDACTED' ),
        ),
        'timmmii' => array(
            'user' => 'timmmiip',
            'playlists' => array( 'REDACTED' ),
        ),
        'musicologynyc' => array(
            'user' => 'musicologynyc',
            'playlists' => array( 'REDACTED', 'REDACTED' ),
        ),
        'yckmd_' => array(
            'user' => 'yckmd_',
            'playlists' => array( 'REDACTED' ),
            'post' => 'http://www.modernsuperior.com/blog-posts/album-reviews/45-favourite-albums-2016/',
        ),
        'crompsy' => array(
            'user' => 'crompsy',
            'playlists' => array( 'REDACTED' ),
        ),
        'scoblitz' => array(
            'user' => 'mikengarrett',
            'playlists' => array( 'REDACTED' ),
            'post' => 'http://www.sensorydispensary.com/2017/01/favorite-albums-of-2016/',
        ),
        'unhillbilly' => array(
            'user' => 'unhillbilly',
            'playlists' => array( 'REDACTED' ),
        ),
        'muuwzik' => array(
            'user' => 'muuwzik',
            'playlists' => array( 'REDACTED' ),
        ),
        'mikengarrett' => array(
            'user' => 'mikengarrett',
            'playlists' => array( 'REDACTED', 'REDACTED' ),
        )
    );
    ksort($all);
    return $all;
}
