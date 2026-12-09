/*
 * moOde integration of the lyrics page: a "Lyrics" link in the moOde interface, shown only when the current track has lyrics.
 *  - playback panel: last line under cover art, title, artist and album (#songsand)
 *  - playbar at the bottom of the library views: a button among the playbar buttons (#playbar-toggles)
 * Loaded into the moOde pages by nginx (see README, "Integration with moOde"): it does nothing on pages
 * without these elements (configuration pages, the lyrics page itself).
 * It reads the current track from moOde (MPD.json.file, kept up to date by moOde) and asks lyrics.php only when it changes.
 */
(() => {
	'use strict';

	const BASE_URL = '/lyrics/';
	const CHECK_INTERVAL_MS = 1000;	// moOde global variable: no request, only when the track changes
	const WINDOW_NAME = 'moodeLyrics';	// the lyrics page opens always in the same window/tab
	const LABEL = 'Lyrics';
	const ICON_CLASS = 'fa-regular fa-sharp fa-microphone-lines';	// Font Awesome of the moOde interface

	if (location.pathname.indexOf(BASE_URL) === 0) return;

	let links = [];
	let checkedFile;	// undefined = never checked
	let requestNumber = 0;

	function start() {
		const songMetadata = document.getElementById('songsand');
		const playbarToggles = document.getElementById('playbar-toggles');
		if (!songMetadata && !playbarToggles) return;
		addStyle();
		if (songMetadata) {
			const row = document.createElement('div');
			row.className = 'moode-lyrics-row';
			row.append(createLink('moode-lyrics-link', true));
			songMetadata.append(row);
			links.push(row);
		}
		if (playbarToggles) {
			const button = createLink('btn btn-cmd moode-lyrics-button', false);
			playbarToggles.append(button);
			links.push(button);
		}
		showLinks(false);
		check();
		setInterval(check, CHECK_INTERVAL_MS);
	}

	function createLink(className, withText) {
		const link = document.createElement('a');
		link.className = className;
		link.href = BASE_URL;
		link.target = WINDOW_NAME;
		link.setAttribute('aria-label', LABEL);
		link.title = LABEL;
		const icon = document.createElement('i');
		icon.className = ICON_CLASS;
		link.append(icon);
		if (withText) link.append(' ' + LABEL);
		// moOde handles clicks on the areas around (e.g. switch to the playback panel): the link only opens the lyrics
		link.addEventListener('click', (event) => event.stopPropagation());
		return link;
	}

	function showLinks(visible) {
		links.forEach((element) => element.classList.toggle('moode-lyrics-hidden', !visible));
	}

	async function check() {
		const mpd = window.MPD && window.MPD.json;
		const file = (mpd && typeof mpd.file === 'string') ? mpd.file : null;
		if (file === checkedFile) return;
		checkedFile = file;
		const number = ++requestNumber;
		showLinks(false);
		if (!file || file.indexOf('://') !== -1) return;	// no track, radio, streams
		let result = null;
		try {
			const response = await fetch(BASE_URL + 'lyrics.php?action=check&file=' + encodeURIComponent(file), { cache: 'no-store' });
			result = await response.json();
		} catch (error) {
			if (number === requestNumber) checkedFile = undefined;	// new attempt at the next check
			return;
		}
		if (number !== requestNumber) return;	// the track changed in the meantime
		showLinks(Boolean(result && result.ok && result.hasLyrics));
	}

	function addStyle() {
		const style = document.createElement('style');
		style.textContent = [
			'.moode-lyrics-hidden {display:none !important;}',
			'.moode-lyrics-row {padding-top:.6em;text-align:center;}',
			'.moode-lyrics-link {color:var(--textvariant);font-size:.95em;text-decoration:none;white-space:nowrap;}',
			'.moode-lyrics-link:hover, .moode-lyrics-link:focus {color:var(--accentxts);text-decoration:none;}',
			'.moode-lyrics-link i {margin-right:.3em;}',
			'#playbar-toggles .moode-lyrics-button {display:inline-flex;align-items:center;justify-content:center;color:inherit;}'
		].join('\n');
		document.head.append(style);
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
	else start();
})();
