/**
 * Play Later front-end. Vanilla ES2020, no dependencies, defer-loaded.
 *
 * 1. "Play Later" buttons -> POST /playlist/add (CSRF from meta tags).
 * 2. localBin module -> anonymous "Save for Later" list in localStorage.
 */
(() => {
    'use strict';

    const ALBUM_ID_PATTERN = /^[0-9A-Za-z]{22}$/;

    const csrf = () => ({
        csrf_name: document.querySelector('meta[name="csrf-name"]')?.content ?? '',
        csrf_value: document.querySelector('meta[name="csrf-value"]')?.content ?? '',
    });

    const track = (name, params) => {
        if (typeof window.gtag === 'function') {
            window.gtag('event', name, params);
        }
    };

    const messageEl = (className, text, link) => {
        const p = document.createElement('p');
        p.className = className;
        p.textContent = text;

        if (link && typeof link.href === 'string' && link.href !== '' && typeof link.label === 'string' && link.label !== '') {
            p.append(document.createTextNode(' '));
            const a = document.createElement('a');
            a.href = link.href;
            a.target = '_blank';
            a.rel = 'noreferrer';
            a.textContent = link.label;
            p.appendChild(a);
        }

        return p;
    };

    /* ------------------------------------------------------------------ *
     * 1. Play Later (logged-in playlist add)
     * ------------------------------------------------------------------ */

    const playLater = async (button) => {
        if (button.dataset.working === '1') {
            return;
        }
        button.dataset.working = '1';

        const albumId = button.dataset.album ?? '';
        const card = button.closest('li.album') ?? button.parentElement;
        const originalText = button.textContent;

        button.style.backgroundColor = '#CECECE';
        button.textContent = 'Adding Album';
        card.querySelectorAll('p.success, p.error').forEach((el) => el.remove());

        let ok = false;
        let message = '';
        let playlistUrl = '';
        try {
            const response = await fetch('/playlist/add', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ album_id: albumId, ...csrf() }),
            });
            const data = await response.json().catch(() => ({}));
            ok = response.ok && data.ok === true;
            if (ok) {
                message = data.message || 'Added Album to "Play Later" Playlist';
                playlistUrl = typeof data.playlist_url === 'string' ? data.playlist_url : '';
            } else if (data.error === 'auth') {
                message = 'Your Spotify session expired. Reload the page and log in again.';
            } else {
                message = 'Error adding album. Please try again.';
            }
        } catch {
            message = 'Error adding album. Please check your connection and try again.';
        }

        if (ok) {
            card.prepend(messageEl('success', message, playlistUrl ? { href: playlistUrl, label: 'Open playlist' } : null));
            const img = card.querySelector('img');
            if (img) {
                img.style.opacity = '0.3';
            }
            button.style.display = 'none';
            track('add_to_playlist', { album_id: albumId });
        } else {
            card.prepend(messageEl('error', message));
            button.style.backgroundColor = '';
            button.textContent = originalText;
        }
        delete button.dataset.working;
    };

    /* ------------------------------------------------------------------ *
     * 2. localBin (anonymous Save for Later, stored in this browser)
     * ------------------------------------------------------------------ */

    const localBin = (() => {
        const STORAGE_KEY = 'playLater.localBin.v1';

        const available = (() => {
            try {
                const probe = '__playLater_probe__';
                window.localStorage.setItem(probe, probe);
                window.localStorage.removeItem(probe);
                return true;
            } catch {
                return false;
            }
        })();

        const read = () => {
            if (!available) {
                return [];
            }
            try {
                const raw = window.localStorage.getItem(STORAGE_KEY);
                const list = raw ? JSON.parse(raw) : [];
                if (!Array.isArray(list)) {
                    return [];
                }
                return list.filter((item) => item && typeof item.id === 'string' && ALBUM_ID_PATTERN.test(item.id));
            } catch {
                return [];
            }
        };

        const write = (list) => {
            if (!available) {
                return false;
            }
            try {
                window.localStorage.setItem(STORAGE_KEY, JSON.stringify(list));
                return true;
            } catch {
                return false;
            }
        };

        const updateCount = () => {
            document.querySelectorAll('[data-bin-count]').forEach((el) => {
                el.textContent = String(read().length);
            });
        };

        const save = (button) => {
            const id = button.dataset.album ?? '';
            if (!available || !ALBUM_ID_PATTERN.test(id)) {
                return;
            }
            const items = read();
            if (!items.some((item) => item.id === id)) {
                items.push({
                    id,
                    name: button.dataset.name || '',
                    artists: button.dataset.artists || '',
                    image: button.dataset.image || '',
                    addedAt: new Date().toISOString(),
                });
                if (!write(items)) {
                    return;
                }
                track('local_bin_save', { album_id: id });
            }
            button.style.backgroundColor = '#CECECE';
            button.textContent = 'Saved';
            button.classList.add('saved');
            button.disabled = true;
            updateCount();
        };

        const remove = (id) => {
            write(read().filter((item) => item.id !== id));
            updateCount();
        };

        // Build card DOM by hand (textContent for user data — never innerHTML).
        const renderCard = (item) => {
            const li = document.createElement('li');
            li.className = 'album';
            const uri = 'spotify:album:' + item.id;

            if (typeof item.image === 'string' && /^https:\/\//.test(item.image)) {
                const p = document.createElement('p');
                const coverLink = document.createElement('a');
                coverLink.className = 'album-cover';
                coverLink.href = uri;
                const img = document.createElement('img');
                img.src = item.image;
                img.alt = item.name || item.id;
                coverLink.appendChild(img);
                p.appendChild(coverLink);
                li.appendChild(p);
            }

            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'button remove-from-bin';
            removeButton.dataset.album = item.id;
            removeButton.textContent = 'Remove';
            li.appendChild(removeButton);

            const h3 = document.createElement('h3');
            const nameLink = document.createElement('a');
            nameLink.className = 'name';
            nameLink.href = uri;
            nameLink.textContent = item.name || item.id;
            h3.appendChild(nameLink);
            li.appendChild(h3);

            if (item.artists) {
                const h4 = document.createElement('h4');
                const artists = document.createElement('span');
                artists.className = 'artist';
                artists.textContent = item.artists;
                h4.appendChild(artists);
                li.appendChild(h4);
            }

            return li;
        };

        const renderGrid = () => {
            const grid = document.querySelector('[data-local-bin-grid]');
            if (!grid) {
                return;
            }
            const items = read();
            grid.textContent = '';
            items.forEach((item) => grid.appendChild(renderCard(item)));

            const empty = document.querySelector('[data-local-bin-empty]');
            if (empty) {
                empty.hidden = items.length !== 0;
            }
        };

        const copyUris = (button) => {
            const uris = read().map((item) => 'spotify:album:' + item.id).join('\n');
            if (!uris || !navigator.clipboard) {
                return;
            }
            navigator.clipboard.writeText(uris).then(() => {
                const feedback = document.querySelector('[data-copy-feedback]');
                if (feedback) {
                    feedback.hidden = false;
                    setTimeout(() => {
                        feedback.hidden = true;
                    }, 2000);
                } else {
                    button.textContent = 'Copied!';
                }
            }).catch(() => { /* clipboard unavailable: no-op */ });
        };

        return { save, remove, renderGrid, updateCount, copyUris };
    })();

    /* ------------------------------------------------------------------ *
     * Wiring (delegated; script is defer-loaded so the DOM is ready)
     * ------------------------------------------------------------------ */

    document.addEventListener('click', (event) => {
        const playButton = event.target.closest('.play-later');
        if (playButton) {
            event.preventDefault();
            playLater(playButton);
            return;
        }

        const saveButton = event.target.closest('.save-later');
        if (saveButton) {
            event.preventDefault();
            localBin.save(saveButton);
            return;
        }

        const removeButton = event.target.closest('.remove-from-bin');
        if (removeButton) {
            event.preventDefault();
            localBin.remove(removeButton.dataset.album ?? '');
            localBin.renderGrid();
            return;
        }

        const copyButton = event.target.closest('#copy-spotify-uris');
        if (copyButton) {
            event.preventDefault();
            localBin.copyUris(copyButton);
        }
    });

    localBin.updateCount();
    localBin.renderGrid();
})();
