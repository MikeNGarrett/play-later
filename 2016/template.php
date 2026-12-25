<article>
    <header>
        <h2><?php echo $user; ?></h2>
        <p class="playlists">
            <?php
            if (count($playlist['playlists']) > 1) {
                $i = 0;
                foreach ($playlist['playlists'] as $list) {
                    $i++;
                    echo '<a href="spotify:user:'.$playlist['user'].':playlist:'.$list.'" class="button">Full Playlist on Spotify, part '.$i.'</a>';
                }
            } else {
                echo '<a href="spotify:user:'.$playlist['user'].':playlist:'.$playlist['playlists'][0].'" class="button">Full Playlist on Spotify</a>';
            }
            ?>
        </p>
    </header>
    <section>
        <?php
        $first_playlist = $playlist['playlists'][0];
        $playlist_tracks = $spotify->getUserPlaylistTracks(
            $playlist['user'],
            $first_playlist,
            array('limit' => 10)
        );
        $tracks = $playlist_tracks->items;

        $i = 0;
        foreach ($tracks as $track_data) {
            $i++;
            $track = $track_data->track;
            // $all[$track->album->id] = isset($all[$track->album->id]) ? $all[$track->album->id] + 1 : 1;
            $image = $track->album->images[1];
            $artists = '';
            foreach ($track->artists as $artist) {
                $artists .= '<a href="'.$artist->uri.'" class="artist">'.$artist->name.'</a> ';
            }
            ?>
            <div class="item">
                <span class="number"><?php echo $i; ?></span>
                <a href="<?php echo $track->album->uri; ?>">
                    <img src="<?php echo $image->url; ?>">
                </a>
                <p class="metadata">
                    <a href="<?php echo $track->album->uri; ?>" class="track">
                        <?php echo $track->album->name; ?>
                    </a>
                    <?php echo $artists; ?>
                </p>
                <span class="popularity">
                    <div class="pie"><?php echo $track->popularity; ?>%</div>
                </span>
            </div>
            <?php
        }
        ?>
    </section>
</article>
